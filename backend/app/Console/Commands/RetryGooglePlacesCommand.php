<?php

namespace App\Console\Commands;

use App\Console\Concerns\ParcourtLesEspaces;
use App\Console\Concerns\ViseUnEspace;
use App\Crm\Opposition\GardeCoordonnees;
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
    use ViseUnEspace;

    /** Fiches LUES à la fois, au moins : un petit quota restant ne fait pas lire les fiches opposées une par une. N'augmente jamais les relances. */
    private const LOT_MIN = 200;

    /** @var string */
    protected $signature = 'companies:retry-google-places
        {--limit=500 : Nombre max de companies à retraiter en un run}
        {--workspace= : Identifiant ou slug de l\'espace cible (défaut : tous)}
        {--appliquer : Relance réellement (sans cette option : à blanc, rien n\'est mis en file)}
        {--dry-run : À blanc, même avec --appliquer}';

    /** @var string */
    protected $description = 'Re-dispatch EnrichCompanyJob pour companies google_places_pending (quota mensuel)';

    public function handle(GooglePlacesClient $places): int
    {
        $limit = (int) $this->option('limit');
        $dryRun = (bool) $this->option('dry-run') || ! $this->option('appliquer');

        if ($limit <= 0 || $limit > 5000) {
            $this->error('limit doit être entre 1 et 5000');

            return self::INVALID;
        }

        if (($workspace = $this->espaceDemande()) === false) {
            return self::FAILURE;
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

        // Fiches en attente, espace par espace, contexte posé : sans lui, la RLS les cache toutes. Une fiche opposée (SIREN ou adresse connue)
        // ne sera jamais complétée et garde sa marque : on lit par lots jusqu'à avoir assez de fiches libres, sinon elle prendrait une place à
        // chaque passage. Oppositions illisibles : l'espace est en erreur, rien n'en part.
        $companies = new Collection;
        $code = $this->dansChaqueEspaceActif(function (string $espace) use (&$companies, $workspace, $effectiveLimit): int {
            if ($workspace !== null && $espace !== $workspace) {
                return self::SUCCESS;
            }
            $libres = new Collection;
            $fiches = Company::query()->where('workspace_id', $espace)
                ->whereRaw("(signals->'google_places_pending') IS NOT NULL")
                ->whereRaw("(signals->'google_places'->>'enriched_at') IS NULL")
                ->orderBy('updated_at', 'asc')
                ->orderBy('id')
                ->select(['id', 'workspace_id', 'siren', 'denomination', 'email_generic', 'updated_at']);
            $taille = max(self::LOT_MIN, $effectiveLimit);
            foreach ($fiches->lazy($taille)->chunk($taille) as $lot) {
                $opposees = GardeCoordonnees::fichesOpposees($espace, $lot->mapWithKeys(static fn (Company $c): array => [(int) $c->id => ['email' => $c->email_generic, 'siren' => $c->siren]])->all());
                $libres = $libres->concat($lot->reject(static fn (Company $c): bool => isset($opposees[(int) $c->id])))->take($effectiveLimit);
                if ($libres->count() >= $effectiveLimit) {
                    break;
                }
            }
            $companies = $companies->concat($libres);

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
