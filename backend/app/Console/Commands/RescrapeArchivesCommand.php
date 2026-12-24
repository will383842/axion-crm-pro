<?php

namespace App\Console\Commands;

use App\Crm\Opposition\GardeCoordonnees;
use App\Jobs\EnrichCompanyJob;
use App\Models\Company;
use App\Support\WorkspaceContext;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

/**
 * Sprint H6 (2026-05-17) — Re-dispatch EnrichCompanyJob pour companies archivées
 * sans email depuis 30+ jours.
 *
 * Planifiée `monthlyOn(1, '02:00')` dans routes/console.php. Le `skip()`
 * temporaire qui y accompagnait ce schedule a été retiré le 2026-08-22
 * (constat A09-012 / B17-007) : il testait l'existence de CETTE commande, donc
 * il rendait toujours false depuis ce commit-ci, et il aurait masqué en silence
 * la disparition de la commande au lieu de la signaler.
 *
 * Throttle interne : 2 secondes de delay entre chaque dispatch (évite de
 * marteler INSEE / Brave en re-traitement mass).
 */
class RescrapeArchivesCommand extends Command
{
    /** @var string */
    protected $signature = 'companies:rescrape-archives
        {--limit=200 : Nombre max de companies à re-scraper en un run}
        {--workspace= : Workspace UUID cible (default: tous)}
        {--reason=no_email : archive_reason à cibler (no_email|low_quality_score|entreprise_radiee|duplicate|manual)}
        {--age-days=30 : Âge minimum depuis dernier updated_at}
        {--dry-run : Affiche les companies qui seraient dispatched sans exécuter}';

    /** @var string */
    protected $description = 'Re-dispatch EnrichCompanyJob pour companies archivées dépassant un certain âge';

    public function handle(): int
    {
        $limit = (int) $this->option('limit');
        $workspace = $this->option('workspace');
        $reason = (string) $this->option('reason');
        $ageDays = (int) $this->option('age-days');
        $dryRun = (bool) $this->option('dry-run');

        if ($limit <= 0 || $limit > 5000) {
            $this->error('limit doit être entre 1 et 5000');

            return self::INVALID;
        }

        $allowedReasons = ['no_email', 'low_quality_score', 'entreprise_radiee', 'duplicate', 'manual'];
        if (! in_array($reason, $allowedReasons, true)) {
            $this->error('reason doit être l\'un de : ' . implode(', ', $allowedReasons));

            return self::INVALID;
        }

        $query = Company::query()
            ->where('prospection_status', 'archived_no_email')
            ->where('archive_reason', $reason)
            ->where('updated_at', '<', now()->subDays($ageDays))
            ->orderBy('updated_at', 'asc')
            ->orderBy('id');

        if ($workspace) {
            $query->where('workspace_id', $workspace);
        }

        // Une organisation opposée ne serait jamais complétée : laissée dans la sélection, elle y prendrait une place chaque mois.
        // On lit donc par lots jusqu'à avoir assez de fiches libres.
        $companies = new Collection;
        foreach ($query->select(['id', 'workspace_id', 'siren', 'denomination'])->lazy($limit)->chunk($limit) as $lot) {
            foreach ($lot->groupBy('workspace_id') as $espace => $fiches) {
                $sirens = $fiches->mapWithKeys(static fn (Company $c): array => [(int) $c->id => (string) $c->siren])->all();
                $opposees = WorkspaceContext::run((string) $espace, static fn (): array => GardeCoordonnees::organisationsOpposees((string) $espace, $sirens));
                $lot = $lot->reject(static fn (Company $c): bool => isset($opposees[(int) $c->id]));
            }
            $companies = $companies->concat($lot)->take($limit);
            if ($companies->count() >= $limit) {
                break;
            }
        }
        $count = $companies->count();

        $this->info("Found {$count} companies (reason={$reason}, age>={$ageDays}d, limit={$limit})"
            . ($workspace ? " in workspace {$workspace}" : ' across all workspaces'));

        if ($dryRun) {
            $this->warn('--dry-run actif, aucun job dispatched.');
            foreach ($companies as $c) {
                $this->line(sprintf('  - #%d siren=%s %s', $c->id, $c->siren, $c->denomination));
            }

            return self::SUCCESS;
        }

        if ($count === 0) {
            $this->info('Rien à re-scraper. Bye.');

            return self::SUCCESS;
        }

        // Throttle 2s entre dispatches pour ne pas marteler INSEE / Brave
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

        return self::SUCCESS;
    }
}
