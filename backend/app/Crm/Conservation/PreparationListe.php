<?php

namespace App\Crm\Conservation;

use App\Events\NotificationCreated;
use App\Support\TracePanne;
use App\Support\WorkspaceContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Prépare la liste d'un espace : LECTURE SEULE sur les personnes, écriture dans `liste_trois_ans` et la cloche seulement.
 * Rien n'est effacé : une ligne qui n'a plus lieu d'être passe à `retenu = false`. Les décisions prises restent.
 */
final class PreparationListe
{
    public const TRANCHE = 5000;

    public const TYPE_CLOCHE = 'rgpd.liste_trois_ans';

    public const LIEN = '/rgpd/sans-contact';

    /** @return array{retenues: int, sans_date: int} */
    public static function preparer(string $espace): array
    {
        return WorkspaceContext::run($espace, static function () use ($espace): array {
            $debut = CarbonImmutable::now();
            $apres = 0;
            do {
                // Un échange récent suffit à écarter : ces fiches ne sont pas relues en détail.
                $ids = DB::table('contacts')->where('workspace_id', $espace)->whereNull('deleted_at')->where('id', '>', $apres)
                    ->where(static fn ($q) => $q->whereNull('dernier_echange_initiative_at')->orWhere('dernier_echange_initiative_at', '<', DernierContact::limite())
                        ->orWhere('dernier_echange_initiative_at', '>', DernierContact::futur()))
                    ->orderBy('id')->limit(self::TRANCHE)->pluck('id')->map(static fn ($id): int => (int) $id)->all();
                if ($ids === []) {
                    break;
                }
                $apres = $ids[count($ids) - 1];
                self::noter($espace, DernierContact::pour($espace, array_values($ids)), $debut);
            } while (count($ids) === self::TRANCHE);

            DB::table('liste_trois_ans')->where('workspace_id', $espace)->where('retenu', true)->where('prepare_le', '<', $debut)->update(['retenu' => false]);

            $aDecider = self::aDecider($espace)->count();
            $sansDate = DB::table('liste_trois_ans')->where('workspace_id', $espace)->where('retenu', true)->whereNull('dernier_contact_le')->count();
            if ($aDecider > 0 || $sansDate > 0) {
                self::sonner($espace, $aDecider, $sansDate);
            }

            return ['retenues' => $aDecider, 'sans_date' => $sansDate];
        });
    }

    /**
     * Les lignes qui attendent une décision : jamais décidées, « gardées » dont l'échéance est passée, ou dont la demande
     * d'effacement a été close (refusée, expirée…) alors que la fiche est toujours là, après le même délai.
     */
    public static function aDecider(string $espace): Builder
    {
        $close = CarbonImmutable::now()->subMonthsNoOverflow((int) config('crm.liste_trois_ans.report_mois'));

        return DB::table('liste_trois_ans')->where('liste_trois_ans.workspace_id', $espace)->where('retenu', true)->whereNotNull('dernier_contact_le')
            ->where(static fn ($q) => $q->whereNull('decision')
                ->orWhere(static fn ($g) => $g->where('decision', 'garder')->where('reparait_le', '<=', CarbonImmutable::now()->toDateString()))
                ->orWhere(static fn ($g) => $g->where('decision', 'effacer')->whereExists(static fn ($d) => $d->selectRaw('1')->from('rgpd_requests as q')
                    ->whereColumn('q.id', 'liste_trois_ans.demande_id')->where('q.workspace_id', $espace)->whereNotIn('q.status', ['pending', 'processing'])
                    ->whereRaw('COALESCE(q.processed_at, q.updated_at) <= ?', [$close]))));
    }

    /** @param array<int, array{le: ?string, nature: ?string, ancien: bool, en_demande: bool}> $faits */
    private static function noter(string $espace, array $faits, CarbonImmutable $debut): void
    {
        $lignes = [];
        foreach ($faits as $id => $f) {
            if (! $f['en_demande'] && ($f['ancien'] || $f['le'] === null)) {
                $lignes[] = ['workspace_id' => $espace, 'contact_id' => $id, 'dernier_contact_le' => $f['le'], 'nature' => $f['nature'], 'retenu' => true, 'prepare_le' => $debut];
            }
        }
        if ($lignes !== []) {
            DB::table('liste_trois_ans')->upsert($lignes, ['workspace_id', 'contact_id'], ['dernier_contact_le', 'nature', 'retenu', 'prepare_le']);
        }
    }

    /** Une cloche par mois et par personne (propriétaire et administrateurs), sans aucun nom. */
    private static function sonner(string $espace, int $aDecider, int $sansDate): void
    {
        $roles = DB::table('model_has_roles as m')->join('roles as r', 'r.id', '=', 'm.role_id')->whereIn('r.name', ['owner', 'admin'])
            ->where('m.model_type', 'App\\Models\\User')->where(static fn ($q) => $q->where('m.team_id', $espace)->orWhereNull('m.team_id'))->pluck('m.model_id');
        $comptes = DB::table('users')->whereNull('deleted_at')->whereIn('id', $roles)
            ->whereNotExists(static fn ($q) => $q->selectRaw('1')->from('user_workspaces as uw')->whereColumn('uw.user_id', 'users.id')->where('uw.workspace_id', $espace)->whereNotNull('uw.revoked_at'))
            ->pluck('id')->map(static fn ($id): string => (string) $id)->all();
        $deja = DB::table('notifications')->where('workspace_id', $espace)->where('type', self::TYPE_CLOCHE)
            ->where('created_at', '>=', CarbonImmutable::now()->startOfMonth())->pluck('user_id')->map(static fn ($id): string => (string) $id)->all();
        $titre = 'Personnes sans contact depuis plus de 3 ans';
        $corps = $aDecider . ' fiche(s) attendent votre décision : garder ou effacer. '
            . ($sansDate > 0 ? $sansDate . ' fiche(s) sans date connue sont comptées à part. ' : '') . 'Rien n’est effacé sans vous.';

        foreach (array_diff($comptes, $deja) as $compte) {
            try {
                $id = DB::table('notifications')->insertGetId(['workspace_id' => $espace, 'user_id' => $compte, 'type' => self::TYPE_CLOCHE,
                    'title' => $titre, 'body' => $corps, 'action_url' => self::LIEN, 'created_at' => now()]);
                event(new NotificationCreated($espace, $id, self::TYPE_CLOCHE, $titre, $corps, 'info', self::LIEN, $compte));
            } catch (Throwable $e) {
                Log::error('liste_trois_ans : cloche en échec', ['workspace_id' => $espace] + TracePanne::de($e));
            }
        }
    }
}
