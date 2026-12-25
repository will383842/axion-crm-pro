<?php

namespace App\Services\Audiences;

use App\Models\EmailAudience;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Où en est le calcul d'un segment. Au-delà de `seuil_lot` fiches, `refreshed_at` est vidé AVANT le calcul en file : une date
 * vide veut dire « en cours » ou « coupé », jamais « jamais mis à jour ». LECTURE SEULE.
 */
final class SuiviCalcul
{
    /**
     * Un lot plus vieux est tenu pour abandonné. Pas moins : rien ne borne un vrai calcul à quelques heures (deux essais de
     * 10 min par tranche de 5 000 fiches, file partagée entre segments) et `job_batches` ne dit pas quand il a avancé. Relancer
     * un calcul vivant viderait le segment sous lui.
     */
    public const ABANDON_HEURES = 20;

    /**
     * Le début du calcul en cours, par segment. Un lot dont il ne reste que des tâches en échec est fini.
     *
     * @param  list<int>  $ids
     * @return array<int, Carbon>
     */
    public static function enCours(array $ids): array
    {
        $lots = DB::table('job_batches')
            ->whereIn('name', array_map(static fn (int $id): string => "audience-refresh-{$id}", $ids))
            ->whereNull('finished_at')->whereNull('cancelled_at')
            ->whereColumn('pending_jobs', '>', 'failed_jobs')
            ->where('created_at', '>', now()->subHours(self::ABANDON_HEURES)->getTimestamp())
            ->orderBy('created_at')
            ->pluck('created_at', 'name');

        $debuts = [];
        foreach ($lots as $nom => $debut) {
            $debuts[(int) substr((string) $nom, strlen('audience-refresh-'))] = Carbon::createFromTimestamp((int) $debut, config('app.timezone'));
        }

        return $debuts;
    }

    /**
     * Pour l'écran, en deux requêtes au plus. La date vient du segment, sinon du journal, sinon elle n'est pas connue (null).
     *
     * @param  iterable<EmailAudience>  $segments
     * @return array<int, array{calcul_en_cours_depuis: ?string, derniere_mise_a_jour_connue: ?string}>
     */
    public static function pour(iterable $segments): array
    {
        $segments = collect($segments)->keyBy('id');
        $enCours = self::enCours(array_values($segments->map(static fn (EmailAudience $s): int => $s->id)->all()));
        $sansDate = $segments->whereNull('refreshed_at');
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
