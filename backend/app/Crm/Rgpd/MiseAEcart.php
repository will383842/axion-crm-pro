<?php

namespace App\Crm\Rgpd;

use Illuminate\Support\Facades\DB;

/**
 * L3c-0 (ADR contrat v3 § 6) — MISE À L'ÉCART : le seul geste que le CRM
 * accomplit sur une personne qui s'oppose ou demande l'effacement.
 *
 * Aucune ligne n'est supprimée. La personne n'est plus jamais contactée
 * (`opposition_at`, abonnements désabonnés, contacts à la corbeille douce,
 * candidats à la corbeille douce) ; les données sont GARDÉES, c'est Will qui décide ensuite.
 * À appeler dans le contexte d'espace et la transaction de l'appelant.
 */
final class MiseAEcart
{
    /**
     * @param  array<mixed>  $ids  identifiants `personnes`
     * @return array{personnes: int, abonnements: int}
     */
    public static function personnes(array $ids, string $motif): array
    {
        if ($ids === []) {
            return ['personnes' => 0, 'abonnements' => 0];
        }

        $abonnements = DB::table('abonnements')
            ->whereIn('personne_id', $ids)
            ->where('statut', '!=', 'desabonne')
            ->update([
                'statut' => 'desabonne',
                'desabonne_at' => now(),
                'motif_desabonnement' => $motif,
                'dernier_evenement_at' => now(),
                'updated_at' => now(),
            ]);

        // `opposition_at` déjà posée : elle fait foi, on ne la repousse pas.
        // Le nombre rendu est celui des lignes RÉELLEMENT modifiées : une
        // personne déjà mise à l'écart n'est pas recomptée.
        $personnes = DB::table('personnes')->whereIn('id', $ids)->whereNull('opposition_at')
            ->update(['opposition_at' => now(), 'opposition_motif' => $motif, 'updated_at' => now()]);

        // Opposée PUIS effacée : un motif qui dit LES DEUX. Les écrans ne la nomment plus, et son opposition (art. 21) reste connue.
        // La date du refus ne bouge pas et le nombre rendu ne la compte pas : elle était déjà à l'écart.
        if ($motif === self::MOTIF_EFFACEMENT) {
            DB::table('personnes')->whereIn('id', $ids)->whereRaw("COALESCE(opposition_motif, '') NOT IN (?, ?)", self::MOTIFS_EFFACEE)
                ->update(['opposition_motif' => self::MOTIF_OPPOSEE_EFFACEE, 'updated_at' => now()]);
        }

        return ['personnes' => $personnes, 'abonnements' => $abonnements];
    }

    /**
     * Contacts : corbeille douce (`deleted_at`) + trace dans `metadata`.
     *
     * @param  array<mixed>  $ids
     */
    public static function contacts(array $ids, string $motif): int
    {
        if ($ids === []) {
            return 0;
        }

        return DB::table('contacts')->whereIn('id', $ids)->whereNull('deleted_at')->update([
            'deleted_at' => now(),
            'metadata' => DB::raw(
                "COALESCE(metadata, '{}'::jsonb) || jsonb_build_object('mis_a_l_ecart_le', to_char(now(), 'YYYY-MM-DD'), 'motif', "
                . DB::getPdo()->quote($motif) . ')',
            ),
        ]);
    }

    /**
     * Candidats : corbeille douce (`deleted_at`, la table et le modèle
     * `Candidate` portent `SoftDeletes`) + trace dans `attributes`.
     *
     * @param  array<mixed>  $ids
     */
    public static function candidats(array $ids, string $motif): int
    {
        if ($ids === []) {
            return 0;
        }

        return DB::table('candidates')->whereIn('id', $ids)->whereNull('deleted_at')->update([
            'deleted_at' => now(),
            'attributes' => DB::raw(
                "COALESCE(attributes, '{}'::jsonb) || jsonb_build_object('mis_a_l_ecart_le', to_char(now(), 'YYYY-MM-DD'), 'motif', "
                . DB::getPdo()->quote($motif) . ')',
            ),
            'updated_at' => now(),
        ]);
    }

    /** Motif posé par l'effacement (art. 17) : égal à `SiteGdprService::MOTIF` et au littéral de `GdprErasureService`. */
    public const MOTIF_EFFACEMENT = 'demande_effacement';

    /** `personnes.opposition_motif` seulement : opposée d'abord, effacée ensuite. Ce n'est PAS un simple effacement : l'opposition vaut toujours. */
    public const MOTIF_OPPOSEE_EFFACEE = 'opposition_puis_effacement';

    /** Les motifs d'une personne effacée dans `personnes`, opposée auparavant ou non : à lire ensemble pour savoir si on peut encore la montrer. */
    public const MOTIFS_EFFACEE = [self::MOTIF_EFFACEMENT, self::MOTIF_OPPOSEE_EFFACEE];
}
