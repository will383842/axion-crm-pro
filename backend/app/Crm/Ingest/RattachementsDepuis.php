<?php

namespace App\Crm\Ingest;

use App\Crm\Doublons\FusionFiches;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * MC-05 — quelque chose s'est-il rattaché à une fiche que le lot a créée ? Si oui, elle reste.
 *
 * Listes FERMÉES, comparées au catalogue de la base par une garde (`AnnulerLotEnrichissementTest`) : une table nouvelle qui désigne une
 * personne ou une entreprise rougit tant qu'elle n'est pas ici. Ce que le lot a lui-même posé (sa provenance, ses propositions, ses propres
 * personnes parties à la corbeille) ne compte pas, ni ce qu'un autre lot, annulé lui aussi, y avait posé. Lecture seule.
 */
final class RattachementsDepuis
{
    /** Table.colonne => condition en plus (références sans clé étrangère). */
    private const PERSONNE = [
        'activities.contact_id' => null, 'activities.subject_id' => "subject_type = 'contact'", 'audience_members.contact_id' => null,
        'business_events.resource_id' => "resource_type = 'contact'", 'contacts_provenances_tiers.contact_id' => null, 'crm_notes.contact_id' => null,
        'crm_tasks.contact_id' => null, 'deals.primary_contact_id' => null, 'email_sends.contact_id' => null, 'email_threads.contact_id' => null,
        'envoi_inscriptions.contact_id' => null, 'envoi_liens_desinscription.contact_id' => null, 'envoi_registre_envois.contact_id' => null,
        'envoi_reponses_classements.contact_id' => null, 'journalists.contact_id' => null, 'linkedin_invitations.contact_id' => null,
        'linkedin_messages.contact_id' => null, 'linkedin_sequence_runs.contact_id' => null, 'listes_manuelles_membres.contact_id' => null,
        // Une décision humaine retient la fiche ; une ligne seulement préparée par la tâche mensuelle, non.
        'liste_trois_ans.contact_id' => 'decision IS NOT NULL',
        'personnes.contact_id' => null, 'pl_prospects.contact_id' => null, 'propositions_champs.entite_id' => "entite = 'personne'",
        'relations_linkedin.contact_id' => null,
        'reseau_enrichissements.cible_contact_id' => null, 'reseau_enrichissements_journal.entite_id' => "entite = 'personne'",
    ];

    /** En plus de celles que la fusion de fiches connaît déjà. */
    private const ENTREPRISE = [
        'contacts_retires.company_id' => null, 'envoi_inscriptions.entreprise_id' => null, 'envoi_inscriptions_evenements.entreprise_id' => null,
        'envoi_registre_envois.entreprise_id' => null, 'fusions_fiches.absorbee_id' => null, 'fusions_fiches.garde_id' => null,
        'propositions_champs.entite_id' => "entite = 'entreprise'", 'reseau_enrichissements.cible_entreprise_id' => null,
        'reseau_enrichissements_journal.entite_id' => "entite = 'entreprise'",
    ];

    /** Volontairement pas lues, avec la raison. */
    public const HORS_CONTROLE = [
        'fusions_empreintes.contact_id' => 'Illisible par le rôle applicatif (empreintes salées) ; la fusion elle-même est vue par `fusions_fiches`.',
    ];

    /** @return list<string> « table.colonne » contrôlées pour ce type de fiche */
    public static function colonnes(string $entite): array
    {
        return array_keys(self::references($entite));
    }

    /**
     * @param  array{lots: list<string>, enrichissements: list<int>, references: list<string>, depuis: CarbonInterface, personnes_parties: list<int>}  $du  ce que les lots annulés ont posé eux-mêmes
     * @return list<string> tables où quelque chose s'est rattaché (vide : rien)
     */
    public static function trouver(string $entite, int $id, ?string $clePersonne, array $du): array
    {
        $trouvees = [];
        foreach (self::references($entite) as $reference => $condition) {
            [$table, $colonne] = explode('.', $reference);
            $q = DB::table($table)->where($colonne, $id);
            if ($condition !== null) {
                $q->whereRaw($condition);
            }
            self::sansCelles($q, $table, $entite, $du);
            if ($q->exists()) {
                $trouvees[$table] = true;
            }
        }
        // Un appel ou une note se pose aussi sur la PERSONNE (sa clé), sans nommer la fiche.
        if ($clePersonne !== null && DB::table('activities')->where('person_key', $clePersonne)->where('created_at', '>=', $du['depuis'])->exists()) {
            $trouvees['activities'] = true;
        }

        return array_keys($trouvees);
    }

    /** @return array<string, ?string> */
    private static function references(string $entite): array
    {
        return $entite === 'personne' ? self::PERSONNE : array_fill_keys(FusionFiches::REFERENCES, null) + FusionFiches::REFERENCES_SANS_CLE + self::ENTREPRISE;
    }

    /** @param  array{lots: list<string>, enrichissements: list<int>, references: list<string>, depuis: CarbonInterface, personnes_parties: list<int>}  $du */
    private static function sansCelles(Builder $q, string $table, string $entite, array $du): void
    {
        match ($table) {
            'contacts_provenances_tiers' => $q->whereNotIn('reference_externe', $du['references']),
            'propositions_champs' => $q->where(fn (Builder $w) => $w->whereNull('reference_externe')->orWhereNotIn('reference_externe', $du['references'])),
            'reseau_enrichissements' => $q->whereNotIn('id', $du['enrichissements']),
            'reseau_enrichissements_journal' => $q->whereNotIn('lot_id', $du['lots']),
            'contacts' => $q->whereNotIn('id', $du['personnes_parties']),
            default => null,
        };
    }
}
