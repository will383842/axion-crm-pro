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

    public const REFUS_VILLE = 'Une ville ne se collecte pas seule : choisissez son département.';

    public const REFUS_REGION = 'Région inconnue : choisissez-la dans la liste, ou choisissez ses départements.';

    public const REFUS_ZONES = 'Aucune zone à collecter : choisissez au moins un département ou une région.';

    public const REFUS_SOURCES = 'Aucune source ne trouve d’entreprises : choisissez INSEE ou France Travail.';

    private const STATUTS_FINIS = ['success', 'completed', 'partial', 'failed', 'cancelled'];

    /**
     * Dans un ordre stable (le curseur `runs_total` en dépend), sans doublon. Le moteur ne collecte que des départements : une
     * région est remplacée par les siens ; une ville n'est pas prise en charge. Les sources d'enrichissement passent par le
     * WaterfallOrchestrator, jamais ici.
     *
     * @return list<array{zone: array<string, mixed>, source: string}>
     */
    public static function prevues(ScrapingCampaign $campaign): array
    {
        return self::pour($campaign->sources ?? [], $campaign->zones ?? []);
    }

    /** Pourquoi une collecte DÉJÀ enregistrée ne peut pas partir : aucune étape. `null` : elle en a, même si une de ses zones est laissée de côté. */
    public static function sansEtape(ScrapingCampaign $campaign): ?string
    {
        return self::prevues($campaign) !== [] ? null
            : (self::refus($campaign->sources ?? [], $campaign->zones ?? [])['message'] ?? self::REFUS_ZONES);
    }

    /**
     * À la création et à la modification. Pourquoi ces choix ne donneraient aucune collecte (ou en laisseraient une partie de côté sans le dire) : le champ en cause et
     * la phrase à montrer. `null` : rien à redire.
     *
     * @param  array<array-key, mixed>  $sources
     * @param  array<array-key, mixed>  $zones
     * @return array{champ: 'sources'|'zones', message: string}|null
     */
    public static function refus(array $sources, array $zones): ?array
    {
        $regions = self::codes($zones, 'region');
        $message = match (true) {
            self::codes($zones, 'city') !== [] => self::REFUS_VILLE,
            array_diff($regions, array_keys(self::departementsDesRegions($regions))) !== [] => self::REFUS_REGION,
            $regions === [] && self::codes($zones, 'department') === [] => self::REFUS_ZONES,
            default => null,
        };
        if ($message !== null) {
            return ['champ' => 'zones', 'message' => $message];
        }

        return self::pour($sources, $zones) === [] ? ['champ' => 'sources', 'message' => self::REFUS_SOURCES] : null;
    }

    /**
     * Les zones avec leur nom, lu dans les tables de référence, et les départements de chaque région : ce que la fiche montre.
     *
     * @param  array<array-key, mixed>  $zones
     * @return list<mixed>
     */
    public static function zonesNommees(array $zones): array
    {
        $noms = [];
        foreach (['department' => ['departments', 'code'], 'region' => ['regions', 'code'], 'city' => ['cities', 'code_insee']] as $type => [$table, $cle]) {
            $codes = self::codes($zones, $type);
            $noms[$type] = $codes === [] ? [] : DB::table($table)->whereIn($cle, $codes)->pluck('name', $cle)->all();
        }
        $departements = self::departementsDesRegions(self::codes($zones, 'region'));

        return array_map(static function (mixed $zone) use ($noms, $departements): mixed {
            if (! is_array($zone)) {
                return $zone;
            }
            $code = (string) ($zone['code'] ?? '');
            $nom = $noms[$zone['type'] ?? ''][$code] ?? null;

            return $zone + ($nom === null ? [] : ['label' => $nom])
                + (($zone['type'] ?? null) === 'region' ? ['departements' => $departements[$code] ?? []] : []);
        }, array_values($zones));
    }

    /**
     * @param  array<array-key, mixed>  $sources
     * @param  array<array-key, mixed>  $zones
     * @return list<array{zone: array<string, mixed>, source: string}>
     */
    private static function pour(array $sources, array $zones): array
    {
        $departements = self::departementsDesRegions(self::codes($zones, 'region'));
        // Les départements choisis d'abord, ceux des régions ensuite : une collecte partie quand les régions étaient ignorées garde
        // ainsi le même début de plan, et son curseur désigne toujours la même étape.
        $retenues = $desRegions = [];
        foreach ($zones as $zone) {
            if (! is_array($zone) || ! ($zone['code'] ?? null)) {
                continue;
            }
            if (($zone['type'] ?? null) === 'department') {
                $retenues[] = $zone;
            } elseif (($zone['type'] ?? null) === 'region') {
                foreach ($departements[(string) $zone['code']] ?? [] as $code) {
                    $desRegions[] = ['type' => 'department', 'code' => $code];
                }
            }
        }

        $etapes = [];
        foreach ([...$retenues, ...$desRegions] as $zone) {
            foreach (array_intersect($sources, [...self::SOURCES_BACKEND, ...self::SOURCES_NODE]) as $source) {
                $etapes[self::cle((string) $source, (string) $zone['code'])] ??= ['zone' => $zone, 'source' => (string) $source];
            }
        }

        return array_values($etapes);
    }

    /**
     * @param  list<string>  $regions
     * @return array<array-key, list<string>> code de région => codes de ses départements, dans l'ordre
     */
    private static function departementsDesRegions(array $regions): array
    {
        $parRegion = [];
        if ($regions !== []) {
            foreach (DB::table('departments')->whereIn('region_code', $regions)->orderBy('code')->get(['code', 'region_code']) as $d) {
                $parRegion[(string) $d->region_code][] = (string) $d->code;
            }
        }

        return $parRegion;
    }

    /**
     * @param  array<array-key, mixed>  $zones
     * @return list<string>
     */
    private static function codes(array $zones, string $type): array
    {
        $codes = [];
        foreach ($zones as $zone) {
            if (is_array($zone) && ($zone['type'] ?? null) === $type && is_scalar($zone['code'] ?? null)) {
                $codes[] = (string) $zone['code'];
            }
        }

        return $codes;
    }

    /**
     * Pourquoi chaque collecte de la page ne peut pas partir. Seulement avant ou entre deux départs : une collecte en cours ou finie
     * n'attend plus rien. Une petite lecture par collecte qui vise une région, aucune pour les autres.
     */
    public static function raisonAttendue(ScrapingCampaign $campaign): ?string
    {
        return in_array($campaign->status, ['draft', 'scheduled', 'paused', 'failed'], true) ? self::sansEtape($campaign) : null;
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
            $job->relance = (bool) ($demande['relance'] ?? false);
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
