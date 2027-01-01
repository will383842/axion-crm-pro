<?php

namespace App\Envoi\Reponses;

use App\Envoi\Chauffe\DepotIps;
use App\Envoi\Chauffe\Fournisseur;
use App\Envoi\Chauffe\Freins;
use App\Envoi\Chauffe\GardeChauffe;
use App\Envoi\Contrat\MessageAEnvoyer;
use App\Envoi\Depot\DepotSocle;
use App\Envoi\FeuVert\ListeFeuVert;
use App\Envoi\Gardes\DemandeEnvoi;
use App\Envoi\Gardes\EnvoiAutorise;
use App\Envoi\JourEnvoi;
use App\Envoi\Orchestration\PorteEnvoiReelle;
use App\Envoi\Restauration\TemoinBase;
use App\Envoi\Sequence\RegistreInjectionsSequence;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Pourquoi une réponse ne peut pas partir MAINTENANT, dit en clair. LECTURE SEULE, par les gardes existantes : rien n'est autorisé ici.
 * La passerelle et l'aiguilleur rejugent tout au départ ; cette lecture évite un essai perdu et donne sa raison à un report, qui n'en porte pas.
 * Une lecture impossible vaut refus.
 */
final class PortesReponse
{
    public const FERME = 'envoi_ferme_palier_0';

    public const PHRASES = [
        self::FERME => 'L’envoi réel est éteint : votre réponse n’est pas partie. Seul le responsable du projet peut l’allumer.',
        'base_restauree' => 'La base de données a été restaurée et la vérification n’est pas terminée : aucun envoi ne part. Votre réponse n’est pas partie.',
        'boite_retiree' => 'La boîte qui a reçu ce message n’existe plus : on ne peut pas répondre depuis une autre. Votre réponse n’est pas partie.',
        'boite_en_pause' => 'La boîte qui a reçu ce message est en pause. Votre réponse n’est pas partie : réactivez la boîte, puis renvoyez-la.',
        'tout_arreter' => '« Tout arrêter » est actif : aucun message ne part. Votre réponse n’est pas partie.',
        'mode_temoins' => 'Le mode témoins est allumé : seules nos boîtes témoins reçoivent des messages. Votre réponse n’est pas partie.',
        'feu_vert_non_accorde' => 'Le feu vert n’est pas accordé. Votre réponse n’est pas partie.',
        'feu_vert_a_revoir' => 'Un point du feu vert n’est plus vert, ou un contrôle du jour manque. Votre réponse n’est pas partie. Voir Santé, Feu vert.',
        'domaine_ferme' => 'Le domaine de cette boîte ne peut pas envoyer aujourd’hui (serveur, DNS, liste noire, mise à l’écart ou domaine trop récent). Votre réponse n’est pas partie. Voir Domaines.',
        'hors_horaires' => 'Les messages partent entre 8 h et 19 h, heure de Paris. Votre réponse n’est pas partie : renvoyez-la pendant ces heures.',
        'envois_en_pause' => 'Les envois sont en pause (frein automatique ou serveur d’envoi). Votre réponse n’est pas partie. Voir Santé.',
        'plafond_atteint' => 'Le nombre de messages permis aujourd’hui est atteint pour cette boîte, son domaine ou l’espace. Votre réponse n’est pas partie : renvoyez-la demain.',
        'portes_illisibles' => 'Nous n’avons pas pu vérifier que l’envoi est permis. Par prudence, votre réponse n’est pas partie.',
    ];

    public function __construct(
        private readonly PorteEnvoiReelle $porte,
        private readonly TemoinBase $temoinBase,
        private readonly DepotSocle $socle,
        private readonly GardeChauffe $chauffe,
        private readonly ListeFeuVert $feuVert,
    ) {}

    /**
     * À appeler sous le contexte d'espace.
     *
     * @param  object{id: string, adresse: string, etat: string}|null  $boite  celle qui a reçu le message
     * @return key-of<self::PHRASES>|null null : rien ne s'y oppose à cet instant
     */
    public function motif(string $ws, ?object $boite, string $destinataire): ?string
    {
        try {
            return $this->lire($ws, $boite, $destinataire, now()->toDateTimeImmutable());
        } catch (Throwable $e) {
            Log::error('envoi.repondre_portes_illisibles : réponse refusée par défaut.', ['workspace_id' => $ws, 'classe' => $e::class]);

            return 'portes_illisibles';
        }
    }

    /**
     * @param  object{id: string, adresse: string, etat: string}|null  $boite
     * @return key-of<self::PHRASES>|null
     */
    private function lire(string $ws, ?object $boite, string $destinataire, DateTimeImmutable $maintenant): ?string
    {
        if (! $this->porte->ouverte()) {
            return config('envoi.reel_actif') && $this->temoinBase->ferme() !== null ? 'base_restauree' : self::FERME;
        }
        if ($boite === null) {
            return 'boite_retiree';
        }
        if ($boite->etat !== 'active') {
            return 'boite_en_pause';
        }
        if ($this->socle->toutArreter($ws)) {
            return 'tout_arreter';
        }
        if ($this->socle->modeTemoins($ws) && ! $this->socle->estTemoin($ws, $destinataire)) {
            return 'mode_temoins';
        }
        // Avant les contrôles du jour : la nuit, ils ne sont pas encore faits, et ce sont les heures qu'il faut dire.
        if (! Freins::dansFenetreEnvoi($maintenant)) {
            return 'hors_horaires';
        }
        $domaine = Fournisseur::domaine($boite->adresse);
        if ($this->domaineFerme($ws, $domaine, $destinataire, $maintenant)) {
            return 'domaine_ferme';
        }
        $rouges = $this->feuVert->motifsDeNePasContinuer($ws);
        if ($rouges !== []) {
            return $rouges === ['feu_vert_non_accorde'] ? 'feu_vert_non_accorde' : 'feu_vert_a_revoir';
        }
        if ($this->feuVert->motifsDuDomaine($ws, $domaine) !== []) {
            return 'domaine_ferme';
        }
        if (DB::table('envoi_kumo_etat')->where('workspace_id', $ws)->value('en_pause') === true) {
            return 'envois_en_pause';
        }

        return $this->chauffeOuPlafond($ws, $boite, $domaine, $destinataire, $maintenant);
    }

    private function domaineFerme(string $ws, string $domaine, string $destinataire, DateTimeImmutable $maintenant): bool
    {
        $d = DB::table('envoi_domaines')->where('workspace_id', $ws)->where('nom', $domaine)->first(['adaptateur', 'flux']);
        if ($d === null || $d->adaptateur === 'faux' || ! in_array($d->adaptateur, RegistreInjectionsSequence::ADAPTATEURS, true)) {
            return true;
        }
        $jour = JourEnvoi::de($maintenant);
        $dns = DB::table('envoi_controles_dns')->where('workspace_id', $ws)->where('domaine', $domaine)
            ->where('controle_le', '>=', $jour->format('c'))->where('controle_le', '<', $jour->modify('+1 day')->format('c'))->orderByDesc('controle_le')->orderByDesc('id')->first(['pret', 'pause']);

        return $dns === null || ! $dns->pret || $dns->pause || EnvoiAutorise::expediteurSeul(new DemandeEnvoi(
            $ws,
            $destinataire,
            [],
            null,
            null,
            $domaine,
            null,
            null,
            null,
            premierContact: false,
            flux: $d->flux === DemandeEnvoi::FLUX_RESEAU ? DemandeEnvoi::FLUX_RESEAU : 'prospection',
        ), $maintenant) !== null;
    }

    /**
     * Mêmes comptes que `PasserelleLocale::injecter`, envois en vol compris.
     *
     * @param  object{id: string, adresse: string, etat: string}  $boite
     * @return key-of<self::PHRASES>|null
     */
    private function chauffeOuPlafond(string $ws, object $boite, string $domaine, string $destinataire, DateTimeImmutable $maintenant): ?string
    {
        $jour = JourEnvoi::de($maintenant);
        $enCours = $this->socle->reservationsEnCours($ws, $jour, $boite->id, $domaine, (new DepotIps)->ipDuDomaine($ws, $domaine));
        $refus = $this->chauffe->refus(new MessageAEnvoyer($ws, $destinataire, $boite->adresse, '', '', '', reponseManuelle: true), $jour, $maintenant, null, $enCours);
        if ($refus !== null) {
            return match (true) {
                $refus === GardeChauffe::HORS_FENETRE => 'hors_horaires', // 19 h vient de sonner
                str_starts_with($refus, 'pause:') => 'envois_en_pause',
                in_array($refus, [GardeChauffe::EXPEDITEUR_INCONNU, GardeChauffe::IP_INCONNUE], true) => 'domaine_ferme',
                default => 'plafond_atteint',
            };
        }
        $plafond = min((int) config('envoi.plafond_jour'), $this->socle->plafondEspace($ws), $this->socle->plafondDur($ws));

        return $this->socle->injectesLe($ws, $jour) >= $plafond || $this->socle->injectesLeGlobal($jour) >= (int) config('envoi.plafond_global_jour') ? 'plafond_atteint' : null;
    }
}
