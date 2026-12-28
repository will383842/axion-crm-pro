<?php

namespace App\Console\Commands;

use App\Console\Concerns\ParcourtLesEspaces;
use App\Crm\Scraping\EtapesCollecte;
use App\Jobs\LaunchCampaignJob;
use App\Models\ScrapingCampaign;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

class StartScheduledCampaignsCommand extends Command
{
    use ParcourtLesEspaces;

    /** Au-delà, une collecte programmée n'est plus démarrée d'elle-même. */
    private const RETARD_MAX_HEURES = 24;

    protected $signature = 'campaigns:start-scheduled';

    protected $description = 'Démarre les campagnes scheduled dont scheduled_at <= now() (cron * * * * *)';

    public function handle(): int
    {
        if (! Schema::hasTable('scraping_campaigns')) {
            $this->warn('Table scraping_campaigns absente, skip.');

            return self::SUCCESS;
        }

        return $this->dansChaqueEspaceActif(fn (string $espace): int => $this->demarrer($espace));
    }

    private function demarrer(string $espace): int
    {
        // Une date dépassée depuis trop longtemps (planificateur arrêté, tâche restée aveugle) ne part jamais seule :
        // la collecte se met en pause, avec son motif à l'écran. « Reprendre » la lance, « Annuler » la clôt.
        $limite = now()->subHours(self::RETARD_MAX_HEURES);
        $depassees = ScrapingCampaign::query()
            ->where('workspace_id', $espace)
            ->where('status', 'scheduled')
            ->where('scheduled_at', '<', $limite)
            ->update(['status' => 'paused', 'paused_at' => now(), 'paused_reason' => ScrapingCampaign::PAUSE_DEPART_DEPASSE]);

        $count = $echecs = 0;
        ScrapingCampaign::query()
            ->where('workspace_id', $espace)
            ->where('status', 'scheduled')
            ->whereBetween('scheduled_at', [$limite, now()])
            ->where(static fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->chunkById(50, function ($campaigns) use (&$count, &$echecs) {
                foreach ($campaigns as $campaign) {
                    // Enregistrée avant que le serveur ne refuse ces choix : elle partirait « en cours » sans jamais rien collecter.
                    $refus = EtapesCollecte::refus($campaign->sources ?? [], $campaign->zones ?? []);
                    if ($refus !== null) {
                        ScrapingCampaign::query()->whereKey($campaign->id)->where('status', 'scheduled')
                            ->update(['status' => 'failed', 'finished_at' => now()]);
                        Log::warning('campaigns:start-scheduled : collecte sans étape, non démarrée.', ['workspace_id' => (string) $campaign->workspace_id,
                            'campaign_id' => $campaign->id, 'motif' => $refus['message']]);

                        continue;
                    }
                    // Statut revérifié par l'écriture : annulée ou démarrée à la main entre-temps, elle ne part pas ici.
                    $depart = now();
                    [$prise, $jeton] = DB::transaction(static fn (): array => [
                        ScrapingCampaign::query()->whereKey($campaign->id)->where('status', 'scheduled')
                            ->update(['status' => 'running', 'started_at' => $depart, 'runs_total' => 0]),
                        ScrapingCampaign::jetonEnBase($campaign->id),
                    ]);
                    if ($prise === 0) {
                        continue;
                    }
                    try {
                        dispatch((new LaunchCampaignJob($campaign->id))
                            ->pourEspace((string) $campaign->workspace_id)->auDepart($jeton));
                        $count++;
                    } catch (Throwable $e) {
                        // Pas en file : « en cours » serait faux. Rendue telle qu'elle était, sauf si quelqu'un l'a changée
                        // depuis ou si la tâche a déjà commencé (`runs_total`) : la file l'avait reçue malgré l'erreur.
                        $rendue = ScrapingCampaign::query()->whereKey($campaign->id)->where('status', 'running')->where('started_at', $depart)->where('runs_total', 0)
                            ->update(['status' => 'scheduled', 'started_at' => $campaign->started_at]);
                        $echecs++;
                        Log::error('campaigns:start-scheduled : mise en file impossible.', ['workspace_id' => (string) $campaign->workspace_id,
                            'campaign_id' => $campaign->id, 'exception' => $e::class, 'rendue' => $rendue === 1]);
                    }
                }
            });

        $this->info("Démarré {$count} campagne(s) scheduled ; {$depassees} en pause (date de départ dépassée) ; {$echecs} mise(s) en file en échec.");

        return $echecs === 0 ? self::SUCCESS : self::FAILURE;
    }
}
