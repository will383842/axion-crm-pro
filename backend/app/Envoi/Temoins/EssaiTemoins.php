<?php

namespace App\Envoi\Temoins;

use App\Envoi\Chauffe\DepotChauffe;
use App\Envoi\Chauffe\Freins;
use App\Envoi\Contrat\ConsultationAcceptation;
use App\Envoi\Contrat\MessageAEnvoyer;
use App\Envoi\Contrat\ResultatInjection;
use App\Envoi\Contrat\ServeurEnvoi;
use App\Envoi\Depot\DepotSocle;
use App\Envoi\Exceptions\EnvoiRefuse;
use App\Envoi\Exceptions\InjectionIncertaine;
use App\Envoi\Exceptions\RefusDefinitifServeur;
use App\Envoi\FeuVert\JugementDomaines;
use App\Envoi\FeuVert\RaisonsDeRetenue;
use App\Envoi\JourEnvoi;
use App\Envoi\Sequence\DemandeComposition;
use App\Envoi\Sequence\RegistreInjectionsSequence;
use App\Envoi\Sequence\SourceExpeditionDb;
use App\Envoi\Serveur\PauseServeur;
use App\Envoi\Serveur\ServeurEnvoiRefuse;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Message d'essai du jour, un par domaine et par témoin, par la vraie chaîne : même composeur, même expéditeur que la prospection, passerelle, aiguilleur.
 * Rien ici n'autorise un départ : {@see PorteTemoins} et l'aiguilleur décident. Destinataire : l'accès IMAP déposé (`envoi:temoins-acces`),
 * seul endroit où l'adresse d'un témoin est lisible ; aucune fiche du CRM n'est lue pour choisir à qui écrire.
 *
 * Hors séquence : ni inscription, ni `envoi_messages`, ni registre des personnes, ni date d'information, ni chauffe. Le message entre au
 * registre des messages envoyés pour que la relève des témoins le reconnaisse en indésirables.
 */
final class EssaiTemoins
{
    public const ENVOYE = 'envoyé';

    public const DEJA = 'déjà envoyé aujourd’hui';

    public const FLUX = 'prospection';

    private const SUJET = 'Message d’essai de notre serveur';

    private const CORPS = "Bonjour,\n\nCeci est le message d’essai du jour, adressé à une boîte témoin qui nous appartient.\n\nÀ vérifier : boîte de réception, authentification, bouton de désinscription.";

    public function __construct(
        private readonly ServeurEnvoi $serveur,
        private readonly DepotSocle $depot,
        private readonly DepotAccesTemoins $acces,
        private readonly SourceExpeditionDb $expedition,
        private readonly RaisonsDeRetenue $raisons,
        private readonly PauseServeur $pause,
    ) {}

    /**
     * Chaque domaine prêt écrit à chaque témoin ; `$seul` : ce domaine seulement. Rejouable : un témoin déjà servi aujourd'hui par un
     * domaine n'est pas resservi par lui, et ce qu'on sait de sa désinscription est rendu.
     *
     * @return list<array{domaine: string, fournisseur: string, etat: string, detail: string}> jamais d'adresse
     */
    public function envoyer(string $ws, ?string $seul = null): array
    {
        return WorkspaceContext::run($ws, function () use ($ws, $seul): array {
            $lisibles = [];
            foreach ($this->acces->listerAvecPannes($ws)['acces'] as $a) {
                $lisibles[$a->empreinteTemoin] = $a;
            }
            $bilan = [];
            foreach ($seul === null ? $this->domaines($ws) : [$seul] as $domaine) {
                foreach ($this->depot->listerTemoins($ws) as $t) {
                    $a = $lisibles[$t['empreinte']] ?? null;
                    [$etat, $detail] = $a === null ? ['non envoyé', 'aucun accès lisible pour ce témoin : envoi:temoins-acces.'] : $this->unTemoin($ws, $a, $domaine);
                    $bilan[] = ['domaine' => $domaine, 'fournisseur' => (string) $t['fournisseur'], 'etat' => $etat, 'detail' => $detail];
                }
            }

            return $bilan;
        });
    }

    /** @return list<string> les domaines qui ont une boîte active, dans l'ordre des domaines */
    public function domainesPrets(string $ws): array
    {
        return $this->expedition->domainesPrets($ws);
    }

    /**
     * « Tous » : les domaines prêts reliés au vrai serveur ; un domaine pas encore basculé, ou mis à l'écart, ne peut rien envoyer. Aucun en service : tous,
     * et le refus dit pourquoi.
     *
     * @return list<string>
     */
    private function domaines(string $ws): array
    {
        // Un domaine déjà essayé aujourd'hui reste au bilan, même si sa boîte a été fermée depuis : il est dit « déjà envoyé ».
        $essayes = DB::table('envoi_journal_commandes')->where('workspace_id', $ws)->where('commande', 'injection')->where('jour', JourEnvoi::de()->format('Y-m-d'))
            ->whereRaw("(CASE WHEN commande = 'injection' THEN details::jsonb->>'essai' END) = 'temoin'")->selectRaw("details::jsonb->>'domaine' AS domaine")
            ->get()->map(fn ($l): string => (string) ((array) $l)['domaine'])->filter()->all();
        $prets = array_values(array_unique([...$this->domainesPrets($ws), ...$essayes]));
        $faux = DB::table('envoi_domaines')->where('workspace_id', $ws)->where('adaptateur', 'faux')->pluck('nom')->all();
        $ecart = app(JugementDomaines::class)->aLEcart($ws);
        $reels = array_values(array_filter(array_diff($prets, $faux), static fn (string $d): bool => ! in_array(mb_strtolower($d), $ecart, true)));

        return $reels === [] ? $prets : $reels;
    }

    /** @return array{0: string, 1: string} état, détail */
    private function unTemoin(string $ws, AccesTemoin $a, string $domaine): array
    {
        $cle = PreuveDomaine::cle(JourEnvoi::de()->format('Y-m-d'), $a->empreinteTemoin, $domaine);
        try {
            $inj = (new RegistreInjectionsSequence)->reserver($ws, $cle, $domaine) ?? throw new RuntimeException('Domaine d’envoi non relié au serveur d’envoi.');
            // Dérivé de l'injection : le même à chaque reprise de la clé, le registre retrouve donc toujours le message parti.
            $messageId = '<' . substr(hash('sha256', 'essai-temoin:' . $inj['id']), 0, 32) . '@' . $domaine . '>';
            if ($this->serveur instanceof ConsultationAcceptation && $this->serveur->dejaAccepte($ws, $cle) !== null) {
                $this->noterParti($ws, $messageId, $inj['id'], $a->adresse);

                return [self::DEJA, $this->desinscription($ws, $cle)];
            }
            // Après « déjà accepté » : une boîte fermée depuis l'essai ne fait pas dire « non envoyé » d'un témoin servi.
            $expediteur = $this->expedition->boitesActivesDuDomaine($ws, $domaine)[0]['adresse'] ?? throw new RuntimeException('Aucune boîte active sur le domaine de l’essai.');
            $brut = $this->expedition->composeurDuDomaine($ws, $domaine)->composer(new DemandeComposition(
                $ws,
                $a->adresse,
                $expediteur,
                self::SUJET,
                self::CORPS,
                $messageId,
                null,
                [],
                cleEssai: $cle,
            ));
            try {
                $r = $this->serveur->injecter(new MessageAEnvoyer($ws, $a->adresse, $expediteur, self::SUJET, $brut, $cle, $inj['id'], $inj['cheminRetour'], essaiTemoin: true));
            } catch (InjectionIncertaine) {
                $r = ResultatInjection::incertain(JourEnvoi::de()->modify('+1 day'));
            }
            if (! $r->accepte && ! $r->incertain) {
                return ['reporté', $this->raisonDuReport($ws, $domaine)];
            }
            $this->noterParti($ws, $messageId, $inj['id'], $a->adresse);

            return $r->accepte ? [self::ENVOYE, 'à constater dans la boîte, puis envoi:temoins-journee.'] : self::incertain();
        } catch (EnvoiRefuse $e) {
            return $e->getCode() === EnvoiRefuse::ISSUE_INCERTAINE ? self::incertain() : ['refusé', $e->getMessage()];
        } catch (RefusDefinitifServeur|ServeurEnvoiRefuse $e) {
            return ['refusé par le serveur', $e->getMessage()];
        } catch (Throwable $e) { // classe seulement : un message d'exception peut contenir une donnée de personne
            Log::error('envoi.essai_temoin : message non composé ou non remis.', ['workspace_id' => $ws, 'fournisseur' => $a->fournisseur, 'erreur' => $e::class]);

            return ['non envoyé', 'identité de l’espace, domaine de prospection, boîte active ou réglage de désinscription à vérifier (' . class_basename($e) . ').'];
        }
    }

    /** La vraie raison, relue après coup : points rouges d'abord (relancer n'y changerait rien), puis ce qui passe avec le temps ou un geste. */
    private function raisonDuReport(string $ws, string $domaine): string
    {
        $maintenant = now()->toDateTimeImmutable();
        $chauffe = new DepotChauffe;
        $locales = $this->pause->pausesLocales($ws, $maintenant);
        $raisons = array_filter([
            ...array_map(static fn (string $r): string => explode(' : ', $r, 2)[0], $this->raisons->pour($ws)),
            Freins::dansFenetreEnvoi($maintenant) ? null : 'hors de la plage d’envoi, 8 h à 19 h (heure de Paris)',
            Freins::santeSilencieuse($chauffe->dernierBattement(), $maintenant) ? 'serveur sans contrôle récent (envoi:sante)' : null,
            $locales === [] ? null : 'pause active : ' . implode(', ', $locales),
            $chauffe->domaineEnPause($ws, $domaine) === null ? null : 'domaine d’envoi en pause',
            $this->pause->consigne($ws),
        ]);

        return $raisons === [] ? 'plafond du jour atteint, réponses en attente de traitement, ou serveur d’envoi qui fait attendre (s’il se dit en pause : envoi:reprendre, qui lève aussi « Tout arrêter »). Relancer.' : implode(' ; ', $raisons);
    }

    /** Clé `temoin-…` de l'injection, ou null : ce n'est pas un essai aux témoins. À appeler dans le contexte d'espace. */
    public static function cleDeLInjection(string $ws, string $idInjection): ?string
    {
        if (! Str::isUuid($idInjection)) {
            return null;
        }
        $cle = DB::table('envoi_injections_locales')->where('workspace_id', $ws)->where('id_injection', $idInjection)->value('cle_idempotence');

        return is_string($cle) && preg_match('/^temoin-\d{4}-\d{2}-\d{2}-/', $cle) === 1 ? $cle : null;
    }

    /** @return array{0: string, 1: string} */
    private static function incertain(): array
    {
        return ['issue incertaine', 'le message est peut-être parti : jamais renvoyé aujourd’hui.'];
    }

    /** Un échec ici ne change pas l'issue de l'envoi ; relancer la commande réécrit la ligne. */
    private function noterParti(string $ws, string $messageId, string $id, string $adresse): void
    {
        try {
            DB::table('envoi_messages_envoyes')->insertOrIgnore([
                'workspace_id' => $ws, 'message_id_empreinte' => hash('sha256', 'mid:' . trim($messageId, '<>')),
                'id_injection' => $id, 'empreinte_destinataire' => ListeSuppression::empreinte($adresse),
            ]);
        } catch (Throwable $e) {
            Log::critical('envoi.essai_temoin : message parti mais absent du registre, relancer envoi:temoins-envoyer.', ['workspace_id' => $ws, 'erreur' => $e::class]);
        }
    }

    private function desinscription(string $ws, string $cle): string
    {
        $le = LienEssai::recueA($ws, $cle);

        return $le === null ? 'désinscription pas encore reçue.' : "désinscription reçue à {$le}.";
    }
}
