<?php

namespace App\Envoi\Imap;

use App\Envoi\Desinscription\EnregistrerOpposition;
use App\Envoi\Desinscription\OpposerAdresse;
use App\Envoi\Reponses\ValidationsExpediteur;
use App\Envoi\Sequence\Evenement;
use App\Envoi\Sequence\Inscriptions;
use App\Envoi\Sequence\LecteurFicheDb;
use App\Envoi\Sequence\ReportAbsence;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;

/**
 * RR-3A : voir `recevoir` (STOP, plainte et rebond dur arrêtent aussi la séquence).
 *
 * S11 — réponse humaine rattachée : la séquence du destinataire s'ARRÊTE (et, comme le veut `Inscriptions`, celles
 * des autres personnes de la même entreprise). Rattachement exact : l'injection du retour -> les messages du
 * séquenceur (`envoi_messages.id_injection`) -> leur inscription. Aucune adresse n'est lue ni écrite ici.
 *
 * S13 (RR-4C) — absence du bureau : aucun arrêt ni nouveau statut ; la prochaine relance est repoussée de 7 jours
 * (`ReportAbsence`, jamais d'avance, jamais sur une inscription arrêtée) ; voir `docs/envoi/rebonds-plaintes-k11.md`.
 *
 * Idempotent (l'événement est tracé une fois par inscription), ajout seul, aucun envoi.
 */
final class RecepteurRetoursSequence implements RecepteurRetours, RecepteurSansEnvoi
{
    public function __construct(
        private readonly Inscriptions $inscriptions,
        private readonly InscriptionsDuRetour $rattachees = new InscriptionsDuRetour,
        private readonly ?OpposerAdresse $opposer = null,
    ) {}

    public static function parDefaut(): self
    {
        return new self(new Inscriptions(new LecteurFicheDb), new InscriptionsDuRetour, new OpposerAdresse(app(EnregistrerOpposition::class)));
    }

    /**
     * RR-3A — réponse : `reponse` ; STOP et plainte : `opposition` (adresse ET entreprise) puis registre (canal `releve`) ;
     * rebond dur : `rebond_dur` (adresse). D'abord les arrêts d'inscriptions, ensuite le registre : l'arrêt ne dépend pas des effets aval.
     */
    public function recevoir(string $workspaceId, RetourDetecte $retour): void
    {
        if ($retour->classe === ClasseRetour::AutoReponse) {
            $maintenant = DateTimeImmutable::createFromInterface(now());
            WorkspaceContext::run($workspaceId, fn () => (new ReportAbsence)->reporter(
                $workspaceId,
                $this->rattachees->pourOuAdresse($workspaceId, $retour->idInjection, $retour->auteur ?? $retour->adresse, 'absence'),
                $maintenant,
            ));

            return;
        }
        if ($retour->classe === ClasseRetour::ValidationDemandee) {
            // Message d'origine pas remis : ses relances attendent qu'une personne tranche ({@see ValidationsExpediteur}).
            WorkspaceContext::run($workspaceId, fn () => ValidationsExpediteur::enregistrer(
                $workspaceId,
                $retour,
                $this->rattachees->pourOuAdresse($workspaceId, $retour->idInjection, $retour->adresse, 'validation'),
            ));

            return;
        }
        $evenement = match ($retour->classe) {
            ClasseRetour::ReponseHumaine => Evenement::REPONSE,
            ClasseRetour::Desinscription, ClasseRetour::Hostile => Evenement::OPPOSITION,
            ClasseRetour::RebondDur => Evenement::REBOND_DUR,
            default => null,
        };
        if ($evenement === null) {
            return;
        }
        $maintenant = DateTimeImmutable::createFromInterface(now());
        WorkspaceContext::run($workspaceId, function () use ($workspaceId, $retour, $maintenant, $evenement): void {
            $fermes = $evenement === Evenement::OPPOSITION ? $this->rattachees->aOpposer($workspaceId, $retour->idInjection) : null;
            $empreintes = [];
            if ($fermes !== null) {
                // Avec toutes les adresses de la conversation : la personne a pu continuer depuis une autre.
                $empreintes = array_unique([ListeSuppression::empreinte($retour->adresse), ...$fermes['adresses'],
                    ...in_array($retour->adresseExpediteur, [null, ''], true) ? [] : [ListeSuppression::empreinte($retour->adresseExpediteur)]]);
                sort($empreintes); // un seul ordre de verrous pour deux STOP qui se croisent
            }
            // Conversation coupée : aucune inscription d'origine ; les oppositions arrêtent et tracent celles de leurs adresses.
            $ids = $fermes['inscriptions'] ?? $this->rattachees->pourOuAdresse($workspaceId, $retour->idInjection, $retour->auteur ?? $retour->adresse, $evenement);
            if ($evenement === Evenement::REBOND_DUR) {
                // Un rebond ne vaut que pour l'adresse où il a eu lieu : une réponse a pu partir vers une autre que celle de l'inscription.
                $ids = DB::table('envoi_inscriptions')->where('workspace_id', $workspaceId)->whereIn('id', $ids)
                    ->where('empreinte_adresse', ListeSuppression::empreinte($retour->adresse))->orderBy('id')->pluck('id')->map(static fn ($v): string => (string) $v)->all();
            }
            if ($ids === [] && $evenement === Evenement::REBOND_DUR) {
                $id = DB::table('envoi_inscriptions')->where('workspace_id', $workspaceId)->where('statut', 'active')
                    ->where('empreinte_adresse', ListeSuppression::empreinte($retour->adresse))->orderBy('id')->value('id');
                $ids = $id === null ? [] : [(string) $id];
            }
            foreach ($ids as $id) {
                $this->inscriptions->evenement($workspaceId, $id, $evenement, $maintenant);
            }
            foreach ($empreintes as $empreinte) {
                $this->opposer($workspaceId, $empreinte);
            }
            if ($fermes !== null && $fermes['coupee']) {
                InscriptionsDuRetour::noterCoupure($workspaceId, $retour->idInjection, $evenement, count($empreintes));
            }
        });
    }

    /** Envoi d'origine inconnu : les inscriptions actives de l'EXPÉDITEUR s'arrêtent ; un STOP met en plus son adresse à l'écart (idempotent). */
    public function recevoirSansEnvoi(string $workspaceId, string $adresse, bool $stop): void
    {
        WorkspaceContext::run($workspaceId, function () use ($workspaceId, $adresse, $stop): void {
            $empreinte = ListeSuppression::empreinte($adresse);
            $ids = DB::table('envoi_inscriptions')->where('workspace_id', $workspaceId)->where('statut', 'active')
                ->where('empreinte_adresse', $empreinte)->orderBy('id')->pluck('id');
            foreach ($ids as $id) {
                $this->inscriptions->evenement($workspaceId, (string) $id, $stop ? Evenement::OPPOSITION : Evenement::REPONSE, DateTimeImmutable::createFromInterface(now()));
            }
            if ($stop) {
                $this->opposer($workspaceId, $empreinte);
            }
        });
    }

    private function opposer(string $workspaceId, string $empreinte): void
    {
        ($this->opposer ?? new OpposerAdresse(app(EnregistrerOpposition::class)))->executer($workspaceId, $empreinte, EnregistrerOpposition::CANAL_RELEVE);
    }
}
