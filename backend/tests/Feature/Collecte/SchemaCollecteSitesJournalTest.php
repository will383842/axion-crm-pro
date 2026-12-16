<?php

use App\Support\WorkspaceContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
 * V1-40 — table collecte_sites_journal (journal par site des réglages). Schéma seul.
 * Les tests de sécurité sont rejoués sous le rôle applicatif ET sous le propriétaire.
 * Données fictives seulement (domaines exemple.test).
 */
uses(TestCase::class, RefreshDatabase::class);

const CSJ_MODES = ['app', 'proprio'];

function csjEspace(): string
{
    $id = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $id, 'name' => 'Csj', 'slug' => 'csj-' . substr($id, 0, 8), 'created_at' => now(), 'updated_at' => now()]);

    return $id;
}

function csjSite(string $ws): string
{
    $id = (string) Str::uuid();
    DB::table('collecte_sites')->insert(['id' => $id, 'workspace_id' => $ws, 'domaine' => 'site-' . Str::lower(Str::random(8)) . '.exemple.test']);

    return $id;
}

function csjLigne(string $ws, string $site, array $plus = []): array
{
    return $plus + ['id' => (string) Str::uuid(), 'workspace_id' => $ws, 'site_id' => $site, 'champ' => 'respect_robots',
        'avant' => 'true', 'apres' => 'false', 'par' => (string) Str::uuid(), 'decision_ref' => 'D1'];
}

/** Rend null (accepté, puis annulé) ou « SQLSTATE|message ». */
function csjCode(string $mode, string $ws, Closure $f): ?string
{
    try {
        DB::transaction(function () use ($mode, $ws, $f) {
            WorkspaceContext::set($ws);
            if ($mode === 'app') {
                DB::statement('SET LOCAL ROLE "' . str_replace('"', '""', (string) config('database.connections.pgsql_app.username')) . '"');
            }
            $f();
            throw new RuntimeException('__annule__');
        });
    } catch (QueryException $e) {
        return $e->getCode() . '|' . $e->getMessage();
    } catch (RuntimeException $e) {
        return $e->getMessage() === '__annule__' ? null : 'autre:' . $e->getMessage();
    } finally {
        WorkspaceContext::clear();
        DB::statement('RESET ROLE');
    }

    return 'inattendu';
}

function csjEtat(?string $code): ?string
{
    return $code === null ? null : explode('|', $code)[0];
}

test('1 colonnes : workspace_id, site_id, champ, avant, apres, par, decision_ref, le', function () {
    $cols = collect(DB::select("SELECT column_name, data_type, is_nullable, column_default FROM information_schema.columns WHERE table_name = 'collecte_sites_journal'"))->keyBy('column_name');
    $attendu = ['id' => 'NO', 'workspace_id' => 'NO', 'site_id' => 'NO', 'champ' => 'NO', 'avant' => 'YES', 'apres' => 'YES', 'par' => 'NO', 'decision_ref' => 'YES', 'le' => 'NO'];
    expect($cols->keys()->sort()->values()->all())->toBe(collect(array_keys($attendu))->sort()->values()->all());
    foreach ($attendu as $nom => $nul) {
        expect($cols[$nom]->is_nullable)->toBe($nul, $nom);
    }
    expect($cols['avant']->data_type)->toBe('jsonb')->and($cols['apres']->data_type)->toBe('jsonb')
        ->and($cols['par']->data_type)->toBe('uuid')
        ->and($cols['le']->column_default)->toBe('now()');
});

test('2 RLS forcée, droits SELECT et INSERT seulement, déclencheurs, index', function () {
    $app = (string) config('database.connections.pgsql_app.username');
    $r = DB::selectOne("SELECT relrowsecurity, relforcerowsecurity FROM pg_class WHERE oid = to_regclass('public.collecte_sites_journal')");
    expect((bool) $r->relrowsecurity)->toBeTrue()->and((bool) $r->relforcerowsecurity)->toBeTrue();
    foreach (['SELECT' => true, 'INSERT' => true, 'UPDATE' => false, 'DELETE' => false, 'TRUNCATE' => false] as $droit => $ok) {
        expect((bool) DB::selectOne('SELECT has_table_privilege(?, ?, ?) AS ok', [$app, 'public.collecte_sites_journal', $droit])->ok)->toBe($ok, $droit);
    }
    foreach (['collecte_sites_journal_ajout_seul', 'collecte_sites_journal_pas_de_truncate'] as $trg) {
        expect(DB::selectOne('SELECT 1 AS e FROM pg_trigger WHERE tgname = ? AND NOT tgisinternal', [$trg]))->not->toBeNull($trg);
    }
    expect(DB::selectOne("SELECT 1 AS e FROM pg_indexes WHERE indexname = 'collecte_sites_journal_par_site' AND indexdef ILIKE '%(workspace_id, site_id, le DESC)%'"))->not->toBeNull();
});

test('3 ajout légal ; valeurs refusées (23514) ; site d un autre espace refusé (23503)', function () {
    foreach (CSJ_MODES as $mode) {
        $ws = csjEspace();
        $site = csjSite($ws);
        expect(csjCode($mode, $ws, fn () => DB::table('collecte_sites_journal')->insert(csjLigne($ws, $site))))->toBeNull("{$mode} légal");
        expect(csjCode($mode, $ws, fn () => DB::table('collecte_sites_journal')->insert(csjLigne($ws, $site, ['champ' => 'nom', 'avant' => null, 'apres' => null, 'decision_ref' => null]))))->toBeNull("{$mode} vides");
        $refus = [
            ['champ' => 'actif'], ['champ' => 'domaine'], ['decision_ref' => 'decision 1'], ['decision_ref' => 'D'],
            ['apres' => json_encode(str_repeat('x', 3000))],
        ];
        foreach ($refus as $i => $plus) {
            expect(csjEtat(csjCode($mode, $ws, fn () => DB::table('collecte_sites_journal')->insert(csjLigne($ws, $site, $plus)))))->toBe('23514', "{$mode} #{$i}");
        }
        $autre = csjEspace();
        $siteAutre = csjSite($autre);
        expect(csjEtat(csjCode('proprio', $ws, fn () => DB::table('collecte_sites_journal')->insert(csjLigne($ws, $siteAutre)))))->toBe('23503');
    }
});

test('4 ajout seul : UPDATE, DELETE et TRUNCATE refusés, même au propriétaire', function () {
    foreach (CSJ_MODES as $mode) {
        $ws = csjEspace();
        $l = csjLigne($ws, csjSite($ws));
        WorkspaceContext::set($ws);
        DB::table('collecte_sites_journal')->insert($l);
        WorkspaceContext::clear();
        expect(csjCode($mode, $ws, fn () => DB::table('collecte_sites_journal')->where('id', $l['id'])->update(['apres' => 'true'])))->not->toBeNull("{$mode} UPDATE")
            ->and(csjCode($mode, $ws, fn () => DB::table('collecte_sites_journal')->where('id', $l['id'])->delete()))->not->toBeNull("{$mode} DELETE")
            ->and(csjCode($mode, $ws, fn () => DB::statement('TRUNCATE collecte_sites_journal')))->not->toBeNull("{$mode} TRUNCATE");
        if ($mode === 'proprio') {
            expect(csjCode($mode, $ws, fn () => DB::table('collecte_sites_journal')->where('id', $l['id'])->delete()))->toContain('ajout seulement');
        }
        expect(DB::table('collecte_sites_journal')->where('id', $l['id'])->value('apres'))->toBe('false');
    }
});

test('5 RLS : un espace ne lit ni n écrit le journal d un autre', function () {
    $a = csjEspace();
    $b = csjEspace();
    $siteA = csjSite($a);
    WorkspaceContext::set($a);
    DB::table('collecte_sites_journal')->insert(csjLigne($a, $siteA));
    WorkspaceContext::clear();

    $vu = null;
    csjCode('app', $b, function () use (&$vu) {
        $vu = DB::table('collecte_sites_journal')->count();
    });
    expect($vu)->toBe(0);
    expect(csjEtat(csjCode('app', $b, fn () => DB::table('collecte_sites_journal')->insert(csjLigne($a, $siteA)))))->toBe('42501');

    $vuA = null;
    csjCode('app', $a, function () use (&$vuA) {
        $vuA = DB::table('collecte_sites_journal')->count();
    });
    expect($vuA)->toBe(1);
});

test('6 la migration est additive : aucun DROP ni DELETE de données, down() inerte', function () {
    $code = preg_replace('#/\*.*?\*/#s', '', (string) file_get_contents(database_path('migrations/2026_12_16_000100_collecte_sites_journal.php')));
    expect($code)->not->toMatch('/\bDROP\s+(TABLE|COLUMN|SCHEMA|INDEX|CONSTRAINT)\b|\bDELETE\s+FROM\b|\bTRUNCATE\s+TABLE\b|\bUPDATE\s+\w+\s+SET\b/i');
    expect($code)->toMatch('/function down\(\): void\s*\{\s*\/\/ Volontairement vide\.\s*\}/');
});
