<?php

namespace App\Http\Controllers\Api;

use App\Crm\Campagnes\GardePresse;
use App\Crm\FichesProtegees;
use App\Crm\Ingest\OriginesDesChamps;
use App\Crm\Opco\LectureOpco;
use App\Crm\ProvenanceTiers\ProvenanceTiers;
use App\Crm\Referentiels\LibellesNaf;
use App\Crm\Sites\QuarantaineSite;
use App\Crm\Taxonomy;
use App\Http\Controllers\Concerns\VerrouOptimiste;
use App\Jobs\EnrichCompanyJob;
use App\Models\Company;
use App\Services\Email\EmailConfidenceService;
use App\Services\Waterfall\WaterfallOrchestrator;
use App\Support\ChiffreLent;
use App\Support\CompanyQueryFilters;
use App\Support\DelaiRequeteSql;
use App\Support\EligibiliteCampagne;
use App\Support\EntreprisesFermees;
use App\Support\MasquageCoordonnees;
use App\Support\PlafondExport;
use App\Support\TotalListe;
use App\Support\WorkspaceContext;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

use function Illuminate\Support\defer;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use RuntimeException;
use Spatie\QueryBuilder\QueryBuilder;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CompaniesController extends ApiController
{
    // 🔴 G43-005 (S0) — verrouillage optimiste OPTIONNEL sur `update()`. Le trait
    // ne s'active que si le client annonce l'etat qu'il modifiait ; sans jeton,
    // rien ne change. Cf. `App\Http\Controllers\Concerns\VerrouOptimiste`.
    use VerrouOptimiste;

    public function __construct(private readonly WaterfallOrchestrator $waterfall) {}

    /**
     * @OA\Get(
     *     path="/companies",
     *     tags={"Companies"},
     *     summary="Liste paginée des entreprises du workspace courant",
     *     security={{"sanctumCookie":{}}},
     *
     *     @OA\Parameter(name="per_page", in="query", @OA\Schema(type="integer", default=25, maximum=100)),
     *     @OA\Parameter(name="filter[naf]", in="query", @OA\Schema(type="string", example="6201Z")),
     *     @OA\Parameter(name="filter[size_category]", in="query", @OA\Schema(type="string", enum={"tpe","pme","eti","grand_groupe"})),
     *     @OA\Parameter(name="filter[priority]", in="query", @OA\Schema(type="string", enum={"haute","moyenne","basse","gelee"})),
     *     @OA\Parameter(name="filter[denomination]", in="query", @OA\Schema(type="string")),
     *     @OA\Parameter(name="sort", in="query", @OA\Schema(type="string", example="-quality_score")),
     *     @OA\Parameter(name="fermees", in="query", description="Entreprises fermées selon l'INSEE : masquées par défaut ; `inclure` les montre, `seules` ne montre qu'elles", @OA\Schema(type="string", enum={"inclure","seules"})),
     *
     *     @OA\Response(response=200, description="Liste paginée"),
     *     @OA\Response(response=401, description="Unauthenticated"),
     * )
     */
    public function index(Request $r): JsonResponse
    {
        $perPage = min(100, max(1, (int) $r->query('per_page', 25)));

        // Sprint 18.9 — defensive : table absente en env fraîche → liste vide
        if (! Schema::hasTable('companies')) {
            return $this->ok([
                'data' => [],
                'meta' => ['total' => 0, 'per_page' => $perPage, 'current_page' => 1, 'last_page' => 1],
            ]);
        }

        // 🔴 Scope EXPLICITE, comme `export()` le porte déjà. Cette liste ne
        // s'appuyait QUE sur la RLS : la défense en profondeur du lot L0 vaut
        // pour les DEUX couches, pas pour l'une OU l'autre. Un test
        // d'étanchéité (`EtancheiteUniversTest`) l'a découvert — un membre du
        // seul vivier obtenait des fiches commerciales dès que la RLS n'était
        // pas la couche active.
        $workspaceId = app()->bound('workspace.id') ? app('workspace.id') : null;

        if ($workspaceId === null) {
            return $this->ok([
                'data' => [],
                'meta' => ['total' => 0, 'per_page' => $perPage, 'current_page' => 1, 'last_page' => 1],
            ]);
        }

        try {
            // Les méthodes de `QueryBuilder` (allowedSorts/defaultSort) AVANT
            // le `where` Eloquent : l'ordre inverse perd le type et le scope
            // ne compilerait pas.
            $query = $this->buildFilteredQuery((string) $workspaceId)
                ->allowedSorts(...['quality_score', 'enriched_at', 'denomination', 'created_at'])
                ->defaultSort('-quality_score')
                ->where('workspace_id', $workspaceId);

            // Lot 3 (2026-10-02) — « Entreprises : ~10 s de rendu, 345 Ko
            // pour 100 lignes ». La liste rendait chaque fiche ENTIÈRE,
            // `signals` et `metadata` (JSON de plusieurs Ko) compris, que
            // l'écran n'affiche pas. `vue=liste` ne rend que les colonnes
            // de la grille. Sans ce paramètre, la réponse est inchangée
            // (les autres appelants de `/companies` ne bougent pas).
            $colonnes = $r->query('vue') === 'liste' ? self::COLONNES_LISTE : ['*'];

            // Lot N7 (2026-10-03) — `naf_label`, le libellé INSEE de la
            // sous-classe (« Programmation informatique » pour « 62.01Z »).
            // Sous-requête scalaire sur la clé primaire de la petite table de
            // référence : évaluée pour les seules lignes de la page, sans
            // effet sur le tri, les filtres ni le comptage (cf. LibellesNaf).
            $query->select(array_map(static fn (string $c): string => 'companies.' . $c, $colonnes))
                ->selectRaw(LibellesNaf::sqlLibelleSousClasse('companies') . ' AS naf_label');

            // 🔴 G41-006 (S1) — LE TOTAL COUTAIT 148 FOIS LA PAGE.
            //
            // `paginate($perPage)` emet TOUJOURS un `select count(*)` complet
            // avant d'aller chercher la page. Mesure du 2026-08-20 sur
            // `axion_crm_perf4m` (2 800 000 fiches), les deux requetes du meme
            // affichage au MEME instant :
            //
            //     count(*) ... Index Only Scan, Heap Fetches: 0
            //                  1 818,064 ms froid / 490,431 ms chaud
            //     la page  ... Index Scan, 4 tampons
            //                      3,310 ms
            //
            // Le comptage est DEJA servi par le meilleur index possible
            // (`idx_companies_ws_counts`) : aucun index ne le reparera, car
            // compter 2,8 M de lignes exige d'en visiter 2,8 M. Le seul remede
            // est de ne pas recompter a chaque affichage.
            //
            // Le 5e parametre de `paginate()` est le point d'accroche prevu par
            // le cadre lui-meme (`Eloquent\Builder::paginate()`, l. 1120 :
            // `$total = value($total) ?? $this->toBase()->getCountForPagination()`).
            // En le fournissant, on saute le comptage -- et RIEN D'AUTRE ne
            // change : le paginateur reste un `LengthAwarePaginator`, donc
            // `total`, `per_page`, `current_page` et `last_page` gardent leur
            // sens et leurs valeurs. C'est ce qui distingue ce correctif de
            // `simplePaginate()`, qui aurait supprime deux de ces quatre champs
            // et casse `CompaniesListPage.tsx:751`.
            //
            // Le total reste un comptage EXACT, simplement pas a la seconde
            // pres (60 s de fraicheur). Cf. `App\Support\TotalListe`.
            //
            // 04/10/2026 — les entreprises FERMÉES selon l'INSEE sont masquées
            // par défaut (`fermees=inclure|seules` pour les voir). Le total est
            // compté PAR DIFFÉRENCE AVANT de poser la condition : toutes (plan
            // et clé de cache inchangés) moins les fermées (petit index
            // partiel). Cf. `App\Support\EntreprisesFermees`.
            $fermees = EntreprisesFermees::mode($r->query('fermees'));
            $total = EntreprisesFermees::totalOuInconnu($query->toBase(), $fermees, $workspaceId);
            EntreprisesFermees::appliquer($query, $fermees);

            // Total pas encore connu (cache vide, base trop grande pour compter
            // dans le délai) : la page part tout de suite, sans total ni nombre
            // de pages. `suite` dit s'il y a une page d'après.
            if ($total === null) {
                $numero = min(1_000_000, max(1, (int) $r->query('page', 1)));
                $lues = $query->offset(($numero - 1) * $perPage)->limit($perPage + 1)->get();

                return $this->ok([
                    'data' => MasquageCoordonnees::masquerSiRequis($lues->take($perPage)->values()->all()),
                    'meta' => [
                        'total' => null,
                        'per_page' => $perPage,
                        'current_page' => $numero,
                        'last_page' => null,
                        'suite' => $lues->count() > $perPage,
                    ],
                ]);
            }

            $page = $query->paginate(
                $perPage,
                // Les colonnes sont posées par `select()` ci-dessus : `paginate`
                // ne les applique que si la requête n'en porte aucune.
                ['*'],
                'page',
                null,
                // `toBase()` et non `getEloquentBuilder()` : un comptage
                // n'hydrate aucun modele, et `toBase()` est compris a la fois
                // par l'enveloppe `Spatie\QueryBuilder` (reforwarde par
                // `__call`) et par l'analyse statique, qui perd le type Spatie
                // des le premier `->where()`.
                $total,
            );

            // Masquage des coordonnées pour les comptes en lecture seule
            // (§2.10). On ne transforme la sortie QUE dans ce cas : pour les
            // autres rôles, la forme de la réponse reste rigoureusement celle
            // d'avant — un masquage ne doit pas devenir une refonte d'API.
            //
            // 🔴 Relecture de la PR #261 (réserve 3) : ce masquage ne touchait
            // que `email_generic` et `phone`. La liste rend `signals` en entier
            // — donc `contact_channels.emails`, `.phones` et les CLÉS de
            // `.details` (des adresses) EN CLAIR à un compte en lecture seule,
            // et les empreintes de vérification. La liste applique désormais
            // EXACTEMENT le masquage de la fiche (`masquerSiRequis`).
            $lignes = MasquageCoordonnees::masquerSiRequis($page->items());

            return $this->ok([
                'data' => $lignes,
                'meta' => [
                    'total' => $page->total(),
                    'per_page' => $page->perPage(),
                    'current_page' => $page->currentPage(),
                    'last_page' => $page->lastPage(),
                ],
            ]);
        } catch (\Throwable $e) {
            Log::error('companies.index failed', ['exception' => $e->getMessage()]);
            report($e);

            return $this->ok([
                'data' => [],
                // Lecture impossible : le total est inconnu, pas nul.
                'meta' => ['total' => null, 'per_page' => $perPage, 'current_page' => 1, 'last_page' => 1],
                'degraded' => true,
            ]);
        }
    }

    /**
     * Query filtrée partagée entre la liste (index) et l'export.
     * Applique les MÊMES filtres → l'export = exactement la liste affichée.
     * (Les 4 derniers filtres étaient envoyés par le front mais absents ici → ignorés.)
     *
     * ⚠️ `@return QueryBuilder<Company>` est OBLIGATOIRE, pas decoratif.
     * `Spatie\QueryBuilder\QueryBuilder` est `@template TModel of Model` : sans
     * le parametre, `TModel` reste non resolu et tout ce qui recoit ensuite le
     * Builder — ici `EligibiliteCampagne::exclureOpposes()`, elle aussi
     * templatee — devient inanalysable. Mesure du 2026-08-21 : c'est la cause
     * de 5 des 38 erreurs PHPStan de la branche.
     *
     * @return QueryBuilder<Company>
     */
    /** Les colonnes de la grille Entreprises (`CompanyRow.tsx`), cf. `index`. */
    public const COLONNES_LISTE = [
        'id', 'workspace_id', 'siren', 'denomination', 'naf', 'size_category', 'effectif_range',
        'city', 'postcode', 'department_code', 'quality_score', 'priority', 'enriched_at',
        'discovery_source', 'prospection_status',
        // La pastille « Fermée » de la ligne (fermées affichées sur demande).
        'insee_ferme_le',
    ];

    public static function cleStats(string $espace): string
    {
        // `v2` (04/10/2026) : les entreprises fermées selon l'INSEE ne sont
        // plus comptées (`EntreprisesFermees`).
        return 'crm:companies:stats:v2:' . $espace;
    }

    /**
     * Lot 3 (2026-10-02) — les indicateurs de l'écran Entreprises, sur TOUTE
     * la base de l'espace.
     *
     * Avant : « Enrichies 100 % », « Top taille », « Top NAF » étaient
     * calculés sur les 100 lignes AFFICHÉES (triées par score : toutes
     * enrichies), posés à côté d'un total de 4,3 M. Désormais :
     *   - `enrichies_pct` : ESTIMATION sur un échantillon de 1 % des fiches
     *     (`TABLESAMPLE SYSTEM`, ≈ 1 s) — l'écran l'écrit « ≈ » ;
     *   - `top_taille`, `top_secteur` : décomptes exacts (index par taille et
     *     par secteur) ;
     * le tout mis en cache 30 min par espace (recalcul APRÈS la réponse
     * au-delà), ces balayages coûtant quelques secondes sur 4,3 M de fiches.
     * Ce sont des chiffres de TOUTE la base : l'écran le dit quand un filtre
     * est actif.
     */
    public function stats(): JsonResponse
    {
        $vide = ['total' => null, 'enrichies_pct' => null, 'top_taille' => null, 'top_secteur' => null, 'computed_at' => null];
        $espace = $this->espaceCourantOuNull();
        if ($espace === null || $espace === '' || ! Schema::hasTable('companies')) {
            return $this->ok($vide);
        }

        // 26/10/2026 — JAMAIS DE CALCUL DANS LA REQUÊTE À FROID. Après un
        // `cache:clear` (chaque déploiement), l'ancien `Cache::flexible` calculait
        // ici, sous un délai SQL de 120 s : le front abandonnait à 30 s, relançait
        // deux fois, et jusqu'à 3 calculs identiques tenaient chacun un worker
        // PHP. Cache vide : on répond tout de suite `$vide` (`total: null`) et le
        // calcul unique part APRÈS la réponse, sous verrou.
        if (Cache::has(self::cleStats($espace)) === false) {
            defer(fn () => $this->rechaufferStats($espace));

            return $this->ok($vide);
        }

        /** @var mixed $charge */
        $charge = Cache::flexible(
            self::cleStats($espace),
            [1800, 86400],
            fn (): array => $this->calculerStatsEnContexte($espace),
            lock: ['seconds' => 120],
        );

        return $this->ok(is_array($charge) ? $charge : $vide);
    }

    /**
     * V1-31 — les pays PRÉSENTS dans l'espace courant, avec leur nombre de fiches.
     *
     * Plus aucune liste codée côté écran : un pays apparaît dès qu'une fiche le
     * porte. Cloisonné par espace (jamais un code d'un autre espace), corbeille
     * exclue, cache court (le filtre n'a pas besoin du chiffre à la seconde).
     */
    public function pays(): JsonResponse
    {
        $espace = $this->espaceCourantOuNull();
        if ($espace === null || $espace === '' || ! Schema::hasTable('companies')) {
            return $this->ok(['data' => []]);
        }

        $pays = ChiffreLent::lire(self::clePays($espace), $espace, 300, self::calculPays($espace));

        // `null` : pas encore compté. L'écran ne propose que « Tous pays » et redemande.
        return $this->ok($pays === null ? ['data' => [], 'calcul_en_cours' => true] : ['data' => $pays]);
    }

    public static function clePays(string $espace): string
    {
        return 'crm:companies:pays:v2:' . $espace;
    }

    /**
     * Les fiches par pays, SANS relire toute la table : grouper par
     * `country_code` coûtait un balayage complet (aucun index ne porte cette
     * colonne pour la France). On compte les pays étrangers (petit index partiel
     * `idx_companies_workspace_country_nature`, hors France), et la France PAR
     * DIFFÉRENCE avec le total, lu dans l'index des compteurs. La colonne est
     * obligatoire et de forme « deux lettres » : la différence est exacte.
     *
     * @return Closure(): list<array{code: string, count: int}>
     */
    public static function calculPays(string $espace): Closure
    {
        return static function () use ($espace): array {
            $fiches = static fn () => DB::table('companies')->where('workspace_id', $espace)->whereNull('deleted_at');
            $comptes = $fiches()
                ->whereRaw("country_code <> 'FR'::bpchar")
                ->selectRaw('country_code as code, count(*) as count')
                ->groupBy('country_code')
                ->get()
                ->map(static fn (object $l): array => ['code' => trim((string) $l->code), 'count' => (int) $l->count])
                ->all();
            $france = $fiches()->count() - array_sum(array_column($comptes, 'count'));
            if ($france > 0) {
                $comptes[] = ['code' => 'FR', 'count' => $france];
            }
            usort($comptes, static fn (array $a, array $b): int => [$b['count'], $a['code']] <=> [$a['count'], $b['code']]);

            return $comptes;
        };
    }

    /**
     * Calcule et met en cache les indicateurs d'un espace, UNE SEULE FOIS à la
     * fois : `Cache::lock` (borné) écarte les appels concurrents, qui ne
     * recalculent pas. Rend `false` si un autre processus calcule déjà.
     * Sert au rattrapage après la réponse (`stats`) et à la commande de
     * réchauffage post-déploiement (`crm:entreprises:rechauffer-cache`).
     */
    public function rechaufferStats(string $espace): bool
    {
        $verrou = Cache::lock('crm:companies:stats:calcul:' . $espace, 150);
        if ($verrou->get() === false) {
            return false;
        }

        try {
            // Re-test sous verrou : un autre calcul a pu finir entre-temps.
            if (Cache::has(self::cleStats($espace)) === false) {
                Cache::flexible(
                    self::cleStats($espace),
                    [1800, 86400],
                    fn (): array => $this->calculerStatsEnContexte($espace),
                    lock: ['seconds' => 120],
                );
            }
        } catch (\Throwable $e) {
            Log::error('companies.stats rechauffage failed', ['exception' => $e->getMessage()]);
            report($e);

            return false;
        } finally {
            $verrou->release();
        }

        return true;
    }

    /** @return array<string, mixed> */
    private function calculerStatsEnContexte(string $espace): array
    {
        return DelaiRequeteSql::etendu(120, fn (): array => WorkspaceContext::run($espace, fn (): array => $this->calculerStats($espace)));
    }

    /**
     * Réchauffe le total de la liste par défaut (fermées masquées, sans
     * filtre) : même requête de base et même clé que `index()`.
     */
    public static function rechaufferTotalDefaut(string $espace): int
    {
        $base = Company::query()->whereNull('deleted_at')->where('workspace_id', $espace)->toBase();

        return EntreprisesFermees::total($base, EntreprisesFermees::MASQUER, $espace);
    }

    /** @return array<string, mixed> */
    private function calculerStats(string $espace): array
    {
        $echantillon = DB::selectOne(
            'SELECT count(*) AS n, count(enriched_at) AS e FROM companies TABLESAMPLE SYSTEM (1)
              WHERE workspace_id = ? AND deleted_at IS NULL AND insee_ferme_le IS NULL',
            [$espace],
        );
        // Petite base : l'échantillon de 1 % ne dit rien, on compte tout.
        if ((int) $echantillon->n < 500) {
            $echantillon = DB::selectOne(
                'SELECT count(*) AS n, count(enriched_at) AS e FROM companies WHERE workspace_id = ? AND deleted_at IS NULL AND insee_ferme_le IS NULL',
                [$espace],
            );
        }
        $n = (int) $echantillon->n;

        // Relecture A09 de #284 : la part est calculée sur TOUTES les fiches,
        // valeur absente comprise (groupe `null`), et non « parmi les fiches
        // renseignées » — sinon « 93 % » se lirait comme 93 % de la base.
        //
        // 04/10/2026 — les entreprises FERMÉES selon l'INSEE ne comptent pas.
        // PAR DIFFÉRENCE (cf. `EntreprisesFermees`) : la répartition de toutes
        // les fiches garde son plan, celle des fermées passe par leur petit
        // index partiel, et l'on retranche.
        $compter = static fn (string $colonne, string $mode): array => EntreprisesFermees::appliquer(
            DB::table('companies')->where('workspace_id', $espace)->whereNull('deleted_at'),
            $mode,
        )
            ->groupBy($colonne)
            ->selectRaw("{$colonne} AS code, count(*) AS n")
            ->get()
            ->mapWithKeys(static fn ($l): array => [($l->code === null ? '' : "v:{$l->code}") => (int) $l->n])
            ->all();
        $repartition = static function (string $colonne) use ($compter): array {
            $fermees = $compter($colonne, EntreprisesFermees::SEULES);
            $lignes = [];
            foreach ($compter($colonne, EntreprisesFermees::INCLURE) as $cle => $n) {
                $reste = $n - ($fermees[$cle] ?? 0);
                if ($reste > 0) {
                    $lignes[] = ['code' => $cle === '' ? null : substr((string) $cle, 2), 'n' => $reste];
                }
            }
            usort($lignes, static fn (array $a, array $b): int => $b['n'] <=> $a['n']);

            return $lignes;
        };

        $tailles = $repartition('size_category');
        $secteurs = $repartition('sector_main');
        $total = array_sum(array_column($tailles, 'n'));
        $top = static function (array $lignes, int $total): ?array {
            // La valeur la plus fréquente parmi les fiches RENSEIGNÉES, mais sa
            // part rapportée à TOUTES les fiches.
            $renseignees = array_values(array_filter($lignes, static fn (array $l): bool => $l['code'] !== null));
            $premier = $renseignees[0] ?? null;

            return $premier === null ? null : $premier + ['pct' => $total > 0 ? (int) round(100 * $premier['n'] / $total) : 0];
        };

        return [
            'total' => $total,
            'enrichies_pct' => $n === 0 ? null : (int) round(100 * (int) $echantillon->e / $n),
            'top_taille' => $top($tailles, $total),
            'top_secteur' => $top($secteurs, $total),
            'computed_at' => now()->utc()->toIso8601ZuluString(),
        ];
    }

    private function buildFilteredQuery(string $workspaceId): QueryBuilder
    {
        // Liste PARTAGÉE avec la console v2 (lot L6) : deux listes jumelles
        // finissent toujours par diverger, et l'écart se découvre par un export
        // qui ne correspond plus à la liste affichée.
        //
        // L'espace est passé aux filtres (26/10/2026) : la recherche par nom
        // n'est servie par l'index sous la RLS que par la fonction cloisonnée
        // à cet espace (`RechercheDenomination::appliquerDansEspace`).
        return QueryBuilder::for(Company::query()->whereNull('deleted_at'))
            ->allowedFilters(...CompanyQueryFilters::allowed($workspaceId));
    }

    /**
     * @OA\Get(
     *     path="/companies/export",
     *     tags={"Companies"},
     *     summary="Exporte en CSV la liste filtrée (emails, téléphones, dirigeants) pour transfert/emailing",
     *     security={{"sanctumCookie":{}}},
     *
     *     @OA\Response(response=200, description="Fichier CSV (streamé)"),
     * )
     */
    public function export(Request $r): StreamedResponse
    {
        $workspaceId = app()->bound('workspace.id') ? app('workspace.id') : null;
        $filename = 'entreprises-' . now()->format('Y-m-d') . '.csv';
        $header = ['SIREN', 'Dénomination', 'Enseigne', 'NAF', 'Taille', 'Département', 'Ville', 'Email', 'Confiance email', 'Téléphone', 'Site web', 'Google Maps', 'Contacts / dirigeants', 'Spécialité(s) santé'];
        $hasSante = Schema::hasTable('health_practitioners');

        // Table absente ou pas de workspace → CSV vide (jamais 500, jamais de fuite).
        if (! Schema::hasTable('companies') || $workspaceId === null) {
            return response()->streamDownload(function () use ($header) {
                $out = fopen('php://output', 'w');
                if ($out === false) {
                    // `php://output` ne s'ouvre pas : il n'y a aucun flux ou ecrire. On LEVE
                    // plutot que de poursuivre — `fputcsv(false, ...)` est une TypeError en
                    // PHP 8, et le telechargement rendrait un fichier vide ou tronque sans
                    // que l'operateur puisse savoir que son export est incomplet. C'est le
                    // defaut meme que le plafond partage (G41-007) sert a rendre VISIBLE.
                    throw new RuntimeException("Export CSV : impossible d'ouvrir php://output.");
                }
                fwrite($out, "\xEF\xBB\xBF");
                fputcsv($out, $header);
                fclose($out);
            }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
        }

        // Scope EXPLICITE par workspace (défense principale : pas de fuite entre
        // tenants, indépendamment de l'état RLS pendant le streaming).
        // 🔴 LES CONTACTS OPPOSÉS NE SORTENT PAS DANS LE CSV.
        //
        // Cet export embarquait `nom prénom (rôle) email téléphone` de CHAQUE
        // contact, y compris ceux inscrits en `opt_out` ou en
        // `email_suppressions` — sur 4,29 M de fiches. La garde d'éligibilité
        // existait (`EligibiliteCampagne`) mais n'était appliquée que si
        // l'appelant passait `filter[eligible_campagne]` ; l'export ne le
        // passait pas. Constaté le 2026-08-16.
        //
        // Exporter un CSV de prospects EST un usage de prospection : une
        // personne qui s'y est opposée ne doit pas y figurer, même sans son
        // adresse. On filtre donc au chargement de la relation.
        // La fermeture reçoit une `HasMany`, pas un `Builder` : on passe donc
        // `getQuery()`, qui EST la requête de la relation — les contraintes
        // s'y appliquent bien. C'est aussi ce qui rend le type générique
        // résoluble par l'analyse statique.
        $chargeContacts = static function (Relation $relation): void {
            EligibiliteCampagne::exclureOpposes($relation->getQuery(), 'contacts.email');
            // Les personnes de la presse ne sortent que par l'export presse
            // dédié, segment presse ouvert ou non (`GardePresse`).
            GardePresse::exclureContacts($relation->getQuery(), 'contacts');
            // 🔴 PROVENANCE TIERS (N12) : une personne apportée par un tiers
            // sans information suffisante ne sort pas — ni son nom, ni son
            // adresse. Rien n'est effacé en base.
            $relation->getQuery()->whereRaw('NOT ' . ProvenanceTiers::informationInsuffisanteSql('contacts'));
        };

        // `getEloquentBuilder()` : `buildFilteredQuery()` rend un
        // `Spatie\QueryBuilder\QueryBuilder`, enveloppe qui n'étend PLUS
        // `Eloquent\Builder` depuis la v6. Ici le code tournait — `chunkById`
        // est reforwardé par `__call` — mais le même geste, en `MediaController`
        // et `JournalistsController`, levait un TypeError et rendait 500
        // (constat F36-008). On déballe donc explicitement, pour que le plafond
        // partagé reçoive un vrai Builder et que les trois exports parlent le
        // même langage.
        // ⚠️ ON NE CHAINE PAS `->where(...)->getEloquentBuilder()`, ET CE N'EST
        // PAS UN GOUT. `Spatie\QueryBuilder\QueryBuilder` porte
        // `@mixin EloquentBuilder<TModel>` : pour l'analyse statique, `->where()`
        // rend un `Eloquent\Builder`, qui n'a AUCUN `getEloquentBuilder()`.
        // A l'execution le chainage marche — `__call` reforwarde puis rend
        // l'enveloppe — mais PHPStan ne peut pas le savoir, et il avait raison
        // de se plaindre : c'est le meme ecart enveloppe/Builder qui a produit
        // le 500 du constat F36-008. On garde donc l'enveloppe dans une
        // variable, on la mute, et on ne la deballe qu'une fois.
        $filtree = $this->buildFilteredQuery((string) $workspaceId);
        $filtree->where('workspace_id', $workspaceId);
        // 🔴 NON DIFFUSIBLE (lot N8, veto sécurité #313, bloquant 2) : une
        // fiche marquée par la mise à jour INSEE (`insee_non_diffusible_le`)
        // ne sort JAMAIS dans cet export de prospection — ni sa dénomination,
        // ni ses adresses, ni ses dirigeants. Rien n'est effacé en base. Pas
        // d'index dédié : la colonne est NULL sur la quasi-totalité des
        // fiches, le filtre s'applique aux lignes déjà lues par l'export.
        $filtree->whereNull('companies.insee_non_diffusible_le');
        // FERMÉES INSEE (décision du 27/10/2026) : masquées par défaut aussi à
        // l'export ; `fermees=inclure|seules` les remet. Rien n'est effacé.
        EntreprisesFermees::appliquer($filtree, EntreprisesFermees::mode($r->query('fermees')));
        $filtree->with($hasSante
            ? ['contacts' => $chargeContacts, 'healthPractitioners']
            : ['contacts' => $chargeContacts]);

        $query = $filtree->getEloquentBuilder();

        $confidenceScorer = new EmailConfidenceService;

        // `$hasSante` doit traverser les DEUX fermetures : il est décidé ici
        // (la table `health_practitioners` existe-t-elle ?) mais relu tout au
        // fond, à la ligne des spécialités. Il manquait des deux `use` : la
        // colonne « Spécialité(s) santé » était donc TOUJOURS vide à l'export,
        // et PHP lisait une variable indéfinie à chaque ligne.
        return response()->streamDownload(function () use ($query, $header, $confidenceScorer, $hasSante) {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                // `php://output` ne s'ouvre pas : il n'y a aucun flux ou ecrire. On LEVE
                // plutot que de poursuivre — `fputcsv(false, ...)` est une TypeError en
                // PHP 8, et le telechargement rendrait un fichier vide ou tronque sans
                // que l'operateur puisse savoir que son export est incomplet. C'est le
                // defaut meme que le plafond partage (G41-007) sert a rendre VISIBLE.
                throw new RuntimeException("Export CSV : impossible d'ouvrir php://output.");
            }
            fwrite($out, "\xEF\xBB\xBF"); // BOM UTF-8 → Excel FR lit les accents
            fputcsv($out, $header);
            // 🔴 PLAFOND (constat G41-007, S1). `chunkById(1000)` était stable
            // en mémoire, mais SANS BORNE : au volume mesuré — 4 295 349 fiches
            // — cela fait 4 296 allers-retours SQL et gèle un worker PHP-FPM au
            // moins deux minutes. Le plafond rend le pire cas FINI, et le
            // fichier DIT qu'il est coupé. Cf. App\Support\PlafondExport.
            $tronque = PlafondExport::parcourirBorne($query, function ($c) use ($out, $confidenceScorer, $hasSante) {
                // 🔴 QUARANTAINE (lot N5, `QuarantaineSite`) : une adresse
                // venue d'un site deviné non vérifié ne sort JAMAIS du
                // fichier. La fiche et la personne sortent, sans l'adresse —
                // rien n'est effacé en base. Jugé sur la ligne déjà lue.
                $methode = $c->getAttribute('website_method');
                $site = $c->getAttribute('website');
                $site = is_string($site) ? $site : null;
                $nonVerifiee = QuarantaineSite::ficheNonVerifiee(is_string($methode) ? $methode : null, $c->getRawOriginal('metadata'));
                // Site trouvé par candidat : seul le domaine prouvé est libéré.
                $ancien = QuarantaineSite::siteAncien($c->getRawOriginal('metadata'));
                $contacts = $c->contacts
                    ->map(function ($ct) use ($site, $nonVerifiee, $ancien) {
                        $name = trim(($ct->first_name ?? '') . ' ' . ($ct->last_name ?? ''));
                        $email = (string) ($ct->email ?? '');
                        if (QuarantaineSite::personne($nonVerifiee, $ct->discovery_source, $email, $site, $ancien)) {
                            $email = '';
                        }
                        $bits = array_filter([
                            $name,
                            $ct->role ? "({$ct->role})" : '',
                            $email,
                            $ct->phone ?? '',
                        ]);

                        return trim(implode(' ', $bits));
                    })
                    ->filter()
                    ->implode(' | ');
                $specialites = $hasSante
                    ? $c->healthPractitioners->pluck('specialite')->filter()->unique()->implode(', ')
                    : '';
                // Lien Google Maps : coordonnées GPS si dispo (précis), sinon
                // requête textuelle sur l'adresse postale.
                if ($c->lat !== null && $c->lon !== null) {
                    $mapsUrl = 'https://www.google.com/maps/search/?api=1&query=' . $c->lat . ',' . $c->lon;
                } else {
                    $mapsUrl = 'https://www.google.com/maps/search/?api=1&query='
                        . rawurlencode(trim(($c->address ?? '') . ', ' . ($c->postcode ?? '') . ' ' . ($c->city_name ?? $c->city ?? '')));
                }
                $generique = $c->email_generic;
                fputcsv($out, [
                    $c->siren,
                    $c->denomination,
                    $c->enseigne,
                    $c->naf,
                    $c->size_category,
                    $c->department_code,
                    $c->city_name,
                    QuarantaineSite::adresseFiche($nonVerifiee, (string) $generique, $site, $ancien) ? null : $generique,
                    $this->resolveBestConfidence($c, $confidenceScorer, $nonVerifiee, $ancien),
                    $c->phone,
                    $c->website,
                    $mapsUrl,
                    $contacts,
                    $specialites,
                ]);
            });
            if ($tronque) {
                PlafondExport::ecrireAvertissement($out, count($header));
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8'] + PlafondExport::entetes());
    }

    /**
     * Confiance email A/B/C à afficher pour une société dans l'export.
     * Utilise `best_email_confidence` s'il est déjà calculé (cron
     * prospection:score-email-confidence) ; sinon recalcule à la volée depuis
     * les contacts déjà eager-loaded + email_generic (aucune requête N+1).
     *
     * Site deviné non vérifié (`$nonVerifiee`, lot N5) : la note écrite peut
     * venir d'une adresse en quarantaine (« A » = domaine deviné). On la
     * recalcule sur les SEULES adresses qui sortent, sans site de référence.
     * Site trouvé par candidat (`$siteAncien`) : même recalcul, le site prouvé
     * servant de référence.
     */
    private function resolveBestConfidence(Company $c, EmailConfidenceService $scorer, bool $nonVerifiee = false, ?string $siteAncien = null): ?string
    {
        if ($nonVerifiee || $siteAncien !== null) {
            $best = null;
            foreach ($c->contacts as $ct) {
                $email = (string) ($ct->email ?? '');
                if ($email === '' || QuarantaineSite::personne($nonVerifiee, $ct->discovery_source, $email, $c->website, $siteAncien)) {
                    continue;
                }
                // Site prouvé par candidat : il sert de référence ; deviné, non.
                $conf = $scorer->score($email, $nonVerifiee ? null : $c->website);
                if ($conf !== null && ($best === null || strcmp($conf, $best) < 0)) {
                    $best = $conf;
                }
            }
            $generique = (string) ($c->email_generic ?? '');
            if ($generique !== '' && ! QuarantaineSite::adresseFiche($nonVerifiee, $generique, $c->website, $siteAncien)) {
                $conf = $scorer->score($generique, $c->website);
                if ($conf !== null && ($best === null || strcmp($conf, $best) < 0)) {
                    $best = $conf;
                }
            }

            return $best;
        }
        if (! empty($c->best_email_confidence)) {
            return $c->best_email_confidence;
        }

        $rank = ['A' => 1, 'B' => 2, 'C' => 3];
        $best = null;
        $consider = function (?string $conf) use (&$best, $rank): void {
            if ($conf !== null && isset($rank[$conf]) && ($best === null || $rank[$conf] < $rank[$best])) {
                $best = $conf;
            }
        };

        foreach ($c->contacts as $ct) {
            $consider($ct->email_confidence ?? ($ct->email ? $scorer->score((string) $ct->email, $c->website) : null));
        }
        if (! empty($c->email_generic)) {
            $consider($scorer->score((string) $c->email_generic, $c->website));
        }

        return $best;
    }

    /**
     * @OA\Post(
     *     path="/companies",
     *     tags={"Companies"},
     *     summary="Crée une entreprise manuellement (SIREN obligatoire)",
     *     security={{"sanctumCookie":{}}},
     *
     *     @OA\RequestBody(required=true, @OA\JsonContent(
     *         required={"siren"},
     *
     *         @OA\Property(property="siren", type="string", example="123456789"),
     *         @OA\Property(property="denomination", type="string"),
     *         @OA\Property(property="discovery_source", type="string"),
     *     )),
     *
     *     @OA\Response(response=201, description="Créée"),
     *     @OA\Response(response=422, description="Validation"),
     * )
     */
    public function store(Request $r): JsonResponse
    {
        $validated = $r->validate([
            'siren' => ['required', 'string', 'size:9', 'regex:/^\d{9}$/'],
            'denomination' => ['nullable', 'string', 'max:255'],
            'discovery_source' => ['nullable', 'string', 'max:64'],
        ]);
        $workspaceId = app()->bound('workspace.id') ? app('workspace.id') : null;
        $company = Company::create([
            'workspace_id' => $workspaceId,
            'siren' => $validated['siren'],
            'denomination' => $validated['denomination'] ?? null,
            'discovery_source' => $validated['discovery_source'] ?? 'manual',
        ]);

        // G41-006 : le total de la liste est mis en cache 60 s. Sans cet oubli,
        // l'operateur creerait une fiche, la verrait s'afficher, et le compteur
        // juste au-dessus continuerait d'annoncer l'ancien nombre pendant une
        // minute -- le produit contredirait le geste qu'il vient de faire.
        // Le patron est celui de `CompteursHub::oublier`, appele au meme titre
        // par `BulkController` apres une action de masse.
        if (is_string($workspaceId) && $workspaceId !== '') {
            TotalListe::oublier($workspaceId);
        }

        // Meme regle qu'a la fiche : ce qui sort porte `phone` et
        // `email_generic`. Une creation par un role sans `contacts.view_pii`
        // (role sur mesure : le referentiel seme n'en produit pas) ne doit pas
        // devenir la porte que `show()` vient de fermer.
        return $this->ok(MasquageCoordonnees::masquerSiRequis($company), 201);
    }

    /**
     * @OA\Get(
     *     path="/companies/{company}",
     *     tags={"Companies"},
     *     summary="Détail d'une entreprise (contacts + tags inclus)",
     *     security={{"sanctumCookie":{}}},
     *
     *     @OA\Parameter(name="company", in="path", required=true, @OA\Schema(type="integer")),
     *
     *     @OA\Response(response=200, description="OK"),
     *     @OA\Response(response=404, description="Not found"),
     * )
     */
    public function show(Company $company): JsonResponse
    {
        // Meme raison que sur les contacts : la fiche d'un autre locataire etait
        // lisible en devinant un identifiant (F36-005 / B12-001, S0).
        $this->refuserHorsEspace($company);

        $relations = ['contacts', 'tags'];
        if (Schema::hasTable('health_practitioners')) {
            $relations[] = 'healthPractitioners';
        }

        // 🔴 B12-002 / F36-006 (S1). Le masquage couvrait TROIS listes et
        // AUCUNE fiche. Ici la fiche charge `contacts` : elle livrait donc les
        // coordonnees NOMINATIVES, pas seulement l'accueil de la societe. Et
        // cette route ne porte aucune permission au-dela du groupe
        // (routes/api.php:138) : un `viewer` -- qui n'a que `companies.view`,
        // `llm.view_usage`, `rgpd.view` -- l'atteint. Les identifiants de
        // `companies` etant des entiers consecutifs, il suffisait de lire la
        // liste masquee, d'y relever les identifiants, puis de rappeler chaque
        // fiche une par une. Le masquage des listes ne coutait rien.
        //
        // `masquerSiRequis` descend dans les relations DEJA chargees : la regle
        // ne vit plus dans l'appelant, qui n'a plus a savoir quelles colonnes
        // portent une coordonnee.
        // Lot N7 — même libellé que la liste, par la même expression SQL.
        $libelle = DB::selectOne(
            'SELECT ' . LibellesNaf::sqlLibelleSousClasse('companies') . ' AS naf_label FROM companies WHERE id = ?',
            [$company->getKey()],
        );
        $company->setAttribute('naf_label', $libelle?->naf_label);
        // Lot O14 — IDCC et OPCO, en lecture seule (`companies_opco`) ; null
        // tant que rien n'est connu pour cette fiche.
        $company->setAttribute('opco', LectureOpco::pourEntreprise((int) $company->getKey(), (string) $company->workspace_id));

        return $this->ok(MasquageCoordonnees::masquerSiRequis($company->load($relations)));
    }

    /**
     * @OA\Put(
     *     path="/companies/{company}",
     *     tags={"Companies"},
     *     summary="Met à jour une entreprise (champs éditables côté commercial)",
     *     security={{"sanctumCookie":{}}},
     *
     *     @OA\Parameter(name="company", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Parameter(name="If-Match", in="header", required=false,
     *         description="Jeton de version OPTIONNEL (G43-005) : celui de l'en-tête `ETag` d'une réponse 200. La mise à jour est refusée en 409 si la fiche a changé depuis. Sans cet en-tête, aucun contrôle de concurrence — comportement historique.",
     *
     *         @OA\Schema(type="string", example="3f1c9a0b2d4e6f8091a2b3c4d5e6f708")),
     *
     *     @OA\RequestBody(@OA\JsonContent(
     *
     *         @OA\Property(property="priority", type="string", enum={"haute","moyenne","basse","gelee"}),
     *         @OA\Property(property="denomination", type="string"),
     *         @OA\Property(property="website", type="string", format="url"),
     *         @OA\Property(property="phone", type="string"),
     *         @OA\Property(property="linkedin_url", type="string", format="url"),
     *         @OA\Property(property="updated_at", type="string", format="date-time",
     *             description="Forme dégradée du jeton de version, alternative à `If-Match`. À prendre dans un GET, jamais dans le corps d'un PUT : celui-ci rend l'horodatage calculé par PHP, pas celui posé par le trigger Postgres."),
     *     )),
     *
     *     @OA\Response(response=200, description="Updated — l'en-tête `ETag` porte le jeton de l'état d'après"),
     *     @OA\Response(response=409, description="version_conflict — la fiche a été modifiée depuis la lecture du client. Le corps porte `current_version`, avec lequel rejouer."),
     * )
     */
    public function update(Request $r, Company $company): JsonResponse
    {
        // Constat B12-001 / F36-005 : la resolution de route rendait
        // l'enregistrement sans aucun filtre d'espace. 404, jamais 403 :
        // « interdit » confirmerait son existence.
        $this->refuserHorsEspace($company);

        // 🔴 G43-005 (S0) — DEUX SAISIES SIMULTANEES, UNE DISPARAISSAIT EN SILENCE.
        //
        // Cette methode ecrivait sur ce que la resolution de route avait charge,
        // sans jamais comparer avec l'etat que le client croyait modifier. Deux
        // commerciaux ouvrent la meme fiche, enregistrent chacun leur
        // formulaire : les DEUX recoivent 200, la premiere saisie est effacee,
        // personne n'est averti. Mesure le 2026-08-20 par
        // `tests/Feature/EditionConcurrenteTest.php`.
        //
        // Le controle est OPTIONNEL, et c'est delibere. Le client qui veut etre
        // protege envoie l'etat sur lequel il travaillait (`If-Match`, ou
        // `updated_at` dans le corps) et recoit 409 s'il a ete double. Celui qui
        // n'envoie rien garde EXACTEMENT le comportement d'avant : imposer le
        // jeton reviendrait a rendre 409 a tout appelant existant, c'est-a-dire
        // a changer le contrat de la route au lieu de corriger un defaut.
        //
        // Ce controle precede la validation : un conflit d'edition n'est pas une
        // faute de saisie, et le signaler en premier evite d'annoncer un 422 sur
        // un formulaire qui, de toute facon, ne devait pas etre ecrit.
        $this->refuserSiVersionPerimee($r, $company);

        $validated = $r->validate([
            'priority' => ['nullable', Rule::in(['haute', 'moyenne', 'basse', 'gelee'])],
            'denomination' => ['nullable', 'string', 'max:255'],
            'website' => ['nullable', 'url', 'max:255'],
            'phone' => ['nullable', 'string', 'max:32'],
            'linkedin_url' => ['nullable', 'url', 'max:255'],
        ]);
        $company->fill($validated);
        // Synchro console du site ↔ CRM (25/10/2026) — chaque colonne
        // RÉELLEMENT modifiée ici est notée `manual` dans `field_origins`, avec
        // sa date dans `field_origins_at` : la synchro du dossier client
        // (`DossierClientIngest`) n'écrase jamais une retouche manuelle par une
        // valeur plus ancienne, et les collecteurs ne la réécrivent pas
        // (`Taxonomy::FIELD_ORIGINS_PROTEGEES`). Une colonne envoyée à
        // l'identique n'est pas marquée.
        $modifiees = array_keys($company->getDirty());
        if ($modifiees !== []) {
            $brut = $company->getAttributes();
            $company->forceFill(OriginesDesChamps::marquer(
                $brut['field_origins'] ?? null,
                $brut['field_origins_at'] ?? null,
                $modifiees,
                Taxonomy::FIELD_ORIGIN_MANUELLE,
                now()->toIso8601String(),
                // Fenêtre de déploiement : le code démarre AVANT `migrate`.
                // Tant que la colonne n'existe pas, on ne l'écrit pas.
                avecDates: array_key_exists('field_origins_at', $brut),
            ));
        }
        $company->save();

        // L'ecriture est faite AVANT le masquage : ce qui part en reponse est
        // masque, ce qui est en base ne l'est pas. Une garde relit la base
        // apres coup pour l'interdire (MasquageFicheDetailleeTest).
        //
        // L'en-tete `ETag` porte le jeton de l'etat d'APRES : sans lui, aucun
        // client ne pourrait obtenir de jeton, et le verrou serait du decor. Le
        // CORPS de la reponse, lui, n'est pas modifie d'un octet.
        return $this->avecJetonDeVersion(
            $this->ok(MasquageCoordonnees::masquerSiRequis($company)),
            $company,
        );
    }

    /**
     * @OA\Delete(
     *     path="/companies/{company}",
     *     tags={"Companies"},
     *     summary="Soft-delete une entreprise (deleted_at posé)",
     *     security={{"sanctumCookie":{}}},
     *
     *     @OA\Parameter(name="company", in="path", required=true, @OA\Schema(type="integer")),
     *
     *     @OA\Response(response=204, description="No content"),
     * )
     */
    public function destroy(Company $company): JsonResponse
    {
        // Constat B12-001 / F36-005 : la resolution de route rendait
        // l'enregistrement sans aucun filtre d'espace. 404, jamais 403 :
        // « interdit » confirmerait son existence.
        $this->refuserHorsEspace($company);

        // Une fiche protégée (organisateurs d'événements) ne part pas à la
        // corbeille d'un clic : 409 et le motif, jamais un 204 silencieux.
        if (FichesProtegees::estProtegee((int) $company->id)) {
            return response()->json([
                'error' => 'fiche_protegee',
                'message' => "Cette fiche est protégée (organisateurs d'événements) : elle ne se supprime pas depuis la console.",
            ], 409);
        }

        $company->delete();

        // Meme raison qu'a la creation (G41-006) : la corbeille sort la fiche
        // de la liste, donc du total. Un compteur qui ne redescend pas apres
        // une suppression est le defaut le plus visible qu'un cache puisse
        // produire.
        $workspaceId = $company->getAttribute('workspace_id');
        if (is_string($workspaceId) && $workspaceId !== '') {
            TotalListe::oublier($workspaceId);
        }

        return response()->json(null, 204);
    }

    /**
     * @OA\Post(
     *     path="/companies/{company}/enrich",
     *     tags={"Companies"},
     *     summary="Déclenche l'enrichissement waterfall (NAF→SIRENE→LLM→scrape)",
     *     security={{"sanctumCookie":{}}},
     *
     *     @OA\Parameter(name="company", in="path", required=true, @OA\Schema(type="integer")),
     *
     *     @OA\Response(response=200, description="Entreprise enrichie"),
     * )
     */
    public function enrich(Company $company): JsonResponse
    {
        // Constat B12-001 / F36-005 : la resolution de route rendait
        // l'enregistrement sans aucun filtre d'espace. 404, jamais 403 :
        // « interdit » confirmerait son existence.
        $this->refuserHorsEspace($company);

        // Le waterfall refuserait en silence : l'API répondrait « enrichie ».
        if (FichesProtegees::estProtegee((int) $company->id)) {
            return response()->json([
                'error' => 'fiche_protegee',
                'message' => "Cette fiche est protégée (organisateurs d'événements) : elle n'est pas enrichie.",
            ], 409);
        }

        $this->waterfall->enrich($company);

        // Quatrieme site qui rend une coordonnee : l'enrichissement RENVOIE
        // les contacts qu'il vient de decouvrir -- c'est meme sa raison d'etre.
        return $this->ok(MasquageCoordonnees::masquerSiRequis($company->fresh()->load('contacts')));
    }

    /**
     * @OA\Post(
     *     path="/companies/bulk-enrich",
     *     tags={"Companies"},
     *     summary="Enrichit en bulk jusqu'à 500 entreprises via job Horizon",
     *     security={{"sanctumCookie":{}}},
     *
     *     @OA\RequestBody(required=true, @OA\JsonContent(
     *         required={"ids"},
     *
     *         @OA\Property(property="ids", type="array", maxItems=500, @OA\Items(type="integer")),
     *     )),
     *
     *     @OA\Response(response=200, description="Jobs queués"),
     * )
     */
    public function bulkEnrich(Request $r): JsonResponse
    {
        $ids = $r->validate(['ids' => 'required|array|max:500', 'ids.*' => 'integer'])['ids'];

        // B11-002 : l'espace vient de la REQUETE, pas de la ligne. Sous RLS
        // armee, un job ne peut pas relire lui-meme le `workspace_id` d'une
        // entreprise : sa lecture d'amorcage serait filtree, elle aussi.
        $workspaceId = app()->bound('workspace.id') ? (string) app('workspace.id') : null;

        foreach ($ids as $id) {
            dispatch((new EnrichCompanyJob((int) $id))->pourEspace($workspaceId));
        }

        return $this->ok(['queued' => count($ids)]);
    }

    /**
     * @OA\Post(
     *     path="/companies/{company}/recompute-score",
     *     tags={"Companies"},
     *     summary="Recalcule le quality_score (fonction Postgres)",
     *     security={{"sanctumCookie":{}}},
     *
     *     @OA\Parameter(name="company", in="path", required=true, @OA\Schema(type="integer")),
     *
     *     @OA\Response(response=200, description="Score recalculé"),
     * )
     */
    public function recomputeScore(Company $company): JsonResponse
    {
        // Constat B12-001 / F36-005 : la resolution de route rendait
        // l'enregistrement sans aucun filtre d'espace. 404, jamais 403 :
        // « interdit » confirmerait son existence.
        $this->refuserHorsEspace($company);

        DB::statement('SELECT recompute_company_quality_score(?)', [$company->id]);

        return $this->ok(MasquageCoordonnees::masquerSiRequis($company->fresh()));
    }
}
