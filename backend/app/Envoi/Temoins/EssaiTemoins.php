<?php

namespace App\Envoi\Temoins;

use App\Envoi\Contrat\ConsultationAcceptation;
use App\Envoi\Contrat\MessageAEnvoyer;
use App\Envoi\Contrat\ResultatInjection;
use App\Envoi\Contrat\ServeurEnvoi;
use App\Envoi\Depot\DepotSocle;
use App\Envoi\Exceptions\EnvoiRefuse;
use App\Envoi\Exceptions\InjectionIncertaine;
use App\Envoi\Exceptions\RefusDefinitifServeur;
use App\Envoi\JourEnvoi;
use App\Envoi\Sequence\DemandeComposition;
use App\Envoi\Sequence\RegistreInjectionsSequence;
use App\Envoi\Sequence\SourceExpeditionDb;
use App\Envoi\Serveur\ServeurEnvoiRefuse;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Message d'essai du jour, un par témoin, par la vraie chaîne : même composeur, même expéditeur que la prospection, passerelle, aiguilleur.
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
    ) {}

    /**
     * Rejouable : un témoin déjà servi aujourd'hui n'est pas resservi, et ce qu'on sait de sa désinscription est rendu.
     *
     * @return list<array{fournisseur: string, etat: string, detail: string}> jamais d'adresse
     */
    public function envoyer(string $ws): array
    {
        return WorkspaceContext::run($ws, function () use ($ws): array {
            $lisibles = [];
            foreach ($this->acces->listerAvecPannes($ws)['acces'] as $a) {
                $lisibles[$a->empreinteTemoin] = $a;
            }
            $bilan = [];
            foreach ($this->depot->listerTemoins($ws) as $t) {
                $a = $lisibles[$t['empreinte']] ?? null;
                [$etat, $detail] = $a === null ? ['non envoyé', 'aucun accès lisible pour ce témoin : envoi:temoins-acces.'] : $this->unTemoin($ws, $a);
                $bilan[] = ['fournisseur' => (string) $t['fournisseur'], 'etat' => $etat, 'detail' => $detail];
            }

            return $bilan;
        });
    }

    /** @return array{0: string, 1: string} état, détail */
    private function unTemoin(string $ws, AccesTemoin $a): array
    {
        $cle = 'temoin-' . JourEnvoi::de()->format('Y-m-d') . '-' . substr($a->empreinteTemoin, 0, 32);
        try {
            $exp = $this->expedition->parametresPour($ws, self::FLUX);
            $inj = (new RegistreInjectionsSequence)->reserver($ws, $cle, $exp->domaine) ?? throw new RuntimeException('Domaine d’envoi non relié au serveur d’envoi.');
            // Dérivé de l'injection : le même à chaque reprise de la clé, le registre retrouve donc toujours le message parti.
            $messageId = '<' . substr(hash('sha256', 'essai-temoin:' . $inj['id']), 0, 32) . '@' . $exp->domaine . '>';
            // Le POST de désinscription est réel, mais il oppose cette adresse fictive du jour : sinon un témoin serait opposé dès le premier jour,
            // et trois jours de POST effectif seraient impossibles. « STOP » par retour de courriel, lui, oppose vraiment le témoin.
            $fictive = $cle . '@temoins.invalid';
            if ($this->serveur instanceof ConsultationAcceptation && $this->serveur->dejaAccepte($ws, $cle) !== null) {
                $this->noterParti($ws, $messageId, $inj['id'], $a->adresse);

                return [self::DEJA, $this->desinscription($ws, $fictive)];
            }
            $brut = $this->expedition->composeurPour($ws, self::FLUX)->composer(new DemandeComposition(
                $ws,
                $a->adresse,
                $exp->expediteur,
                self::SUJET,
                self::CORPS,
                $messageId,
                null,
                [],
                adresseDuLien: $fictive,
            ));
            try {
                $r = $this->serveur->injecter(new MessageAEnvoyer($ws, $a->adresse, $exp->expediteur, self::SUJET, $brut, $cle, $inj['id'], $inj['cheminRetour'], essaiTemoin: true));
            } catch (InjectionIncertaine) {
                $r = ResultatInjection::incertain(JourEnvoi::de()->modify('+1 day'));
            }
            if (! $r->accepte && ! $r->incertain) {
                return ['reporté', 'hors de 8 h à 19 h, plafond du jour, pause, frein, ou serveur sans contrôle récent (envoi:sante). Relancer.'];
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

    private function desinscription(string $ws, string $fictive): string
    {
        $l = DB::selectOne(
            "SELECT to_char(min(enregistree_le) AT TIME ZONE 'Europe/Paris', 'HH24:MI:SS') AS le FROM envoi_oppositions WHERE workspace_id = ? AND empreinte_adresse = ? AND canal IN ('page', 'one_click')",
            [$ws, ListeSuppression::empreinte($fictive)],
        );

        return $l?->le === null ? 'désinscription pas encore reçue.' : "désinscription reçue à {$l->le}.";
    }
}
