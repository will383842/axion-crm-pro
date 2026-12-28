<?php

namespace App\Console\Commands;

use App\Crm\EspaceProspection;
use App\Crm\FichesProtegees;
use App\Crm\Joignabilite\RecalculCible;
use App\Crm\Opposition\GardeCoordonnees;
use App\Crm\Sites\SiteFiable;
use App\Models\Company;
use App\Services\Domain\DomainFinderService;
use App\Support\WorkspaceContext;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Étape 1 du pipeline d'enrichissement : trouver le SITE WEB de chaque entreprise
 * (uniquement — rien d'autre), par devinette de domaine (DNS + vérification contenu).
 *
 * Marque chaque entreprise : website_status = found | not_found, + website_method + date.
 * REPRENABLE : ne traite que les `pending`, donc on peut interrompre/relancer sans refaire.
 *
 * PASS 2 (`--retry`) : reprend les `not_found` avec des variantes de domaines étendues
 * (TLD alternatifs, acronyme, deux premiers mots…). Ceux toujours introuvables passent
 * à `exhausted` (statut terminal) → la pass 2 est elle aussi reprenable et termine.
 *
 * SHARDING (`--shards=N --shard=k`) : ne traite que les entreprises `id % N == k`.
 * Permet d'exécuter N instances EN PARALLÈLE sur des machines distinctes (runners
 * GitHub) sans chevauchement — chaque instance fait le domain-guessing sur SA machine
 * → débit ≈ ×N. Voir le workflow `prospection-find-websites-distributed.yml`.
 *
 * Fiche OPPOSÉE (`GardeCoordonnees`, avant la recherche puis juste avant l'écriture) :
 * ni cherchée, ni écrite, ni marquée, seulement comptée ; elle n'use pas `--limit`.
 *
 * FILTRE NAF (`--naf=47.73Z`, avec `--workspace=` ; défaut = espace par défaut) :
 * ne traite que les fiches de CE code (ex. pharmacies), ouvertes (ni corbeille, ni
 * fermée à l'INSEE, ni `non_officine`, ni protégée). La requête commence par
 * `workspace_id` + `naf` : elle suit l'index `idx_companies_workspace_naf`, sans
 * parcourir la table. AJOUT SEULEMENT : un site déjà connu n'est jamais remplacé
 * (source `website IS NULL` + garde dans l'UPDATE). `--dry-run` (avec `--naf`)
 * compte les fiches à traiter sans rien écrire ni interroger le réseau. Sans
 * `--naf`, le comportement est inchangé.
 */
class ProspectionFindWebsites extends Command
{
    protected $signature = 'prospection:find-websites {--department=} {--limit=0} {--batch=100} {--retry} {--revalidate} {--shard=} {--shards=} {--naf=} {--workspace=} {--dry-run}';

    protected $description = 'Trouve le site web des entreprises (devinette) + marque le statut. Reprenable. --retry = pass 2 ; --revalidate = pass 3 (re-teste les sites found → dead si morts) ; --shard/--shards = exécution distribuée ; --naf=47.73Z (+ --workspace, --dry-run) = ne traite que ce code NAF, ajout seulement.';

    public function handle(DomainFinderService $finder): int
    {
        $limit = (int) $this->option('limit');
        $batch = max(50, (int) $this->option('batch'));
        $dept = $this->option('department');
        $retry = (bool) $this->option('retry');
        $revalidate = (bool) $this->option('revalidate');

        // Sharding optionnel : id % shards == shard (partition sans chevauchement).
        $shards = $this->option('shards') !== null ? max(1, (int) $this->option('shards')) : null;
        $shard = $this->option('shard') !== null ? (int) $this->option('shard') : null;
        if ($shards !== null && ($shard === null || $shard < 0 || $shard >= $shards)) {
            $this->error("--shard doit être dans [0, {$shards}-1] quand --shards est fourni.");

            return self::FAILURE;
        }

        $naf = $this->option('naf');
        $naf = is_string($naf) && trim($naf) !== '' ? trim($naf) : null;
        $espace = null;
        if ($naf !== null) {
            if ($revalidate) {
                $this->error('--naf ne se combine pas avec --revalidate.');

                return self::FAILURE;
            }
            $espace = EspaceProspection::resoudre(is_string($this->option('workspace')) ? $this->option('workspace') : null);
            if ($espace === null) {
                $this->error('Aucun espace cible (--workspace=UUID ou slug).');

                return self::FAILURE;
            }
        } elseif ($this->option('dry-run')) {
            $this->error('--dry-run n\'est disponible qu\'avec --naf.');

            return self::FAILURE;
        }
        $dryRun = $naf !== null && (bool) $this->option('dry-run');

        // Pass 3 (--revalidate) : re-teste les sites déjà `found`. Prioritaire sur --retry.
        if ($revalidate) {
            return $this->handleRevalidate($finder, $dept, $limit, $batch, $shards, $shard);
        }

        // Avec --naf, `Company` exige un contexte d'espace (comme `prospection:enrich`).
        if ($espace !== null) {
            return (int) WorkspaceContext::run($espace, fn (): int => $this->handleSource($finder, $naf, $espace, $dept, $limit, $batch, $retry, $shards, $shard, $dryRun));
        }

        return $this->handleSource($finder, $naf, $espace, $dept, $limit, $batch, $retry, $shards, $shard, $dryRun);
    }

    /** Sites écrits sans demander le recalcul, faute de file (`QUEUE_CONNECTION=sync`). */
    private int $sitesSansRecalcul = 0;

    /**
     * Passes 1 et 2 (hors revalidation).
     */
    private function handleSource(
        DomainFinderService $finder,
        ?string $naf,
        ?string $espace,
        mixed $dept,
        int $limit,
        int $batch,
        bool $retry,
        ?int $shards,
        ?int $shard,
        bool $dryRun,
    ): int {
        // Pass 1 = pending → found/not_found. Pass 2 (--retry) = not_found → found/exhausted.
        $sourceStatus = $retry ? 'not_found' : 'pending';
        $missStatus = $retry ? 'exhausted' : 'not_found';
        $missMethod = $retry ? 'guess2' : 'guess';

        $processed = 0;
        $found = 0;
        $opposees = 0;
        $dernier = 0;
        $start = microtime(true);

        if ($dryRun && $naf !== null && $espace !== null) {
            $total = $this->requeteSource($sourceStatus, $naf, $espace, $dept, $shards, $shard)->count();
            $this->info("✅ Essai à blanc (NAF {$naf}) : {$total} fiches à traiter, rien écrit.");

            return self::SUCCESS;
        }

        while (true) {
            $q = $this->requeteSource($sourceStatus, $naf, $espace, $dept, $shards, $shard);
            // Avec --naf, --limit borne réellement le lot (sinon un lot entier de $batch
            // fiches est traité avant le contrôle). Sans --naf : comportement inchangé.
            $taille = $naf !== null && $limit > 0 ? max(1, min($batch, $limit - $processed)) : $batch;
            // Curseur : une fiche opposée garde son statut, elle reviendrait sinon à chaque tour.
            // Avec --naf, « + 0 » interdit de suivre la clé primaire : elle relirait toute la table pour quelques fiches de ce code.
            $lues = $q->where('companies.id', '>', $dernier)->orderByRaw($naf !== null ? 'companies.id + 0' : 'companies.id')->limit($taille)->get();
            if ($lues->isEmpty()) {
                break;
            }
            $dernier = (int) $lues->last()->id;
            $companies = $this->sansOpposees($lues);
            // Devinette CONCURRENTE (Http::pool) : tout le lot testé en parallèle.
            // En pass 2, on active les candidats étendus.
            $urls = $companies->isEmpty() ? [] : $finder->guessDomainsBatch($companies, extended: $retry);
            // Une opposition a pu arriver pendant la recherche.
            $companies = $this->sansOpposees($companies);
            $opposees += $lues->count() - $companies->count();

            [$batchProcessed, $batchFound] = $this->flushBatch($companies, $urls, $missStatus, $missMethod);
            $processed += $batchProcessed;
            $found += $batchFound;

            $elapsed = max(1, (int) round(microtime(true) - $start));
            $this->info("  … {$processed} traités · {$found} sites · " . round($processed / $elapsed, 1) . '/s');
            if ($limit > 0 && $processed >= $limit) {
                break;
            }
        }

        $pct = $processed > 0 ? round($found / $processed * 100, 1) : 0;
        $pass = $retry ? 'pass 2' : 'pass 1';
        $scope = $shards !== null ? "shard {$shard}/{$shards}" : 'dépt ' . ($dept ?: 'tous');
        $this->info("✅ Terminé ({$pass}, {$scope}) : {$processed} traités · {$found} sites trouvés ({$pct}%) · {$opposees} opposées, ni cherchées ni écrites.");
        if ($this->sitesSansRecalcul > 0) {
            $this->warn("Joignabilité non recalculée pour {$this->sitesSansRecalcul} fiches (aucune file ici) : lancer `crm:joignabilite:calculer` sur le serveur.");
        }

        return self::SUCCESS;
    }

    /**
     * @param  Collection<int, Company>  $companies
     * @return Collection<int, Company>
     */
    private function sansOpposees(Collection $companies): Collection
    {
        $opposees = [];
        foreach ($companies->groupBy('workspace_id') as $espace => $lot) {
            $opposees += GardeCoordonnees::fichesOpposees((string) $espace, $lot->mapWithKeys(
                static fn (Company $c): array => [(int) $c->id => ['email' => $c->email_generic, 'siren' => $c->siren]],
            )->all());
        }

        return $companies->reject(static fn (Company $c): bool => isset($opposees[(int) $c->id]))->values();
    }

    /**
     * Source des passes 1 et 2 : fiches sans site au statut voulu, hors fiches protégées.
     * Avec `$naf`, filtre par espace + NAF (index `idx_companies_workspace_naf`) et ne
     * garde que les fiches ouvertes (ni corbeille — `SoftDeletes` —, ni fermée à l'INSEE,
     * ni `non_officine`). Les variantes de NAF `47.73Z` / `4773Z` sont toutes deux admises.
     *
     * @return Builder<Company>
     */
    private function requeteSource(string $sourceStatus, ?string $naf, ?string $espace, mixed $dept, ?int $shards, ?int $shard): Builder
    {
        $q = Company::query();
        if ($naf !== null && $espace !== null) {
            $q->where('companies.workspace_id', $espace)
                ->whereIn('companies.naf', array_values(array_unique([$naf, str_replace('.', '', $naf)])))
                ->whereNull('companies.insee_ferme_le')
                ->whereRaw("COALESCE(companies.metadata->>'type_etablissement', '') <> 'non_officine'");
        }
        $q->where('website_status', $sourceStatus)
            ->whereNull('website')
            // Site deviné puis vidé : sa marque tient les personnes de l'ancien site en quarantaine, on n'y touche pas.
            ->whereRaw("COALESCE(companies.website_method, '') NOT LIKE ?", [SiteFiable::PREFIXE_DEVINE . '%'])
            ->whereNotNull('denomination');
        // `pending` est la valeur par défaut de la colonne : sans cette
        // exclusion, toute fiche protégée serait ramassée.
        FichesProtegees::exclure($q);
        if ($dept) {
            $q->where('department_code', $dept);
        }
        if ($shards !== null) {
            $q->whereRaw('id % ? = ?', [$shards, $shard]);
        }

        return $q;
    }

    /**
     * PASSE 3 — RE-VALIDATION des sites déjà trouvés (`website_status = 'found'`).
     *
     * Re-teste chaque URL existante : VIVANT (n'importe quelle réponse HTTP) →
     * horodate `website_revalidated_at` (statut inchangé). MORT (échec connexion /
     * DNS / timeout) → `website_status = 'dead'` (+ horodatage, website conservé
     * pour audit). REPRENABLE : ne sélectionne que `website_revalidated_at IS NULL`,
     * donc chaque lot traité sort de la source → la boucle termine.
     */
    private function handleRevalidate(
        DomainFinderService $finder,
        ?string $dept,
        int $limit,
        int $batch,
        ?int $shards,
        ?int $shard,
    ): int {
        $processed = 0;
        $dead = 0;
        $start = microtime(true);

        while (true) {
            $q = Company::query()
                ->where('website_status', 'found')
                ->whereNotNull('website')
                ->whereNull('website_revalidated_at');
            FichesProtegees::exclure($q);
            if ($dept) {
                $q->where('department_code', $dept);
            }
            if ($shards !== null) {
                $q->whereRaw('id % ? = ?', [$shards, $shard]);
            }
            $companies = $q->limit($batch)->get();
            if ($companies->isEmpty()) {
                break;
            }

            // Re-test CONCURRENT (Http::pool) : tout le lot re-validé en parallèle.
            $aliveById = $finder->revalidateBatch($companies);

            [$batchProcessed, $batchAlive, $batchDead] = $this->flushRevalidate($companies, $aliveById);
            $processed += $batchProcessed;
            $dead += $batchDead;

            $elapsed = max(1, (int) round(microtime(true) - $start));
            $this->info("  … {$processed} revalidés · {$batchAlive} vivants · {$batchDead} morts · " . round($processed / $elapsed, 1) . '/s');
            if ($limit > 0 && $processed >= $limit) {
                break;
            }
        }

        $scope = $shards !== null ? "shard {$shard}/{$shards}" : 'dépt ' . ($dept ?: 'tous');
        $this->info("✅ Terminé (pass 3 revalidation, {$scope}) : {$processed} traités · {$dead} morts.");

        return self::SUCCESS;
    }

    /**
     * Flush RE-VALIDATION en UN bulk UPDATE (même logique VALUES que flushBatch).
     *   - VIVANT → website_revalidated_at = now() (statut inchangé, reste 'found')
     *   - MORT   → website_status = 'dead' + website_revalidated_at = now()
     *              (website conservé pour audit)
     *
     * @param  Collection<int, Company>  $companies
     * @param  array<int, bool>  $aliveById
     * @return array{0:int,1:int,2:int} [traités, vivants, morts]
     */
    private function flushRevalidate($companies, array $aliveById): array
    {
        $now = now()->format('Y-m-d H:i:sP');
        $rows = [];
        $bindings = [$now, $now];
        $processed = 0;
        $alive = 0;
        $dead = 0;

        foreach ($companies as $c) {
            // Absent de la map (entreprise sans website skippée par le service) → on
            // ne se prononce pas ; sécurité, la source garantit website non-null.
            if (! array_key_exists($c->id, $aliveById)) {
                continue;
            }
            $isAlive = $aliveById[$c->id];
            $rows[] = '(?::bigint, ?::text)';
            $bindings[] = $c->id;
            $bindings[] = $isAlive ? 'found' : 'dead';
            $processed++;
            if ($isAlive) {
                $alive++;
            } else {
                $dead++;
            }
        }

        if ($rows === []) {
            return [0, 0, 0];
        }

        $values = implode(',', $rows);
        // 2 placeholders timestamp (SET) AVANT ceux du FROM (VALUES) : ordre des
        // bindings = [now, now, ...lignes]. website n'est PAS touché (audit).
        $sql = "UPDATE companies AS c
                SET website_status = v.status,
                    website_revalidated_at = ?::timestamptz,
                    updated_at = ?::timestamptz
                FROM (VALUES {$values}) AS v(id, status)
                WHERE c.id = v.id";
        DB::update($sql, $bindings);

        return [$processed, $alive, $dead];
    }

    /**
     * Écrit tout le lot en UNE seule requête (bulk UPDATE ... FROM VALUES), au lieu
     * de 100 UPDATE séparés. Crucial en exécution distribuée où la DB est jointe via
     * un tunnel SSH : 100 round-trips/lot (~30-50 ms chacun) plomberaient le débit.
     *
     * @param  Collection<int, Company>  $companies
     * @param  array<int, string|null>  $urls
     * @return array{0:int,1:int} [traités, trouvés]
     */
    private function flushBatch($companies, array $urls, string $missStatus, string $missMethod): array
    {
        $now = now()->format('Y-m-d H:i:sP');
        $rows = [];
        $bindings = [$now, $now];
        $processed = 0;
        $found = 0;

        foreach ($companies as $c) {
            $url = $urls[$c->id] ?? null;
            $rows[] = '(?::bigint, ?::text, ?::text, ?::text)';
            $bindings[] = $c->id;
            $bindings[] = $url;
            $bindings[] = $url ? 'found' : $missStatus;
            $bindings[] = $url ? $missMethod : null;
            $processed++;
            if ($url) {
                $found++;
            }
        }

        if ($rows === []) {
            return [0, 0];
        }

        $values = implode(',', $rows);
        // Les 2 placeholders timestamp (SET) apparaissent AVANT ceux du FROM (VALUES) :
        // l'ordre des bindings doit donc être [now, now, ...lignes].
        $sql = "UPDATE companies AS c
                SET website = v.website,
                    website_status = v.status,
                    website_method = v.method,
                    website_checked_at = ?::timestamptz,
                    updated_at = ?::timestamptz
                FROM (VALUES {$values}) AS v(id, website, status, method)
                WHERE c.id = v.id
                  AND c.website IS NULL
                  AND COALESCE(c.website_method, '') NOT LIKE '" . SiteFiable::PREFIXE_DEVINE . "%'
                RETURNING c.id, c.workspace_id, c.website";
        // Un recalcul de joignabilité par lot et par espace, pour les seules fiches dont le site vient d'être écrit.
        $sites = collect(DB::select($sql, $bindings))->whereNotNull('website');
        if (config('queue.default') === 'sync') {
            // Recherche distribuée : aucune file, le calcul se jouerait ici, à travers le tunnel. La fin de la commande dit quoi lancer.
            $this->sitesSansRecalcul += $sites->count();

            return [$processed, $found];
        }
        foreach ($sites->groupBy('workspace_id') as $espace => $ecrites) {
            RecalculCible::fiches(array_map(intval(...), $ecrites->pluck('id')->all()), (string) $espace);
        }

        return [$processed, $found];
    }
}
