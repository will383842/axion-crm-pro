<?php

namespace App\Jobs;

use App\Crm\Scraping\EtapesCollecte;
use App\Jobs\Concerns\PorteLeDepart;
use App\Jobs\Concerns\RunsInWorkspace;
use App\Models\ScraperRun;
use App\Models\ScrapingCampaign;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Orchestre la création de N scraper_runs pour une campagne :
 *  - 1 run par (zone × source DE DÉCOUVERTE) lié au campaign_id
 *  - délai entre dispatch selon max_requests_per_minute (anti-blacklist)
 *  - met à jour runs_total + dispatch MonitorCampaignProgressJob
 *
 * Sprint Pipeline 360° :
 * - Sources DE DÉCOUVERTE (créent des companies) :
 *     insee, france_travail, google_maps, pages_jaunes
 * - Sources D'ENRICHISSEMENT (s'appliquent automatiquement à chaque company
 *   via le WaterfallOrchestrator, jamais dispatchées ici) :
 *     annuaire-entreprises, bodacc, ban
 *   → si elles apparaissent dans campaign->sources (legacy), elles sont skip + log.
 *
 * Best-effort : si une zone est invalide ou une source inconnue, on log et on continue,
 * la campagne s'auto-pause si quota duration atteint.
 *
 * Jamais deux lancements pour un même départ : la tâche porte le jeton de son départ, et `runs_total` sert de curseur. Chaque
 * mise en file est prise par un UPDATE conditionné (toujours en cours, même départ, curseur inchangé), dans la même
 * transaction que l'envoi en file. Tâche en double : elle ne trouve rien à prendre. Erreur ou arrêt brutal : la zone est rendue
 * et une nouvelle tentative reprend à celle-ci, sans rejouer les précédentes.
 *
 * « Reprendre » remet cette tâche en file, avec le même jeton : elle fait d'abord repartir les zones reportées par la pause
 * (`EtapesCollecte`), puis continue au curseur. Morte en route, elle met la collecte en pause (`failed()`), donc reprenable.
 */
class LaunchCampaignJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, PorteLeDepart, Queueable, RunsInWorkspace, SerializesModels;

    public int $tries = 1;

    public int $timeout = 600;

    /**
     * Posé par « Reprendre » quand toutes les zones étaient parties : le suivi s'est arrêté avec la pause, cette tâche le relance.
     * Propriété DÉCLARÉE, comme `$depart` (tâches déjà en file).
     */
    public bool $relanceLeSuivi = false;

    public function __construct(public readonly int $campaignId) {}

    /**
     * 🔴 CONSTAT B11-002 / B17-010. `Queue::looping` efface le contexte entre
     * deux jobs ; celui-ci ne le reposait pas. Il crée pourtant des
     * `scraper_runs` porteurs d'un `workspace_id` et met à jour
     * `scraping_campaigns` — deux tables sous policy STRICTE. Le corps du job
     * s'exécute désormais sous l'espace de sa campagne.
     */
    public function handle(): void
    {
        $espace = $this->espaceDuJob() ?? $this->espaceDepuisLaLigne('scraping_campaigns', $this->campaignId);

        if ($espace === null) {
            Log::warning('LaunchCampaignJob: aucun espace de travail — campagne non lancee (constat B11-002)', [
                'campaign_id' => $this->campaignId,
            ]);

            return;
        }

        $this->inWorkspace($espace, fn () => $this->lancer());
    }

    /**
     * Tâche morte (erreur, délai dépassé, processus tué) : sans ceci, la collecte restait « en cours » sans que rien n'avance.
     * Arrêtée ou relancée entre-temps, ou lancement en réalité complet : on n'y touche pas. Journal sans le message de l'erreur.
     */
    public function failed(\Throwable $e): void
    {
        $contexte = ['campaign_id' => $this->campaignId, 'exception' => $e::class];
        try {
            $espace = $this->espaceDuJob() ?? $this->espaceDepuisLaLigne('scraping_campaigns', $this->campaignId);
            $enPause = $this->inWorkspace($espace, function (): bool {
                $campaign = ScrapingCampaign::find($this->campaignId);
                if (! $campaign || ! $campaign->estDuDepart($this->depart)) {
                    return false;
                }
                $total = count(EtapesCollecte::prevues($campaign));
                if (! $this->relanceLeSuivi && $total > 0 && $campaign->runs_total >= $total && ! EtapesCollecte::reportees($campaign->id)->exists()) {
                    return false;
                }

                return $campaign->departEnCours()->update([
                    'status' => 'paused', 'paused_at' => now(), 'paused_reason' => ScrapingCampaign::PAUSE_LANCEMENT_INTERROMPU,
                ]) === 1;
            });
            Log::error('LaunchCampaignJob : lancement interrompu.', $contexte + ['en_pause' => $enPause]);
        } catch (\Throwable $autre) {
            Log::critical(
                'LaunchCampaignJob : lancement interrompu, et mise en pause impossible. La collecte peut rester « en cours » : la mettre en pause, puis « Reprendre ».',
                $contexte + ['cause' => $autre::class],
            );
        }
    }

    private function lancer(): void
    {
        /** @var ScrapingCampaign|null $campaign */
        $campaign = ScrapingCampaign::find($this->campaignId);
        if (! $campaign) {
            Log::warning('LaunchCampaignJob: campaign not found', ['campaign_id' => $this->campaignId]);

            return;
        }
        if ($campaign->status !== 'running') {
            Log::info('LaunchCampaignJob: campaign no longer running, skip', [
                'campaign_id' => $campaign->id,
                'status' => $campaign->status,
            ]);

            return;
        }

        // Tâche mise en file avant les jetons : elle suit le départ en cours.
        if (! $campaign->estDuDepart($this->depart)) {
            Log::info('LaunchCampaignJob: departure superseded, skip', ['campaign_id' => $campaign->id]);

            return;
        }

        $rpm = max(1, (int) $campaign->max_requests_per_minute);
        $delayPerRequestSec = (int) ceil(60.0 / $rpm);

        $discoverySources = array_filter(
            $campaign->sources ?? [],
            fn ($s) => in_array($s, [...EtapesCollecte::SOURCES_BACKEND, ...EtapesCollecte::SOURCES_NODE], true),
        );
        $denominator = max(1, count($campaign->zones ?? []) * max(1, count($discoverySources)));
        $limite = max(10, min(1000, (int) ceil($campaign->max_companies / $denominator)));

        $etapes = EtapesCollecte::prevues($campaign);
        $total = count($etapes);
        Log::info('LaunchCampaignJob: plan', [
            'campaign_id' => $campaign->id, 'etapes' => $total,
            'sources_ignorees' => array_values(array_diff($campaign->sources ?? [], $discoverySources)),
        ]);
        if ($total === 0) {
            $this->suivre($campaign);

            return;
        }

        $rang = 0;
        foreach (EtapesCollecte::reportees($campaign->id)->orderBy('id')->get() as $releve) {
            $rang += (int) EtapesCollecte::reprendre($campaign, $releve, $rang * $delayPerRequestSec);
        }
        if ($this->relanceLeSuivi) {
            $this->suivre($campaign);

            return;
        }

        // Un `runs_total` au-delà du plan n'est pas un curseur de ce lancement : on repart du début.
        $attendu = $campaign->runs_total;
        for ($i = $attendu > $total ? 0 : $attendu; $i < $total; $attendu = ++$i, $rang++) {
            $prise = DB::transaction(function () use ($campaign, $attendu, $etapes, $i, $total, $limite, $rang, $delayPerRequestSec): bool {
                $prise = $campaign->departEnCours()->where('runs_total', $attendu)
                    ->update(['runs_total' => $i + 1]);
                if ($prise === 0) {
                    return false;
                }
                // Le suivi part avec la dernière zone, et avant elle : en double après une erreur, il est sans effet ; une zone, non.
                if ($i === $total - 1) {
                    $this->suivre($campaign);
                }
                $this->envoyer($campaign, $etapes[$i], $limite, $rang * $delayPerRequestSec);

                return true;
            });
            if (! $prise) {
                Log::info('LaunchCampaignJob: stopped, or already handled by another job, skip', ['campaign_id' => $campaign->id, 'etape' => $i]);

                return;
            }
        }
    }

    /** @param  array{zone: array<string, mixed>, source: string}  $etape */
    private function envoyer(ScrapingCampaign $campaign, array $etape, int $limite, int $delai): void
    {
        ['zone' => $zone, 'source' => $source] = $etape;

        // Sources Phase B (Node BullMQ) en mode mock : un run annulé, pour la traçabilité à l'écran.
        if (in_array($source, EtapesCollecte::SOURCES_NODE, true) && (bool) env('MOCK_SCRAPERS', true)) {
            ScraperRun::create([
                'workspace_id' => $campaign->workspace_id,
                'campaign_id' => $campaign->id,
                'source' => $source,
                'status' => 'cancelled',
                'started_at' => now(),
                'finished_at' => now(),
                'error' => 'MOCK_SCRAPERS=true: Phase B Webshare non activée',
                'request_payload' => [
                    'type' => 'campaign',
                    'campaign_id' => $campaign->id,
                    'zone' => $zone,
                    'limit' => $limite,
                ],
            ]);
            // Compte aussi comme run_completed pour ne pas bloquer le monitor
            DB::table('scraping_campaigns')
                ->where('id', $campaign->id)
                ->update([
                    'runs_completed' => DB::raw('runs_completed + 1'),
                    'updated_at' => now(),
                ]);

            return;
        }

        // `beforeCommit` : en file AVANT la validation de la prise, pour qu'un échec de mise en file l'annule.
        dispatch((new LaunchZoneScrapingJob(
            (string) $campaign->workspace_id,
            (string) $zone['code'],
            null,
            null,
            $limite,
            $campaign->id,
            $source,
        ))->pourEspace((string) $campaign->workspace_id)->auDepart($campaign->jetonDepart())->beforeCommit())
            ->delay(now()->addSeconds($delai));
    }

    /** Démarre le moniteur de progression (re-self-dispatch toutes les 60s). */
    private function suivre(ScrapingCampaign $campaign): void
    {
        dispatch((new MonitorCampaignProgressJob($campaign->id))
            ->pourEspace((string) $campaign->workspace_id)->beforeCommit())
            ->delay(now()->addSeconds(30));
    }
}
