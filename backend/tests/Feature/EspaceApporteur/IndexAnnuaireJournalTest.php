<?php

use App\Crm\Sites\SiteFiable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
 * V4-01 — les index de l'annuaire et le journal des appels de l'espace apporteur. Données fictives.
 */
uses(TestCase::class, RefreshDatabase::class);

const V401_FICHIER = 'migrations/2026_12_22_000810_annuaire_index_et_journal.php';

function v401Journal(array $valeurs = []): void
{
    $ws = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $ws, 'name' => 'V401', 'slug' => 'v401-' . substr($ws, 0, 8)]);
    DB::table('espace_apporteur_journal')->insert($valeurs + ['workspace_id' => $ws, 'geste' => 'recherche', 'statut' => 200,
        'requete_id' => (string) Str::uuid(), 'duree_ms' => 12]);
}

/** Vrai si l'instruction est refusée par la base (dans un point de sauvegarde). */
function v401Refuse(Closure $geste): bool
{
    try {
        DB::transaction($geste);
    } catch (QueryException) {
        return true;
    }

    return false;
}

const V401_INDEX = ['idx_companies_annuaire_commune', 'idx_companies_annuaire_departement', 'idx_companies_annuaire_naf',
    'idx_companies_annuaire_nom', 'idx_companies_annuaire_site'];

/** @return list<string> */
function v401Index(): array
{
    return DB::table('pg_indexes')->where('indexname', 'like', 'idx_companies_annuaire%')->orderBy('indexname')->pluck('indexname')->all();
}

test('V4-01 — cinq index valides, limités aux fiches présentables', function () {
    expect(v401Index())->toBe(V401_INDEX);
    foreach (V401_INDEX as $nom) {
        $i = DB::selectOne('SELECT indisvalid AS ok, pg_get_expr(indpred, indrelid) AS predicat FROM pg_index WHERE indexrelid = ?::regclass', [$nom]);
        expect((bool) $i->ok)->toBeTrue()
            ->and($i->predicat)->toContain('deleted_at IS NULL', 'legal_form ~', 'personne_physique', 'insee_non_diffusible_le IS NULL', 'insee_ferme_le IS NULL', 'archive_reason');
    }
});

test('V4-01 — sous le rôle applicatif et la RLS, chaque filtre est servi par son index, sans lire le tas', function (string $filtre, string $index, ?string $condition) {
    $migration = require database_path(V401_FICHIER);
    $constante = static fn (string $nom): string => (string) (new ReflectionClassConstant($migration, $nom))->getValue();
    $filtre = strtr($filtre, ['{COMMUNE}' => $constante('COMMUNE'), '{SITE}' => $constante('PRESENTABLE') . ' AND ' . $constante('SITE_FIABLE')]);
    $ws = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $ws, 'name' => 'V401', 'slug' => 'v401-' . substr($ws, 0, 8)]);
    DB::statement("INSERT INTO companies (workspace_id, siren, denomination, naf, legal_form, department_code, insee, sector_main)
        SELECT ?, (300000000 + g)::text, 'FICTIVE ' || g, '62.0' || g % 9 || 'Z', '5710', (10 + g % 80)::text, (10 + g % 80) || '001', 's' || g % 30
        FROM generate_series(1, 3000) g", [$ws]);
    // `ANALYZE` ne réécrit pas les statistiques d'un index partiel VIDE (aucune fiche semée n'a de site) : celles d'un test
    // précédent, ou de l'autovacuum, restaient et changeaient le plan selon l'ordre. Effacées ici, dans la transaction annulée.
    DB::statement("DELETE FROM pg_statistic WHERE starelid IN (SELECT indexrelid FROM pg_index WHERE indrelid = 'companies'::regclass)");
    DB::statement('ANALYZE companies');
    DB::statement('SET LOCAL ROLE "' . config('database.connections.pgsql_app.username') . '"');
    DB::select("SELECT set_config('app.current_workspace_id', ?, true)", [$ws]);
    DB::statement('SET LOCAL enable_seqscan = off');
    DB::statement('SET LOCAL enable_bitmapscan = off');
    $plan = implode("\n", array_column(DB::select("EXPLAIN SELECT id FROM companies WHERE workspace_id = '{$ws}'
        AND {$constante('PRESENTABLE')} AND {$filtre} ORDER BY denomination_normalized, id LIMIT 1000"), 'QUERY PLAN'));
    DB::statement('RESET ROLE');

    expect($plan)->toContain('Index Only Scan using ' . $index)->not->toContain('legal_form')->not->toContain('metadata');
    if ($condition !== null) {
        expect($plan)->toMatch('/Index Cond: .*' . $condition . '/');
    }
})->with([
    'naf' => ["naf IN ('62.01Z')", 'idx_companies_annuaire_naf', '62\.01Z'],
    'département' => ["department_code IN ('38')", 'idx_companies_annuaire_departement', '38'],
    'commune' => ["{COMMUNE} IN ('38001')", 'idx_companies_annuaire_commune', '38001'],
    'avec site' => ["department_code IN ('38') AND EXISTS (SELECT 1 FROM companies s WHERE s.id = companies.id AND s.workspace_id = companies.workspace_id AND {SITE})", 'idx_companies_annuaire_site', null],
]);

test('V4-01 — la condition du site est celle de SiteFiable, mot pour mot', function () {
    $copie = (string) (new ReflectionClassConstant(require database_path(V401_FICHIER), 'SITE_FIABLE'))->getValue();
    expect($copie)->toBe("website <> '' AND " . str_replace('companies.', '', SiteFiable::fiableSql()));
});

test('V4-01 — le journal n’a QUE ces colonnes : ni apporteur, ni entreprise, ni filtre en clair', function () {
    $colonnes = DB::table('information_schema.columns')->where('table_name', 'espace_apporteur_journal')
        ->orderBy('ordinal_position')->pluck('column_name')->all();

    expect($colonnes)->toBe(['id', 'workspace_id', 'geste', 'requete_id', 'statut', 'nb_resultats', 'page', 'empreinte_filtres', 'duree_ms', 'cree_le']);
});

test('V4-01 — chaque code de retour convenu est admis', function (int $statut) {
    v401Journal(['statut' => $statut]);
    expect((int) DB::table('espace_apporteur_journal')->value('statut'))->toBe($statut);
})->with([200, 400, 404, 429, 503]);

test('V4-01 — le journal refuse toute valeur hors de sa forme', function (array $valeurs) {
    expect(fn () => DB::transaction(fn () => v401Journal($valeurs)))->toThrow(QueryException::class, 'SQLSTATE[23514]');
})->with([
    'filtre en clair' => [['empreinte_filtres' => 'naf=62.01Z']],
    'SIRET' => [['empreinte_filtres' => '30000000100011']],
    'geste' => [['geste' => 'export']],
    'code de retour' => [['statut' => 500]],
    'page 26' => [['page' => 26]],
    'durée négative' => [['duree_ms' => -1]],
]);

test('V4-01 — ajout seul : ni modification, ni suppression, ni vidage', function () {
    v401Journal(['empreinte_filtres' => hash('sha256', 'fictif'), 'page' => 1, 'nb_resultats' => 20]);

    expect(v401Refuse(fn () => DB::table('espace_apporteur_journal')->update(['statut' => 404])))->toBeTrue()
        ->and(v401Refuse(fn () => DB::table('espace_apporteur_journal')->delete()))->toBeTrue()
        ->and(v401Refuse(fn () => DB::statement('TRUNCATE espace_apporteur_journal')))->toBeTrue()
        ->and(DB::table('espace_apporteur_journal')->count())->toBe(1);
});

test('V4-01 — RLS forcée, et le rôle applicatif n’a que SELECT et INSERT', function () {
    $rls = DB::selectOne("SELECT relrowsecurity AS a, relforcerowsecurity AS f FROM pg_class WHERE oid = 'espace_apporteur_journal'::regclass");
    $role = (string) config('database.connections.pgsql_app.username');
    $droits = DB::table('information_schema.role_table_grants')->where('table_name', 'espace_apporteur_journal')
        ->where('grantee', $role)->orderBy('privilege_type')->pluck('privilege_type')->all();

    expect([(bool) $rls->a, (bool) $rls->f])->toBe([true, true])
        ->and($droits)->toBe(['INSERT', 'SELECT']);
});

test('V4-01 — down() retire les index seuls, le journal reste ; up() est rejouable', function () {
    v401Journal();
    $migration = require database_path(V401_FICHIER);

    $migration->down();
    expect(v401Index())->toBe([])->and(DB::table('espace_apporteur_journal')->count())->toBe(1);

    $migration->up();
    $migration->up();
    expect(v401Index())->toBe(V401_INDEX)->and(DB::table('espace_apporteur_journal')->count())->toBe(1);
});

test('V4-01 — un index resté invalide après sa pose fait ÉCHOUER la migration ; le rejeu le reconstruit', function () {
    $migration = require database_path(V401_FICHIER);
    $migration->down();
    // Même effet qu'une connexion coupée puis rejouée par Laravel : l'index existe, invalide, et IF NOT EXISTS passe.
    $casser = true;
    DB::listen(function ($q) use (&$casser) {
        if ($casser && str_contains($q->sql, 'IF NOT EXISTS idx_companies_annuaire_nom')) {
            $casser = false;
            DB::statement("UPDATE pg_index SET indisvalid = false WHERE indexrelid = 'idx_companies_annuaire_nom'::regclass");
        }
    });

    expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'idx_companies_annuaire_nom');
    $migration->up();
    expect(v401Index())->toBe(V401_INDEX)
        ->and((bool) DB::selectOne("SELECT indisvalid AS ok FROM pg_index WHERE indexrelid = 'idx_companies_annuaire_nom'::regclass")->ok)->toBeTrue()
        ->and(DB::selectOne('SHOW lock_timeout')->lock_timeout)->toBe('0');
});

test('V4-01 — la liste des formes juridiques est fermée : ni personne, ni groupement de personnes, ni code inconnu', function () {
    $presentable = (string) (new ReflectionClassConstant(require database_path(V401_FICHIER), 'PRESENTABLE'))->getValue();
    foreach (['1000', '2110', '2210', '2310', '2900', '3999', '8888', '9999'] as $code) {
        expect($presentable)->not->toContain($code);
    }
    expect($presentable)->toContain('|5499|', '|5710|', '|6540|', '|9220|', '[ND]');
});
