<?php

use App\Support\WorkspaceContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
 * V2-01 — tables commerciaux_collectes et commerciaux_collectes_sources. Schéma seul.
 * Les gardes sont rejouées sous le rôle applicatif ET sous le propriétaire.
 * Données fictives seulement (exemple.test, numéros fictifs).
 */
uses(TestCase::class, RefreshDatabase::class);

const CCO_MODES = ['app', 'proprio'];

/** @return array{0: string, 1: string} [espace, site] */
function ccoEspaceSite(): array
{
    $ws = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $ws, 'name' => 'Cco', 'slug' => 'cco-' . substr($ws, 0, 8), 'created_at' => now(), 'updated_at' => now()]);
    $site = (string) Str::uuid();
    DB::table('collecte_sites')->insert(['id' => $site, 'workspace_id' => $ws, 'domaine' => 'site-' . substr($site, 0, 8) . '.exemple.test']);

    return [$ws, $site];
}

function ccoCommercial(string $ws, string $site, array $plus = []): array
{
    return $plus + ['id' => (string) Str::uuid(), 'workspace_id' => $ws, 'site_id' => $site, 'url' => 'https://exemple.test/agent/' . Str::lower(Str::random(8)), 'moteur' => 'http'];
}

function ccoSource(array $c, ?string $pour = null): array
{
    return ['id' => (string) Str::uuid(), 'workspace_id' => $c['workspace_id'], 'commercial_id' => $pour ?? $c['id'], 'site_id' => $c['site_id'], 'url' => $c['url']];
}

/** Rend null (accepté, puis annulé) ou le SQLSTATE. */
function ccoCode(string $mode, string $ws, Closure $f): ?string
{
    try {
        DB::transaction(function () use ($mode, $ws, $f) {
            if ($mode === 'app') {
                WorkspaceContext::set($ws);
                DB::statement('SET LOCAL ROLE "' . str_replace('"', '""', (string) config('database.connections.pgsql_app.username')) . '"');
            }
            $f();
            throw new RuntimeException('__annule__');
        });
    } catch (QueryException $e) {
        return (string) $e->getCode();
    } catch (RuntimeException $e) {
        return $e->getMessage() === '__annule__' ? null : 'autre:' . $e->getMessage();
    }

    return 'inattendu';
}

test('1 colonnes, RLS forcée, droits, unicités et déclencheurs', function () {
    $cols = collect(DB::select("SELECT column_name, is_nullable FROM information_schema.columns WHERE table_name = 'commerciaux_collectes'"))->pluck('is_nullable', 'column_name');
    foreach (['site_id' => 'NO', 'url' => 'NO', 'telephone' => 'YES', 'code_postal' => 'YES', 'departement' => 'YES', 'region' => 'YES', 'region_methode' => 'YES',
        'moteur' => 'NO', 'clic_utilise' => 'NO', 'empreinte_page' => 'YES', 'absente_depuis' => 'YES', 'first_info_at' => 'NO', 'fusionnee_dans' => 'YES'] as $nom => $nul) {
        expect($cols[$nom] ?? null)->toBe($nul, $nom);
    }
    $app = (string) config('database.connections.pgsql_app.username');
    $droits = ['commerciaux_collectes' => ['UPDATE' => true, 'DELETE' => true, 'TRUNCATE' => false], 'commerciaux_collectes_sources' => ['INSERT' => true, 'UPDATE' => false, 'DELETE' => false, 'TRUNCATE' => false]];
    foreach ($droits as $t => $liste) {
        $r = DB::selectOne('SELECT relrowsecurity, relforcerowsecurity FROM pg_class WHERE oid = to_regclass(?)', ['public.' . $t]);
        expect((bool) $r->relrowsecurity)->toBeTrue($t)->and((bool) $r->relforcerowsecurity)->toBeTrue($t);
        foreach ($liste as $droit => $ok) {
            expect((bool) DB::selectOne('SELECT has_table_privilege(?, ?, ?) AS ok', [$app, 'public.' . $t, $droit])->ok)->toBe($ok, "{$t} {$droit}");
        }
    }
    foreach (['commerciaux_collectes_site_url', 'commerciaux_collectes_espace_telephone', 'commerciaux_collectes_site_fk', 'commerciaux_collectes_fusion_fk', 'commerciaux_collectes_sources_commercial_fk'] as $c) {
        expect(DB::selectOne('SELECT 1 AS e FROM pg_constraint WHERE conname = ?', [$c]))->not->toBeNull($c);
    }
    foreach (['commerciaux_collectes_garde_ligne', 'commerciaux_collectes_pas_de_truncate', 'commerciaux_collectes_sources_garde_ligne', 'commerciaux_collectes_sources_pas_de_truncate'] as $trg) {
        expect(DB::selectOne('SELECT 1 AS e FROM pg_trigger WHERE tgname = ? AND NOT tgisinternal', [$trg]))->not->toBeNull($trg);
    }
});

test('2 ajout légal, valeurs refusées (23514) et doublons (23505) : (site, URL) et (espace, téléphone)', function () {
    foreach (CCO_MODES as $mode) {
        [$ws, $site] = ccoEspaceSite();
        $legal = ['telephone' => '+33100000000', 'code_postal' => '75001', 'departement' => '2A', 'region' => 'Région fictive', 'region_methode' => 'code_postal',
            'clic_utilise' => true, 'empreinte_page' => str_repeat('b', 64), 'moteur' => 'navigateur'];
        expect(ccoCode($mode, $ws, fn () => DB::table('commerciaux_collectes')->insert(ccoCommercial($ws, $site, $legal))))->toBeNull("{$mode} légal");
        $mauvaises = ['url' => ['url' => 'ftp://exemple.test/a'], 'téléphone' => ['telephone' => '0100000000'], 'code postal' => ['code_postal' => '7500'],
            'département' => ['departement' => '20'], 'méthode' => ['region' => 'R', 'region_methode' => 'devinette'], 'région sans méthode' => ['region' => 'R'],
            'méthode sans région' => ['region_methode' => 'page'], 'moteur' => ['moteur' => 'curl'], 'empreinte' => ['empreinte_page' => 'XYZ']];
        foreach ($mauvaises as $nom => $plus) {
            expect(ccoCode($mode, $ws, fn () => DB::table('commerciaux_collectes')->insert(ccoCommercial($ws, $site, $plus))))->toBe('23514', "{$mode} {$nom}");
        }
        $c = ccoCommercial($ws, $site, ['telephone' => '+33100000001']);
        DB::table('commerciaux_collectes')->insert($c);
        expect(ccoCode($mode, $ws, fn () => DB::table('commerciaux_collectes')->insert(ccoCommercial($ws, $site, ['url' => $c['url']]))))->toBe('23505', "{$mode} même page")
            ->and(ccoCode($mode, $ws, fn () => DB::table('commerciaux_collectes')->insert(ccoCommercial($ws, $site, ['telephone' => '+33100000001']))))->toBe('23505', "{$mode} même téléphone");
    }
});

test('3 défauts : clic non utilisé, first_info_at posé et figé', function () {
    [$ws, $site] = ccoEspaceSite();
    $c = ccoCommercial($ws, $site);
    DB::table('commerciaux_collectes')->insert($c);
    $l = DB::table('commerciaux_collectes')->where('id', $c['id'])->first();
    expect((bool) $l->clic_utilise)->toBeFalse()->and($l->first_info_at)->not->toBeNull()->and($l->absente_depuis)->toBeNull();
    foreach (CCO_MODES as $mode) {
        expect(ccoCode($mode, $ws, fn () => DB::table('commerciaux_collectes')->where('id', $c['id'])->update(['absente_depuis' => now()])))->toBeNull("{$mode} absente");
        expect(ccoCode($mode, $ws, fn () => DB::table('commerciaux_collectes')->where('id', $c['id'])->update(['first_info_at' => now()->subYear()])))->toBe('P0001', "{$mode} figé");
    }
});

test('4 aucune suppression hors fusion de doublons, sources en ajout seul', function () {
    foreach (CCO_MODES as $mode) {
        [$ws, $site] = ccoEspaceSite();
        $c = ccoCommercial($ws, $site);
        DB::table('commerciaux_collectes')->insert($c);
        DB::table('commerciaux_collectes_sources')->insert($s = ccoSource($c));
        expect(ccoCode($mode, $ws, fn () => DB::table('commerciaux_collectes')->where('id', $c['id'])->delete()))->toBe('P0001', "{$mode} suppression simple")
            ->and(ccoCode($mode, $ws, fn () => DB::table('commerciaux_collectes_sources')->where('id', $s['id'])->update(['url' => 'https://exemple.test/x'])))->not->toBeNull("{$mode} source modifiée")
            ->and(ccoCode($mode, $ws, fn () => DB::table('commerciaux_collectes_sources')->where('id', $s['id'])->delete()))->not->toBeNull("{$mode} source supprimée");
    }
    [$ws] = ccoEspaceSite();
    foreach (['commerciaux_collectes', 'commerciaux_collectes_sources'] as $t) {
        expect(ccoCode('proprio', $ws, fn () => DB::statement("TRUNCATE {$t} CASCADE")))->toBe('P0001', "{$t} truncate");
    }
});

test('4b une source ne se supprime pas tant que sa ligne mère existe, même marquée fusionnée', function () {
    foreach (CCO_MODES as $mode) {
        [$ws, $site] = ccoEspaceSite();
        $garde = ccoCommercial($ws, $site);
        $doublon = ccoCommercial($ws, $site);
        DB::table('commerciaux_collectes')->insert([$garde, $doublon]);
        DB::table('commerciaux_collectes_sources')->insert([ccoSource($garde), $s = ccoSource($doublon)]);
        DB::table('commerciaux_collectes')->where('id', $doublon['id'])->update(['fusionnee_dans' => $garde['id']]);
        expect(ccoCode($mode, $ws, fn () => DB::table('commerciaux_collectes_sources')->where('id', $s['id'])->delete()))->not->toBeNull("{$mode} source d'un doublon marqué fusionné");
        expect(ccoCode('proprio', $ws, fn () => DB::table('commerciaux_collectes_sources')->where('id', $s['id'])->delete()))->toBe('P0001');
    }
});

test('5 fusion de doublons : refusée tant que la survivante ne porte pas tout, puis acceptée (sources en cascade)', function () {
    foreach (CCO_MODES as $mode) {
        [$ws, $site] = ccoEspaceSite();
        $garde = ccoCommercial($ws, $site);
        $doublon = ccoCommercial($ws, $site);
        DB::table('commerciaux_collectes')->insert([$garde, $doublon]);
        $autre = ['site_id' => $site, 'url' => 'https://exemple.test/annuaire/' . Str::lower(Str::random(6))] + $doublon;
        DB::table('commerciaux_collectes_sources')->insert([ccoSource($garde), ccoSource($doublon), ccoSource($autre)]);
        DB::table('commerciaux_collectes')->where('id', $doublon['id'])->update(['fusionnee_dans' => $garde['id']]);
        $supprimer = fn () => DB::table('commerciaux_collectes')->where('id', $doublon['id'])->delete();
        expect(ccoCode($mode, $ws, $supprimer))->toBe('P0001', "{$mode} rien recopié");
        DB::table('commerciaux_collectes_sources')->insert(ccoSource($doublon, $garde['id']));
        expect(ccoCode($mode, $ws, $supprimer))->toBe('P0001', "{$mode} une source manque");
        DB::table('commerciaux_collectes_sources')->insert(ccoSource($autre, $garde['id']));
        expect(ccoCode($mode, $ws, function () use ($supprimer, $doublon) {
            expect($supprimer())->toBe(1)->and(DB::table('commerciaux_collectes_sources')->where('commercial_id', $doublon['id'])->count())->toBe(0);
        }))->toBeNull("{$mode} fusion complète");
    }
});

test('6 RLS : un espace ne voit ni n écrit les commerciaux d un autre', function () {
    [$wsA, $siteA] = ccoEspaceSite();
    [$wsB] = ccoEspaceSite();
    DB::table('commerciaux_collectes')->insert($c = ccoCommercial($wsA, $siteA));
    expect(ccoCode('app', $wsB, function () {
        expect(DB::table('commerciaux_collectes')->count())->toBe(0);
    }))->toBeNull()
        ->and(ccoCode('app', $wsB, fn () => DB::table('commerciaux_collectes')->insert(ccoCommercial($wsA, $siteA))))->toBe('42501')
        ->and(ccoCode('app', $wsB, fn () => DB::table('commerciaux_collectes_sources')->insert(ccoSource($c))))->toBe('42501');
});

test('7 la migration est additive : aucun DROP ni DELETE de données, down() inerte', function () {
    $code = preg_replace('#/\*.*?\*/#s', '', (string) file_get_contents(database_path('migrations/2026_12_16_000100_commerciaux_collectes.php')));
    expect($code)->not->toMatch('/\bDROP\s+(TABLE|COLUMN|SCHEMA|INDEX|CONSTRAINT)\b|\bDELETE\s+FROM\b|\bTRUNCATE\s+TABLE\b/i');
});
