<?php

namespace App\Services\Audiences;

use App\Models\EmailAudience;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Où en est le calcul d'un segment. Au-delà de `seuil_lot` fiches, `refreshed_at` est vidé AVANT le calcul en file : une date
 * vide veut dire « en cours » ou « coupé », jamais « jamais mis à jour ». LECTURE SEULE.
 */
final class SuiviCalcul
{
    /**
     * Un lot plus vieux est tenu pour abandonné. Pas moins : rien ne borne un vrai calcul à quelques heures (quatre essais de
     * 10 min par tranche de 5 000 fiches, file partagée entre segments) et `job_batches` ne dit pas quand il a avancé. Relancer
     * un calcul vivant viderait le segment sous lui.
     */
    public const ABANDON_HEURES = 20;

    /** Laravel marque le lot fini juste AVANT le rappel qui écrit la date : entre les deux, le calcul n'est pas coupé. */
    private const CLOTURE_SECONDES = 120;

    /** Au-delà, l'écran ne promet plus que le calcul avance (même durée que `AlerteMiseAJour`). */
    public const LONG_HEURES = 3;

    public const EN_COURS = 'Le segment choisi est en cours de calcul : son nombre de membres est provisoire.';

    public const LONG = 'Le calcul du segment choisi dure plus longtemps que prévu, son nombre de membres est provisoire. S’il n’avance plus, ouvrez le segment et cliquez sur « Mettre à jour ».';

    public const COUPE = 'Le segment choisi n’est pas complet : son calcul n’a pas encore eu lieu, ou n’est pas allé au bout. Ouvrez le segment et cliquez sur « Mettre à jour ».';

    /**
     * Les segments à la composition INCOMPLÈTE, avec la phrase à dire ; un segment absent de la réponse est complet. `refreshed_at` seul fait foi :
     * vidé dans la transaction qui vide les membres, posé seulement quand un calcul est allé au bout. À appeler dans le contexte de l'espace.
     *
     * @param  list<int>  $ids
     * @return array<int, string>
     */
    public static function incomplets(string $ws, array $ids): array
    {
        $sansDate = $ids === [] ? [] : array_values(DB::table('email_audiences')->where('workspace_id', $ws)->whereIn('id', $ids)
            ->whereNull('refreshed_at')->whereNull('deleted_at')->pluck('id')->map(static fn ($id): int => (int) $id)->all());
        $enCours = $sansDate === [] ? [] : self::enCalcul($sansDate, $sansDate);
        $phrases = [];
        foreach ($sansDate as $id) {
            $debut = $enCours[$id] ?? null;
            $phrases[$id] = match (true) {
                $debut === null => self::COUPE,
                $debut->lt(now()->subHours(self::LONG_HEURES)) => self::LONG,
                default => self::EN_COURS,
            };
        }

        return $phrases;
    }

    /**
     * Le début du calcul en cours, par segment. Seul le DERNIER lot compte : un lot plus ancien, même non fini, est dépassé.
     *
     * @param  list<int>  $ids
     * @return array<int, Carbon>
     */
    public static function enCours(array $ids): array
    {
        return self::vivants(self::derniersLots($ids));
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, object{debut: int, fini_le: ?int, vivant: bool}>
     */
    private static function derniersLots(array $ids): array
    {
        $lots = DB::table('job_batches')
            ->whereIn('name', array_map(static fn (int $id): string => "audience-refresh-{$id}", $ids))
            ->where('created_at', '>', now()->subHours(self::ABANDON_HEURES)->getTimestamp())
            ->orderBy('created_at')->orderBy('id')
            ->get(['name', 'created_at', 'finished_at', 'cancelled_at', 'pending_jobs', 'failed_jobs']);

        $derniers = [];
        foreach ($lots as $lot) {
            $derniers[(int) substr((string) $lot->name, strlen('audience-refresh-'))] = (object) [
                'debut' => (int) $lot->created_at,
                'fini_le' => $lot->finished_at === null || $lot->cancelled_at !== null ? null : (int) $lot->finished_at,
                // Un lot dont il ne reste que des tâches en échec est fini, sans que Laravel le date.
                'vivant' => $lot->finished_at === null && $lot->cancelled_at === null && $lot->pending_jobs > $lot->failed_jobs,
            ];
        }

        return $derniers;
    }

    /**
     * @param  array<int, object{debut: int, fini_le: ?int, vivant: bool}>  $lots
     * @return array<int, Carbon>
     */
    private static function vivants(array $lots): array
    {
        $vivants = array_filter($lots, static fn (object $lot): bool => $lot->vivant);
        $directs = self::derniersCalculsDirects(array_keys($vivants));
        // Un calcul direct réussi, commencé après le lot, a tout recalculé : le lot n'est plus en cours.
        $vivants = array_filter($vivants, static fn (object $lot, int $id): bool => ($directs[$id] ?? 0) <= $lot->debut, ARRAY_FILTER_USE_BOTH);

        return array_map(static fn (object $lot): Carbon => self::instant($lot->debut), $vivants);
    }

    /**
     * Le début du dernier calcul direct (sans lot) réussi, noté au journal. La date du segment ne suffirait pas : après un
     * double clic, c'est le premier lot qui l'a posée, et le second vit encore.
     *
     * @param  list<int>  $ids
     * @return array<int, int>
     */
    private static function derniersCalculsDirects(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return DB::table('email_audiences as a')
            ->join('business_events as e', static fn (JoinClause $j) => $j->on('e.workspace_id', '=', 'a.workspace_id')
                ->where('e.resource_type', 'audience')->whereRaw('e.resource_id = a.id::text'))
            ->whereIn('a.id', $ids)
            ->where('e.action', 'audience.refreshed')
            ->groupBy('a.id')
            ->selectRaw("a.id, max((e.context->>'commence_le')::bigint) AS le")
            ->pluck('le', 'id')
            ->map(static fn (mixed $le): int => (int) $le)
            ->all();
    }

    /**
     * Les calculs en cours, et ceux en clôture : lot fini à l'instant, date pas encore écrite. Un lot annulé n'est ni l'un ni l'autre.
     *
     * @param  list<int>  $ids
     * @param  list<int>  $sansDate  ceux de `$ids` qui n'ont pas de date
     * @return array<int, Carbon>
     */
    private static function enCalcul(array $ids, array $sansDate): array
    {
        $lots = self::derniersLots($ids);
        $enCours = self::vivants($lots);
        foreach ($sansDate as $id) {
            $lot = $lots[$id] ?? null;
            if ($lot?->fini_le !== null && $lot->fini_le >= now()->getTimestamp() - self::CLOTURE_SECONDES) {
                $enCours[$id] = self::instant($lot->debut);
            }
        }

        return $enCours;
    }

    private static function instant(int $secondes): Carbon
    {
        return Carbon::createFromTimestamp($secondes, config('app.timezone'));
    }

    /**
     * Pour l'écran, en trois requêtes au plus. La date vient du segment, sinon du journal, sinon elle n'est pas connue (null).
     *
     * @param  iterable<EmailAudience>  $segments
     * @return array<int, array{calcul_en_cours_depuis: ?string, derniere_mise_a_jour_connue: ?string}>
     */
    public static function pour(iterable $segments): array
    {
        $segments = collect($segments)->keyBy('id');
        $ids = static fn (Collection $liste): array => array_values($liste->map(static fn (EmailAudience $s): int => $s->id)->all());
        $sansDate = $segments->whereNull('refreshed_at');
        $enCours = self::enCalcul($ids($segments), $ids($sansDate));
        $journal = $sansDate->isEmpty() ? collect() : DB::table('business_events')
            ->whereIn('workspace_id', $sansDate->pluck('workspace_id')->unique()->values())
            ->where('resource_type', 'audience')
            ->whereIn('resource_id', $sansDate->map(static fn (EmailAudience $s): string => (string) $s->id)->values())
            ->where('action', 'audience.refreshed')
            ->groupBy('resource_id')
            ->selectRaw('resource_id, max(created_at) AS le')
            ->pluck('le', 'resource_id');

        return $segments->map(static function (EmailAudience $s) use ($enCours, $journal): array {
            $connue = $s->refreshed_at ?? (isset($journal[$s->id]) ? Carbon::parse($journal[$s->id])->setTimezone(config('app.timezone')) : null);

            return [
                'calcul_en_cours_depuis' => ($enCours[$s->id] ?? null)?->toIso8601String(),
                'derniere_mise_a_jour_connue' => $connue?->toIso8601String(),
            ];
        })->all();
    }
}
