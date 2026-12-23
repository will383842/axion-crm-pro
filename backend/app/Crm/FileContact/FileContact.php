<?php

namespace App\Crm\FileContact;

use App\Crm\Campagnes\EligibiliteAdresse;
use App\Crm\Collecte\OppositionParCanal;
use App\Crm\NePasDemarcher\NePasDemarcher;
use App\Crm\Opposition\StatutOpposition;
use App\Crm\Telephone\NormaliseurTelephone;
use App\Support\WorkspaceContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * V4-15 — rassemble les faits d'un espace et les soumet à {@see RegleContact}. LECTURE SEULE : aucun état changé,
 * aucune fonction d'appel, de SMS ou d'envoi. Aucun écran ne le consomme encore. Échec fermé : toute erreur ⇒ rien.
 *
 * V4-25 ne garde que le compteur et la DERNIÈRE tentative d'une affaire : si celle-ci a moins de 30 jours, tout le
 * compteur est compté dans les 30 jours. On peut proposer trop peu, jamais trop.
 */
final class FileContact
{
    private const ETAPES = ['a_contacter', 'contacte'];

    private const LIMITE_CANDIDATS = 500;

    /** @return array{fermeture: ?string, proposables: list<int>, ecartes: array<int, list<string>>} */
    public function construire(string $workspaceId, ?CarbonImmutable $maintenant = null): array
    {
        $t = $maintenant ?? CarbonImmutable::now('UTC');

        try {
            return WorkspaceContext::run($workspaceId, function () use ($workspaceId, $t): array {
                $historique = $this->historique($workspaceId, $t);

                return (new RegleContact)->evaluer(
                    ReglagesFileContact::lire($workspaceId),
                    $t,
                    $this->candidats($workspaceId, $historique),
                    $historique['personnes_du_jour'],
                );
            });
        } catch (Throwable $e) {
            report($e);

            return ['fermeture' => 'illisible', 'proposables' => [], 'ecartes' => []];
        }
    }

    /**
     * Tentatives et refus de TOUTES les affaires de l'espace (ouvertes ou non), rangés par numéro et par contact.
     *
     * @return array{cles: array<string, array{n: int, jour: bool, resultat: ?string}>, personnes_du_jour: int}
     */
    private function historique(string $workspaceId, CarbonImmutable $t): array
    {
        $cles = $duJour = [];
        $depuis = $t->subDays(30);
        $aujourdhui = $t->setTimezone(ReglagesFileContact::FUSEAU)->toDateString();
        $lignes = DB::table('deals as d')
            ->leftJoin('contacts as c', static fn ($j) => $j->on('c.id', '=', 'd.primary_contact_id')->on('c.workspace_id', '=', 'd.workspace_id'))
            ->where('d.workspace_id', $workspaceId)
            ->where(static fn ($q) => $q->whereNotNull('d.derniere_tentative_le')->orWhereNotNull('d.derniere_tentative_resultat'))
            ->get(['d.id', 'd.primary_contact_id', 'c.phone', 'd.nb_tentatives_contact', 'd.derniere_tentative_le', 'd.derniere_tentative_resultat']);

        foreach ($lignes as $l) {
            $le = $l->derniere_tentative_le === null ? null : CarbonImmutable::parse((string) $l->derniere_tentative_le);
            $jour = $le !== null && $le->setTimezone(ReglagesFileContact::FUSEAU)->toDateString() === $aujourdhui;
            $miennes = $this->cles($l->primary_contact_id, $l->phone, (int) $l->id);
            if ($jour) {
                $duJour[$miennes[0]] = true;
            }
            foreach ($miennes as $cle) {
                $h = $cles[$cle] ?? ['n' => 0, 'jour' => false, 'resultat' => null];
                $h['n'] += $le !== null && $le->greaterThanOrEqualTo($depuis) ? max(1, (int) $l->nb_tentatives_contact) : 0;
                $h['jour'] = $h['jour'] || $jour;
                // Un refus, quel que soit son âge, l'emporte sur tout autre résultat.
                $h['resultat'] = $h['resultat'] === 'refus' || $l->derniere_tentative_resultat === 'refus' ? 'refus' : $h['resultat'];
                $cles[$cle] = $h;
            }
        }

        return ['cles' => $cles, 'personnes_du_jour' => count($duJour)];
    }

    /** @return non-empty-list<string> la première clé désigne la personne (numéro, sinon contact, sinon affaire) */
    private function cles(mixed $contactId, mixed $telephone, int $affaire): array
    {
        $numero = is_string($telephone) ? NormaliseurTelephone::internationale($telephone) : null;
        $cles = array_merge($numero !== null ? ["t:{$numero}"] : [], $contactId !== null ? ["c:{$contactId}"] : []);

        return $cles === [] ? ["a:{$affaire}"] : $cles;
    }

    /**
     * @param  array{cles: array<string, array{n: int, jour: bool, resultat: ?string}>, personnes_du_jour: int}  $historique
     * @return list<array{id: int, personne: string, telephone: ?string, base_legale: ?string, entreprise_individuelle: bool, opposee: bool, exclusions: list<string>, tentatives_30j: int, tentee_aujourdhui: bool, dernier_resultat: ?string, relance_le: ?CarbonImmutable}>
     */
    private function candidats(string $workspaceId, array $historique): array
    {
        $lignes = DB::table('deals as d')
            ->join('companies as s', static fn ($j) => $j->on('s.id', '=', 'd.company_id')->on('s.workspace_id', '=', 'd.workspace_id'))
            ->leftJoin('contacts as c', static fn ($j) => $j->on('c.id', '=', 'd.primary_contact_id')->on('c.workspace_id', '=', 'd.workspace_id'))
            ->where('d.workspace_id', $workspaceId)->where('d.status', 'open')->whereIn('d.etape', self::ETAPES)
            ->orderByRaw('d.derniere_tentative_le ASC NULLS FIRST')->orderBy('d.id')->limit(self::LIMITE_CANDIDATS)
            ->get([
                'd.id', 'd.primary_contact_id', 'd.derniere_tentative_resultat', 'd.prochaine_relance_le',
                'c.phone', 'c.email', 'c.legal_basis', 'c.person_key', 'c.deleted_at as contact_supprime',
                's.siren', 's.legal_form', 's.deleted_at as societe_supprimee', 's.insee_non_diffusible_le', 's.insee_ferme_le',
            ])->all();

        $statuts = (new StatutOpposition)->pourLignes($workspaceId, array_column(array_map(
            static fn (\stdClass $l): array => ['id' => $l->id, 'email' => $l->email, 'siren' => $l->siren],
            $lignes,
        ), null, 'id'));
        $exclus = NePasDemarcher::exclues($workspaceId, array_values(array_map(static fn (\stdClass $l): string => trim((string) $l->siren), $lignes)));
        $canaux = new OppositionParCanal;

        return array_values(array_map(function (\stdClass $l) use ($workspaceId, $historique, $statuts, $exclus, $canaux): array {
            $telephone = is_string($l->phone) && trim($l->phone) !== '' ? $l->phone : null;
            $cles = $this->cles($l->primary_contact_id, $telephone, (int) $l->id);
            $passe = array_values(array_intersect_key($historique['cles'], array_flip($cles)));
            $refus = in_array('refus', array_column($passe, 'resultat'), true);
            $exclusions = array_keys(array_filter([
                'sans_contact' => $l->primary_contact_id === null,
                'fiche_supprimee' => $l->contact_supprime !== null || $l->societe_supprimee !== null,
                'ne_pas_demarcher' => isset($exclus[trim((string) $l->siren)]),
                'non_diffusible' => $l->insee_non_diffusible_le !== null,
                'entreprise_fermee' => $l->insee_ferme_le !== null,
            ]));
            $opposee = $statuts[$l->id]['opposee']
                || ($telephone !== null && in_array('appel', $canaux->canauxOpposes($workspaceId, null, $telephone), true))
                || ($l->person_key !== null && DB::table('personnes')->where('workspace_id', $workspaceId)
                    ->where('person_key', $l->person_key)->whereNotNull('opposition_at')->exists());

            return [
                'id' => (int) $l->id,
                'personne' => $cles[0],
                'telephone' => $telephone,
                'base_legale' => $l->legal_basis,
                'entreprise_individuelle' => EligibiliteAdresse::estEntrepriseIndividuelle($l->legal_form),
                'opposee' => $opposee,
                'exclusions' => $exclusions,
                'tentatives_30j' => $passe === [] ? 0 : max(array_column($passe, 'n')),
                'tentee_aujourdhui' => in_array(true, array_column($passe, 'jour'), true),
                'dernier_resultat' => $refus ? 'refus' : $l->derniere_tentative_resultat,
                'relance_le' => $l->prochaine_relance_le === null ? null : CarbonImmutable::parse((string) $l->prochaine_relance_le),
            ];
        }, $lignes));
    }
}
