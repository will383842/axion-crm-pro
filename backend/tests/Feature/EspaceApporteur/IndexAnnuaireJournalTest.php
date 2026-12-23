<?php

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
 * V4-01 — index de l'annuaire et journal des appels de l'espace apporteur. Données fictives.
 */
uses(TestCase::class, RefreshDatabase::class);

const V401_FICHIER = 'migrations/2026_12_22_000810_annuaire_index_et_journal.php';

function v401Journal(array $valeurs = []): void
{
    $ws = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $ws, 'name' => 'V401', 'slug' => 'v401-' . substr($ws, 0, 8)]);
    DB::table('espace_apporteur_journal')->insert($valeurs + ['workspace_id' => $ws, 'geste' => 'recherche', 'statut' => 200]);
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

function v401Index(): ?string
{
    return DB::selectOne("SELECT indexdef FROM pg_indexes WHERE indexname = 'idx_companies_annuaire'")?->indexdef;
}

test('V4-01 — index (espace, NAF, code postal) des fiches non supprimées, et valide', function () {
    expect(v401Index())->toContain('(workspace_id, naf, postcode text_pattern_ops)')->toContain('WHERE (deleted_at IS NULL)');
    expect((bool) DB::selectOne("SELECT indisvalid AS ok FROM pg_index WHERE indexrelid = 'idx_companies_annuaire'::regclass")->ok)->toBeTrue();
});

test('V4-01 — le journal n’a QUE ces colonnes : aucune ne désigne un apporteur, un appel ou une machine', function () {
    $colonnes = DB::table('information_schema.columns')->where('table_name', 'espace_apporteur_journal')
        ->orderBy('ordinal_position')->pluck('column_name')->all();

    expect($colonnes)->toBe(['id', 'workspace_id', 'geste', 'statut', 'nb_resultats', 'page', 'naf', 'departement', 'code_postal', 'company_id', 'cree_le']);
});

test('V4-01 — les colonnes de filtre refusent tout texte libre', function (array $valeurs) {
    expect(fn () => DB::transaction(fn () => v401Journal($valeurs)))->toThrow(QueryException::class, 'SQLSTATE[23514]');
})->with([
    'naf' => [['naf' => 'apporteur-42']],
    'département' => [['departement' => 'A7']],
    'code postal' => [['code_postal' => 'abcde']],
    'geste' => [['geste' => 'export']],
]);

test('V4-01 — ajout seul : ni modification, ni suppression, ni vidage', function () {
    v401Journal(['naf' => '62.01Z', 'departement' => '2A', 'code_postal' => '20000']);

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

test('V4-01 — down() retire l’index seul, le journal reste ; up() est rejouable', function () {
    v401Journal();
    $migration = require database_path(V401_FICHIER);

    $migration->down();
    expect(v401Index())->toBeNull()->and(DB::table('espace_apporteur_journal')->count())->toBe(1);

    $migration->up();
    $migration->up();
    expect(v401Index())->not->toBeNull()->and(DB::table('espace_apporteur_journal')->count())->toBe(1);
});
