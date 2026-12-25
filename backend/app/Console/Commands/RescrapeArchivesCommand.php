<?php

namespace App\Console\Commands;

use App\Console\Concerns\ParcourtLesEspaces;
use App\Console\Concerns\ViseUnEspace;
use App\Crm\Opposition\GardeCoordonnees;
use App\Jobs\EnrichCompanyJob;
use App\Models\Company;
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
 * À BLANC sans `--appliquer` : le planificateur ne le pose pas, il ne fait donc que compter. Le relancer pour de bon est une décision.
 *
 * Throttle interne : 2 secondes de delay entre chaque dispatch (évite de
 * marteler INSEE / Brave en re-traitement mass).
 */
class RescrapeArchivesCommand extends Command
{
    use ParcourtLesEspaces;
    use ViseUnEspace;

    /** Fiches LUES à la fois, au moins : une petite limite ne fait pas lire les fiches opposées une par une. N'augmente jamais les relances. */
    private const LOT_MIN = 200;

    /** @var string */
    protected $signature = 'companies:rescrape-archives
        {--limit=200 : Nombre max de companies à re-scraper en un run}
        {--workspace= : Identifiant ou slug de l\'espace cible (défaut : tous)}
        {--reason=no_email : archive_reason à cibler (no_email|low_quality_score|entreprise_radiee|duplicate|manual)}
        {--age-days=30 : Âge minimum depuis dernier updated_at}
        {--appliquer : Relance réellement (sans cette option : à blanc, rien n\'est mis en file)}
        {--dry-run : À blanc, même avec --appliquer}';

    /** @var string */
    protected $description = 'Re-dispatch EnrichCompanyJob pour companies archivées dépassant un certain âge';

    public function handle(): int
    {
        $limit = (int) $this->option('limit');
        $reason = (string) $this->option('reason');
        $ageDays = (int) $this->option('age-days');
        $dryRun = (bool) $this->option('dry-run') || ! $this->option('appliquer');

        if ($limit <= 0 || $limit > 5000) {
            $this->error('limit doit être entre 1 et 5000');

            return self::INVALID;
        }

        $allowedReasons = ['no_email', 'low_quality_score', 'entreprise_radiee', 'duplicate', 'manual'];
        if (! in_array($reason, $allowedReasons, true)) {
            $this->error('reason doit être l\'un de : ' . implode(', ', $allowedReasons));

            return self::INVALID;
        }

        if (($workspace = $this->espaceDemande()) === false) {
            return self::FAILURE;
        }

        // Espace par espace, contexte posé : sans lui, la RLS cache toutes les fiches. Une fiche opposée (SIREN ou adresse connue) ne serait jamais complétée :
        // laissée dans la sélection, elle y prendrait une place chaque mois. On lit donc par lots jusqu'à avoir assez de fiches libres.
        $companies = new Collection;
        $code = $this->dansChaqueEspaceActif(function (string $espace) use (&$companies, $workspace, $limit, $reason, $ageDays): int {
            if ($workspace !== null && $espace !== $workspace) {
                return self::SUCCESS;
            }
            $libres = new Collection;
            $fiches = Company::query()->where('workspace_id', $espace)
                ->where('prospection_status', 'archived_no_email')
                ->where('archive_reason', $reason)
                ->where('updated_at', '<', now()->subDays($ageDays))
                ->orderBy('updated_at', 'asc')
                ->orderBy('id')
                ->select(['id', 'workspace_id', 'siren', 'denomination', 'email_generic', 'updated_at']);
            $taille = max(self::LOT_MIN, $limit);
            foreach ($fiches->lazy($taille)->chunk($taille) as $lot) {
                $opposees = GardeCoordonnees::fichesOpposees($espace, $lot->mapWithKeys(static fn (Company $c): array => [(int) $c->id => ['email' => $c->email_generic, 'siren' => $c->siren]])->all());
                $libres = $libres->concat($lot->reject(static fn (Company $c): bool => isset($opposees[(int) $c->id])))->take($limit);
                if ($libres->count() >= $limit) {
                    break;
                }
            }
            $companies = $companies->concat($libres);

            return self::SUCCESS;
        });
        $companies = $companies->sortBy([['updated_at', 'asc'], ['id', 'asc']])->take($limit)->values(); // les plus anciennes, tous espaces confondus
        $count = $companies->count();

        $this->info("Found {$count} companies (reason={$reason}, age>={$ageDays}d, limit={$limit})"
            . ($workspace ? " in workspace {$workspace}" : ' across all workspaces'));

        if ($dryRun) {
            $this->warn('À blanc : aucun job dispatched. Pour relancer réellement : --appliquer.');
            foreach ($companies as $c) {
                $this->line(sprintf('  - #%d siren=%s %s', $c->id, $c->siren, $c->denomination));
            }

            return $code;
        }

        if ($count === 0) {
            $this->info('Rien à re-scraper. Bye.');

            return $code;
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

        return $code;
    }
}
