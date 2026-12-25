<?php

namespace App\Envoi\Chauffe;

use App\Envoi\Contrat\EtatReprise;
use App\Envoi\Contrat\RepriseEspace;
use App\Envoi\Contrat\ServeurEnvoi;
use App\Envoi\Depot\DepotSocle;
use App\Envoi\Serveur\JournalCommandes;
use App\Socle\Alertes\Alerte;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * « Tout arrêter » : arme le drapeau en base (journalisé) et met le serveur en pause.
 * La passerelle relit le drapeau À CHAQUE injection (jamais en cache, sous le verrou) :
 * dès le retour de `armer()`, plus aucune connexion sortante d'envoi n'est ouverte.
 *
 * PAR ESPACE : le drapeau en base est celui d'UN espace. La pause du serveur (`ServeurEnvoi::pause()`),
 * elle, est GLOBALE : le contrat ne prend pas d'espace. C'est une ceinture assumée (« Tout arrêter » =
 * tout). `reprendre()` ne reprend que SON espace : les autres, mis en pause par cet arrêt, se reprennent chacun par leur propre
 * `envoi:reprendre`, même si leur drapeau n'a jamais été armé. La reprise est une commande locale (`envoi:reprendre`), jamais une route.
 */
final class ToutArreter
{
    public function __construct(
        private readonly DepotSocle $depot,
        private readonly ?ServeurEnvoi $serveur = null,
        private readonly ?Alerte $alerte = null,
        private readonly JournalCommandes $journal = new JournalCommandes,
    ) {}

    public function armer(string $workspaceId, string $auteur): void
    {
        $this->depot->armerToutArreter($workspaceId, $auteur);
        try {
            $this->pauserServeur($workspaceId);
        } finally {
            $this->alerte?->envoyer('Tout arrêter armé', "Auteur : {$auteur}. Plus aucune injection pour cet espace.", 'envoi', 'critique');
        }
    }

    /** Ceinture (dans le contexte de l'espace : sinon l'aiguilleur n'a pas de serveur) : le drapeau en base suffit déjà. */
    public function pauserServeur(string $workspaceId): void
    {
        $this->serveur !== null && WorkspaceContext::run($workspaceId, fn () => $this->serveur->pause());
    }

    /**
     * Lève le drapeau de CET espace, demande la reprise de SON serveur et de SON registre, et rend l'état CONSTATÉ. Seules les pauses
     * antérieures au début de la demande sont levées : un arrêt demandé depuis, ici ou depuis un autre espace, gagne. Rejouable, même si le
     * drapeau n'est plus armé (reprise incomplète, ou pause venue de l'arrêt d'un autre espace). Un échec du serveur est un état du bilan,
     * jamais une exception : le reste est dit aussi.
     */
    public function reprendre(string $workspaceId, string $auteur): BilanReprise
    {
        // Repère AVANT la levée du drapeau, verrous tenus jusqu'au bout : aucun arrêt, ici ou depuis un autre espace, ne se glisse entre les
        // deux ; demandé ensuite, il porte un numéro plus grand et gagne.
        [$repere, $leve] = DB::transaction(function () use ($workspaceId, $auteur): array {
            JournalCommandes::verrouArretGeneral($workspaceId);

            return [$this->journal->repere($workspaceId), $this->depot->leverToutArreter($workspaceId, $auteur)];
        });
        $etats = $this->serveur === null ? [] : WorkspaceContext::run($workspaceId, fn (): array => $this->reprendreServeur($repere)); // jamais hors contexte : Kumo resterait en pause
        $rearme = $this->depot->toutArreter($workspaceId);
        if ($rearme && $this->serveur instanceof RepriseEspace && array_filter($etats, static fn (EtatReprise $e): bool => $e->etat === EtatReprise::REPRIS) !== []) {
            $serveur = $this->serveur;
            $etats = WorkspaceContext::run($workspaceId, fn (): array => $serveur->repauserEspace()); // réarmé juste après la reprise : le serveur viderait sa file
        }
        $bilan = new BilanReprise($leve, $rearme, $etats);
        if ($etats !== []) {
            $this->depot->journaliser($workspaceId, 'reprise_serveur', $auteur, ['complete' => $bilan->complete(), 'etats' => array_map(static fn (EtatReprise $e): array => ['cible' => $e->cible, 'etat' => $e->etat], $etats)]);
        }
        if ($leve) {
            $this->alerte?->envoyer('Tout arrêter levé', "Auteur : {$auteur}. " . match (true) {
                $bilan->arretRearme => 'REPRISE INCOMPLÈTE : « Tout arrêter » a été armé de nouveau pendant la reprise. Aucun nouveau message ne part.',
                ! $bilan->complete() => 'REPRISE INCOMPLÈTE : ' . count($bilan->nonRepris()) . ' élément(s) en pause ou d’état inconnu. Relancer envoi:reprendre après avoir suivi ses indications.',
                default => 'L’envoi peut reprendre pour cet espace (les freins et le quota restent appliqués).',
            }, 'envoi', 'critique');
        }

        return $bilan;
    }

    /** @return list<EtatReprise> */
    private function reprendreServeur(int $repere): array
    {
        if ($this->serveur instanceof RepriseEspace) {
            return $this->serveur->reprendreEspace($repere);
        }
        try {
            $this->serveur?->reprise();
            $enPause = $this->serveur?->etat()->enPause === true;
        } catch (Throwable $e) {
            return [new EtatReprise('serveur d’envoi', EtatReprise::INCONNU, 'la reprise a échoué (' . class_basename($e) . ') ; relancer envoi:reprendre.')];
        }

        return [new EtatReprise('serveur d’envoi', $enPause ? EtatReprise::EN_PAUSE : EtatReprise::REPRIS, $enPause ? 'le serveur se dit toujours en pause ; relancer envoi:reprendre.' : '')];
    }
}
