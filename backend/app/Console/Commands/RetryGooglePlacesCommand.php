<?php

namespace App\Console\Commands;

use App\Console\Concerns\ParcourtLesEspaces;
use App\Jobs\EnrichCompanyJob;
use App\Models\Company;
use App\Services\Scraping\GooglePlacesClient;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

/**
 * Sprint H12 (2026-05-18) — Re-dispatch EnrichCompanyJob pour les companies
 * qui n'ont pas été enrichies par Google Places à cause du quota mensuel.
 *
 * Workflow :
 *  1. Au cours du mois, GooglePlacesClient marque signals.google_places_pending=true
 *     dès que le quota mensuel free ($200 crédit ≈ 11500 calls) est atteint.
 *  2. Le 1er de chaque mois suivant, cette commande compte les pending ; elle ne les retraite qu'avec `--appliquer`, que le
 *     planificateur ne pose pas : le relancer pour de bon est une décision.
 *
 * Réellement planifiée (routes/console.php) : `--limit=500`, `monthlyOn(1, '03:00')`,
 * `withoutOverlapping(120)`, `onOneServer()`. Le `skip()` d'existence qui l'y
 * accompagnait a été retiré le 2026-08-22 (constat A09-012 / B17-007) : il rendait
 * toujours false, cette commande étant déclarée juste en dessous.
 */
class RetryGooglePlacesCommand extends Command
{
    use ParcourtLesEspaces;

    /** @var string */
    protected $signature = 'companies:retry-google-places
        {--limit=500 : Nombre max de companies à retraiter en un run}
        {--workspace= : Workspace UUID cible (default: tous)}
        {--appliquer : Relance réellement (sans cette option : à blanc, rien n\'est mis en file)}
        {--dry-run : À blanc, même avec --appliquer}';

    /** @var string */
    protected $description = 'Re-dispatch EnrichCompanyJob pour companies google_places_pending (quota mensuel)';

    public function handle(GooglePlacesClient $places): int
    {
        $limit = (int) $this->option('limit');
        $workspace = $this->option('workspace');
        $dryRun = (bool) $this->option('dry-run') || ! $this->option('appliquer');

        if ($limit <= 0 || $limit > 5000) {
            $this->error('limit doit être entre 1 et 5000');

            return self::INVALID;
        }

        // Avant de relancer, on vérifie qu'il reste du quota — sinon ça sert à rien
        $used = $places->currentMonthUsage();
        $total = $places->monthlyQuotaLimit();
        $remaining = max(0, $total - $used);
        $this->info("Google Places quota ce mois : {$used} / {$total} utilisé ({$remaining} restant)");

        if ($remaining <= 0) {
            $this->warn('Aucun quota restant ce mois-ci. Re-lance la commande après le 1er du mois prochain.');

            return self::SUCCESS;
        }

        // Limite effective = min(limit demandé, quota restant)
        $effectiveLimit = min($limit, $remaining);
        if ($effectiveLimit < $limit) {
            $this->info("Limite ajustée à {$effectiveLimit} pour ne pas dépasser le quota restant.");
        }

        // Fiches en attente, espace par espace, contexte posé : sans lui, la RLS les cache toutes.
        $companies = new Collection;
        $code = $this->dansChaqueEspaceActif(function (string $espace) use (&$companies, $workspace, $effectiveLimit): int {
            if (! $workspace || $espace === strtolower((string) $workspace)) {
                $companies = $companies->concat(Company::query()->where('workspace_id', $espace)
                    ->whereRaw("(signals->'google_places_pending') IS NOT NULL")
                    ->whereRaw("(signals->'google_places'->>'enriched_at') IS NULL")
                    ->orderBy('updated_at', 'asc')
                    ->orderBy('id')
                    ->limit($effectiveLimit)
                    ->get(['id', 'workspace_id', 'siren', 'denomination', 'updated_at']));
            }

            return self::SUCCESS;
        });
        $companies = $companies->sortBy([['updated_at', 'asc'], ['id', 'asc']])->take($effectiveLimit)->values(); // les plus anciennes, tous espaces confondus
        $count = $companies->count();

        $this->info("Found {$count} companies pending Google Places enrichment"
            . ($workspace ? " in workspace {$workspace}" : ' across all workspaces'));

        if ($dryRun) {
            $this->warn('À blanc : aucun job dispatched. Pour relancer réellement : --appliquer.');
            foreach ($companies as $c) {
                $this->line(sprintf('  - #%d siren=%s %s', $c->id, $c->siren, $c->denomination));
            }

            return $code;
        }

        if ($count === 0) {
            $this->info('Aucune company en attente. Bye.');

            return $code;
        }

        // Throttle 2s entre dispatches pour étaler la charge Google Places
        $offsetSeconds = 0;
        foreach ($companies as $company) {
            dispatch((new EnrichCompanyJob($company->id))->pourEspace((string) $company->workspace_id))
                ->delay(now()->addSeconds($offsetSeconds))
                ->onQueue('default');
            $offsetSeconds += 2;
        }

        $this->info(sprintf(
            'Dispatched %d EnrichCompanyJob avec 2s spacing (dernier delay ~%ds)',
            $count,
            $offsetSeconds,
        ));

        return $code;
    }
}
