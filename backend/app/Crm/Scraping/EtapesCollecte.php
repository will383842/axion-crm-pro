<?php

namespace App\Crm\Scraping;

use App\Jobs\LaunchZoneScrapingJob;
use App\Models\ScraperRun;
use App\Models\ScrapingCampaign;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Les zones prévues d'une collecte (zone × source de découverte) : lesquelles sont parties, reportées par une pause, finies.
 *
 * Une zone arrêtée par une pause laisse un relevé « annulé » au motif `MOTIF_PAUSE`. « Reprendre » le remet en file, une seule
 * fois : le relevé est pris par un UPDATE conditionné, dans la même transaction que l'envoi en file. Rien n'est supprimé.
 */
final class EtapesCollecte
{
    /** Sources de découverte traitées par LaunchZoneScrapingJob (file Laravel). */
    public const SOURCES_BACKEND = ['insee', 'france_travail'];

    /** Sources de découverte traitées par les workers Node BullMQ. */
    public const SOURCES_NODE = ['google_maps', 'pages_jaunes'];

    public const MOTIF_PAUSE = 'campagne_paused';

    private const STATUTS_FINIS = ['success', 'completed', 'partial', 'failed', 'cancelled'];

    /**
     * Dans un ordre stable (le curseur `runs_total` en dépend), sans doublon. Seules les zones de type département sont prises
     * en charge ; les sources d'enrichissement passent par le WaterfallOrchestrator, jamais ici.
     *
     * @return list<array{zone: array<string, mixed>, source: string}>
     */
    public static function prevues(ScrapingCampaign $campaign): array
    {
        $etapes = [];
        foreach ($campaign->zones ?? [] as $zone) {
            if (($zone['type'] ?? null) !== 'department' || ! ($zone['code'] ?? null)) {
                continue;
            }
            foreach (array_intersect($campaign->sources ?? [], [...self::SOURCES_BACKEND, ...self::SOURCES_NODE]) as $source) {
                $etapes[self::cle((string) $source, (string) $zone['code'])] ??= ['zone' => $zone, 'source' => (string) $source];
            }
        }

        return array_values($etapes);
    }

    /** @return Builder<ScraperRun> relevés des zones arrêtées par une pause et pas encore reparties */
    public static function reportees(int $campaignId): Builder
    {
        return ScraperRun::query()->where('campaign_id', $campaignId)->where('status', 'cancelled')
            ->where('response_payload->motif_arret', self::MOTIF_PAUSE)->whereNull('response_payload->reprise');
    }

    /** Remet en file une zone reportée. Faux si une autre tâche l'a prise, ou si la collecte n'est plus en cours sur ce départ. */
    public static function reprendre(ScrapingCampaign $campaign, ScraperRun $releve, int $delai): bool
    {
        return DB::transaction(static function () use ($campaign, $releve, $delai): bool {
            if ($campaign->departEnCours()->lockForUpdate()->first(['id']) === null
                || self::reportees($campaign->id)->whereKey($releve->id)->update(['response_payload->reprise' => true]) === 0) {
                return false;
            }
            $demande = $releve->request_payload ?? [];
            $job = new LaunchZoneScrapingJob(
                (string) $campaign->workspace_id,
                (string) $demande['department'],
                null,
                null,
                (int) $demande['limit'],
                $campaign->id,
                $releve->source,
            );
            $job->dejaTraitees = (int) ($releve->response_payload['reprendre_a'] ?? $releve->response_payload['companies_processed'] ?? 0);
            // `beforeCommit` : en file AVANT la validation de la prise, pour qu'un échec de mise en file l'annule.
            dispatch($job->pourEspace((string) $campaign->workspace_id)->auDepart($campaign->jetonDepart())->beforeCommit())
                ->delay(now()->addSeconds($delai));

            return true;
        });
    }

    /** Toutes les zones prévues sont parties, et le dernier relevé de chacune est fini (une zone reportée ne l'est pas). */
    public static function toutesFinies(ScrapingCampaign $campaign): bool
    {
        $etapes = self::prevues($campaign);
        if ($campaign->runs_total < count($etapes)) {
            return false;
        }
        // Rien de pris en charge au plan : seul le compte des passages renseigne.
        if ($etapes === []) {
            return $campaign->runs_total > 0 && $campaign->runs_completed >= $campaign->runs_total;
        }

        $finies = [];
        foreach (DB::select(
            "SELECT DISTINCT ON (source, zone) source, zone, status, motif FROM (
                SELECT id, source, status, response_payload->>'motif_arret' AS motif,
                       COALESCE(request_payload->>'department', request_payload->'zone'->>'code') AS zone
                  FROM scraper_runs WHERE campaign_id = ?
             ) releves ORDER BY source, zone, id DESC",
            [$campaign->id],
        ) as $r) {
            $finies[self::cle((string) $r->source, (string) $r->zone)] = in_array($r->status, self::STATUTS_FINIS, true) && $r->motif !== self::MOTIF_PAUSE;
        }
        foreach ($etapes as $etape) {
            if (! ($finies[self::cle($etape['source'], (string) $etape['zone']['code'])] ?? false)) {
                return false;
            }
        }

        return true;
    }

    private static function cle(string $source, string $zone): string
    {
        return $source . '|' . $zone;
    }
}
