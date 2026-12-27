<?php

namespace App\Crm\Rgpd;

use App\Crm\Joignabilite\RecalculCible;
use App\Support\WorkspaceContext;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Query\Builder;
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

        // Quatre voies n'écrivent le refus que dans `opt_out` (site, console presse, campagne) : opposée ainsi PUIS effacée, son motif dit aussi les deux.
        if ($motif === self::MOTIF_EFFACEMENT) {
            // Lues d'abord : `CaptureRefus` ne sait relire qu'une modification sans sous-requête, sinon la reprise après restauration y voit un trou.
            $opposees = DB::table('personnes')->whereIn('id', $ids)->where('opposition_motif', $motif)
                ->whereExists(static fn (Builder $q): Builder => $q->selectRaw('1')->from('opt_out')->where('scope', 'business')
                    ->whereColumn('opt_out.email_hash', 'personnes.email_hash')->whereRaw('NOT ' . CauseEffacement::LIGNE))->pluck('id')->all();
            $opposees === [] || DB::table('personnes')->whereIn('id', $opposees)->where('opposition_motif', $motif)
                ->update(['opposition_motif' => self::MOTIF_OPPOSEE_EFFACEE, 'updated_at' => now()]);
        }

        RecalculCible::adresses(DB::table('personnes')->whereIn('id', $ids)->whereNotNull('email')->pluck('email')->all());

        return ['personnes' => $personnes, 'abonnements' => $abonnements];
    }

    /**
     * Effacée PUIS opposée : sans ce motif, son refus passerait pour un simple effacement et son numéro resterait appelable. Lu dans la ligne au moment
     * d'écrire : un effacement traité au même instant compte aussi. Tout autre motif reste tel quel.
     */
    public static function motifApresOpposition(): Expression
    {
        return DB::raw(sprintf("CASE WHEN opposition_motif = '%s' THEN '%s' ELSE opposition_motif END", self::MOTIF_EFFACEMENT, self::MOTIF_OPPOSEE_EFFACEE));
    }

    /**
     * Une opposition générale arrive : si la personne avait été effacée dans cet espace, sa fiche retient aussi le refus. À appeler MÊME si l'adresse est déjà
     * dans `opt_out` : c'est justement l'effacement qui l'y a mise. Aucune condition sur le motif dans le filtre : la ligne tenue par un effacement en cours
     * serait sautée au lieu d'être attendue. Dans le contexte de l'espace.
     *
     * @param  ?string  $cle  `person_key`, quand l'appelant la connaît
     */
    public static function retenirOpposition(string $espace, ?string $empreinte, ?string $cle = null): void
    {
        self::inscrireApresEffacement($empreinte);
        DB::table('personnes')->where('workspace_id', $espace)
            ->where(static fn (Builder $q): Builder => $q->whereIn('email_hash', array_filter([$empreinte]))->orWhereIn('person_key', array_filter([$cle])))
            ->update(['opposition_motif' => self::motifApresOpposition(), 'updated_at' => DB::raw(sprintf("CASE WHEN opposition_motif = '%s' THEN now() ELSE updated_at END", self::MOTIF_EFFACEMENT))]);
    }

    /**
     * Une fiche `contacts` seule n'a pas de ligne `personnes` : son refus n'aurait aucune trace, puisque l'effacement a déjà mis l'adresse dans `opt_out`.
     * Une ligne de plus le dit, une seule fois. Ajout seul : celles de l'effacement ne changent pas.
     */
    private static function inscrireApresEffacement(?string $empreinte): void
    {
        $lignes = static fn (string $cause): bool => DB::table('opt_out')->where('scope', 'business')
            ->where('email_hash', $empreinte)->whereRaw($cause)->exists();
        if ($empreinte !== null && $lignes(CauseEffacement::LIGNE) && ! $lignes('NOT ' . CauseEffacement::LIGNE)) {
            DB::table('opt_out')->insert(['email_hash' => $empreinte, 'scope' => 'business',
                'source' => 'opposition_apres_effacement', 'reason' => 'gdpr_art21', 'created_at' => now()]);
        }
    }

    /** Une opposition qui vaut pour tous les espaces, comme sa ligne dans `opt_out` : {@see self::retenirOpposition()} dans chacun. */
    public static function retenirOppositionPartout(string $empreinte): void
    {
        foreach (EffacementCoordonneesFiches::espaces() as $espace) {
            WorkspaceContext::run($espace, static fn () => self::retenirOpposition($espace, $empreinte));
        }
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

        $masques = DB::table('contacts')->whereIn('id', $ids)->whereNull('deleted_at')->update([
            'deleted_at' => now(),
            'metadata' => DB::raw(
                "COALESCE(metadata, '{}'::jsonb) || jsonb_build_object('mis_a_l_ecart_le', to_char(now(), 'YYYY-MM-DD'), 'motif', "
                . DB::getPdo()->quote($motif) . ')',
            ),
        ]);
        RecalculCible::fichesDesContacts($ids);

        return $masques;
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
