<?php

namespace App\Crm\Scraping;

use App\Jobs\LaunchZoneScrapingJob;
use App\Models\ScraperRun;
use App\Models\ScrapingCampaign;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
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

    /** @return Builder<ScraperRun> relevés des zones arrêtées par une pause et pas encore reparties ; un relevé plus récent de la même zone et de la même source l'emporte */
    public static function reportees(int $campaignId): Builder
    {
        return ScraperRun::query()->where('campaign_id', $campaignId)->where('status', 'cancelled')
            ->where('response_payload->motif_arret', self::MOTIF_PAUSE)->whereNull('response_payload->reprise')
            ->whereRaw('NOT EXISTS (SELECT 1 FROM scraper_runs plus_recent WHERE plus_recent.campaign_id = scraper_runs.campaign_id
                AND plus_recent.id > scraper_runs.id AND plus_recent.source = scraper_runs.source
                AND ' . self::zoneSql('plus_recent') . ' = ' . self::zoneSql('scraper_runs') . ')');
    }

    /**
     * Prend la prochaine place libre : une zone tous les `60 / max_requests_per_minute` secondes, toutes origines confondues (premier
     * lancement, suite, zones reportées). Une zone reportée part donc après celles encore en file. À appeler dans la transaction qui
     * met la zone en file : la collecte reste verrouillée, et un échec rend la place.
     *
     * @param  int  $dejaLancees  zones déjà lancées : situe la file d'une collecte partie avant que cette heure soit notée
     */
    public static function prendreUnePlace(ScrapingCampaign $campaign, int $dejaLancees): Carbon
    {
        $verrouillee = ScrapingCampaign::query()->lockForUpdate()->findOrFail($campaign->id);
        $ecart = (int) ceil(60 / max(1, $verrouillee->max_requests_per_minute));
        // Départ lu dans le futur (fuseau de la base mal réglé) : ramené à maintenant, sinon toutes les zones attendraient une ou deux heures.
        $depart = min((int) $verrouillee->started_at?->getTimestamp(), now()->getTimestamp());
        $libre = $verrouillee->donneeDeSuivi('prochain_depart') ?? $depart + $dejaLancees * $ecart;
        // À la seconde supérieure : la file ne connaît que des secondes entières.
        $place = max((int) ceil((float) now()->format('U.u')), (int) $libre);
        ScrapingCampaign::noterSuivi($campaign->id, ['prochain_depart' => $place + $ecart]);

        return now()->setTimestamp($place);
    }

    /** Remet en file une zone reportée. Faux si une autre tâche l'a prise, ou si la collecte n'est plus en cours sur ce départ. */
    public static function reprendre(ScrapingCampaign $campaign, ScraperRun $releve): bool
    {
        return DB::transaction(static function () use ($campaign, $releve): bool {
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
                ->delay(self::prendreUnePlace($campaign, $campaign->runs_total));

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
                       " . self::zoneSql('scraper_runs') . ' AS zone
                  FROM scraper_runs WHERE campaign_id = ?
             ) releves ORDER BY source, zone, id DESC',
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

    /** Zone d'un relevé, quelle que soit la tâche qui l'a écrit. */
    private static function zoneSql(string $table): string
    {
        return "COALESCE({$table}.request_payload->>'department', {$table}.request_payload->'zone'->>'code')";
    }

    private static function cle(string $source, string $zone): string
    {
        return $source . '|' . $zone;
    }
}
