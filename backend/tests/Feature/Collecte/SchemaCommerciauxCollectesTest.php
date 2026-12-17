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
    $droits = ['commerciaux_collectes' => ['UPDATE' => true, 'DELETE' => true, 'TRUNCATE' => false], 'commerciaux_collectes_sources' => ['INSERT' => true, 'UPDATE' => false, 'DELETE' => false, 'TRUNCATE' => false],
        'commerciaux_collectes_historique' => ['INSERT' => true, 'UPDATE' => false, 'DELETE' => false, 'TRUNCATE' => false]];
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
    $code = preg_replace('#/\*.*?\*/#s', '', (string) file_get_contents(database_path('migrations/2026_12_16_000200_commerciaux_collectes.php')));
    expect($code)->not->toMatch('/\bDROP\s+(TABLE|COLUMN|SCHEMA|INDEX|CONSTRAINT)\b|\bDELETE\s+FROM\b|\bTRUNCATE\s+TABLE\b/i');
});

function ccoHash(string $valeur): string
{
    return hash('sha256', $valeur);
}

test('8 oppose_le et efface_le : colonnes nulles par défaut, index partiel (espace, fusionnee_dans)', function () {
    $cols = collect(DB::select("SELECT column_name, is_nullable, data_type FROM information_schema.columns WHERE table_name = 'commerciaux_collectes' AND column_name IN ('oppose_le','efface_le')"))->keyBy('column_name');
    foreach (['oppose_le', 'efface_le'] as $nom) {
        expect($cols[$nom]->is_nullable ?? null)->toBe('YES', $nom)->and($cols[$nom]->data_type ?? null)->toBe('timestamp with time zone', $nom);
    }
    $def = (string) (DB::selectOne("SELECT indexdef FROM pg_indexes WHERE tablename = 'commerciaux_collectes' AND indexname = 'commerciaux_collectes_fusionnee_dans'")->indexdef ?? '');
    expect($def)->toContain('(workspace_id, fusionnee_dans)')->and($def)->toContain('WHERE (fusionnee_dans IS NOT NULL)');
});

test('9 opposition : la fiche reste à l écart avec ses données, l opposition ne se retire pas, rien n est effacé', function () {
    foreach (CCO_MODES as $mode) {
        [$ws, $site] = ccoEspaceSite();
        $c = ccoCommercial($ws, $site, ['nom' => 'Agent Fictif', 'telephone' => '+33100000010', 'code_postal' => '75001']);
        DB::table('commerciaux_collectes')->insert($c);
        expect(ccoCode($mode, $ws, function () use ($c) {
            DB::table('commerciaux_collectes')->where('id', $c['id'])->update(['oppose_le' => now()]);
            $l = DB::table('commerciaux_collectes')->where('id', $c['id'])->first();
            expect($l->nom)->toBe('Agent Fictif')->and($l->telephone)->toBe('+33100000010')->and($l->url)->toBe($c['url'])->and($l->oppose_le)->not->toBeNull();
        }))->toBeNull("{$mode} opposition posée, données gardées");
        DB::table('commerciaux_collectes')->where('id', $c['id'])->update(['oppose_le' => now()]);
        expect(ccoCode($mode, $ws, fn () => DB::table('commerciaux_collectes')->where('id', $c['id'])->update(['oppose_le' => null])))->toBe('P0001', "{$mode} opposition non retirable")
            ->and(ccoCode($mode, $ws, fn () => DB::table('commerciaux_collectes')->where('id', $c['id'])->delete()))->toBe('P0001', "{$mode} jamais supprimée");
    }
});

test('10 registre d opposition : empreintes sha256 (téléphone, url), non effaçable, consultable avant insertion, isolé par espace', function () {
    [$ws, $site] = ccoEspaceSite();
    [$autre] = ccoEspaceSite();
    $c = ccoCommercial($ws, $site, ['telephone' => '+33100000020']);
    DB::table('commerciaux_collectes')->insert($c);
    $consulter = fn (string $espace, ?string $tel, ?string $url) => (bool) DB::selectOne('SELECT commerciaux_collectes_opposee(?::uuid, ?, ?) AS o', [$espace, $tel, $url])->o;
    expect($consulter($ws, '+33100000020', $c['url']))->toBeFalse();

    DB::table('commerciaux_collectes')->where('id', $c['id'])->update(['oppose_le' => now()]);
    $lignes = DB::table('commerciaux_collectes_oppositions')->where('workspace_id', $ws)->get()->pluck('empreinte', 'nature');
    expect($lignes['telephone'] ?? null)->toBe(ccoHash('+33100000020'))->and($lignes['url'] ?? null)->toBe(ccoHash($c['url']));
    expect($consulter($ws, '+33100000020', null))->toBeTrue()->and($consulter($ws, null, $c['url']))->toBeTrue()
        ->and($consulter($ws, '+33100000021', 'https://exemple.test/autre'))->toBeFalse()
        ->and($consulter($autre, '+33100000020', $c['url']))->toBeFalse();

    foreach (CCO_MODES as $mode) {
        $id = DB::table('commerciaux_collectes_oppositions')->where('workspace_id', $ws)->value('id');
        expect(ccoCode($mode, $ws, fn () => DB::table('commerciaux_collectes_oppositions')->where('id', $id)->update(['empreinte' => str_repeat('a', 64)])))->not->toBeNull("{$mode} update")
            ->and(ccoCode($mode, $ws, fn () => DB::table('commerciaux_collectes_oppositions')->where('id', $id)->delete()))->not->toBeNull("{$mode} delete")
            ->and(ccoCode($mode, $ws, fn () => DB::statement('TRUNCATE commerciaux_collectes_oppositions')))->not->toBeNull("{$mode} truncate");
    }
    expect(ccoCode('app', $ws, fn () => DB::table('commerciaux_collectes_oppositions')->insert(['workspace_id' => $autre, 'nature' => 'url', 'empreinte' => str_repeat('d', 64)])))->toBe('42501')
        ->and(ccoCode('app', $autre, function () {
            expect(DB::table('commerciaux_collectes_oppositions')->count())->toBe(0);
        }))->toBeNull();
});

test('11 effacement : seules les colonnes prévues se vident, l empreinte d opposition survit, rien d autre ne bouge', function () {
    foreach (CCO_MODES as $mode) {
        [$ws, $site] = ccoEspaceSite();
        $c = ccoCommercial($ws, $site, ['nom' => 'Agent Fictif', 'telephone' => '+33100000030', 'code_postal' => '75001', 'departement' => '75',
            'region' => 'Région fictive', 'region_methode' => 'code_postal', 'empreinte_page' => str_repeat('c', 64)]);
        DB::table('commerciaux_collectes')->insert($c);
        DB::table('commerciaux_collectes_sources')->insert($s = ccoSource($c));
        $vider = ['nom' => null, 'telephone' => null, 'code_postal' => null, 'region' => null, 'region_methode' => null, 'empreinte_page' => null];
        $efface = 'https://efface.invalid/' . $c['id'];

        // Sans efface_le, rien de tout cela n'est permis.
        expect(ccoCode($mode, $ws, fn () => DB::table('commerciaux_collectes')->where('id', $c['id'])->update(['nom' => null])))->toBe('P0001', "{$mode} nom sans efface_le")
            ->and(ccoCode($mode, $ws, fn () => DB::table('commerciaux_collectes')->where('id', $c['id'])->update(['url' => $efface])))->toBe('P0001', "{$mode} url sans efface_le")
            ->and(ccoCode($mode, $ws, fn () => DB::table('commerciaux_collectes')->where('id', $c['id'])->update(['oppose_le' => now()]) + DB::table('commerciaux_collectes')->where('id', $c['id'])->update(['nom' => null])))->toBe('P0001', "{$mode} opposition seule n'efface pas");
        DB::table('commerciaux_collectes')->where('id', $c['id'])->update(['oppose_le' => now()]);

        // Efface_le posé : le reste est refusé.
        foreach (['département' => ['departement' => null], 'moteur' => ['moteur' => 'navigateur'], 'absente_depuis' => ['absente_depuis' => now()], 'url libre' => ['url' => 'https://exemple.test/x'], 'url d un autre' => ['url' => 'https://efface.invalid/' . Str::uuid()]] as $nom => $plus) {
            expect(ccoCode($mode, $ws, fn () => DB::table('commerciaux_collectes')->where('id', $c['id'])->update(array_merge(['efface_le' => now()], $vider, ['url' => $efface], $plus))))->toBe('P0001', "{$mode} {$nom}");
        }

        // Efface_le posé : l'effacement prévu passe (fiche, puis source).
        expect(ccoCode($mode, $ws, function () use ($c, $vider, $efface, $s) {
            DB::table('commerciaux_collectes')->where('id', $c['id'])->update(['efface_le' => now()] + $vider + ['url' => $efface]);
            DB::table('commerciaux_collectes_sources')->where('id', $s['id'])->update(['url' => 'https://efface.invalid/' . $s['id']]);
            $l = DB::table('commerciaux_collectes')->where('id', $c['id'])->first();
            expect($l->nom)->toBeNull()->and($l->telephone)->toBeNull()->and($l->empreinte_page)->toBeNull()->and($l->url)->toBe($efface)->and($l->departement)->toBe('75');
        }))->toBeNull("{$mode} effacement prévu");
        DB::table('commerciaux_collectes')->where('id', $c['id'])->update(['efface_le' => now()] + $vider + ['url' => $efface]);
        DB::table('commerciaux_collectes_sources')->where('id', $s['id'])->update(['url' => 'https://efface.invalid/' . $s['id']]);

        // Après : efface_le figé, autres colonnes figées, source seulement vers sa valeur d'effacement, jamais de suppression.
        expect(ccoCode($mode, $ws, fn () => DB::table('commerciaux_collectes')->where('id', $c['id'])->update(['efface_le' => null])))->toBe('P0001', "{$mode} efface_le figé")
            ->and(ccoCode($mode, $ws, fn () => DB::table('commerciaux_collectes')->where('id', $c['id'])->update(['nom' => 'Nouveau'])))->toBe('P0001', "{$mode} nom réécrit")
            ->and(ccoCode($mode, $ws, fn () => DB::table('commerciaux_collectes')->where('id', $c['id'])->delete()))->toBe('P0001', "{$mode} jamais supprimée")
            ->and(ccoCode($mode, $ws, fn () => DB::table('commerciaux_collectes_sources')->where('id', $s['id'])->update(['url' => 'https://exemple.test/y'])))->not->toBeNull("{$mode} source libre");
        expect(DB::table('commerciaux_collectes_oppositions')->where('workspace_id', $ws)->where('nature', 'telephone')->value('empreinte'))->toBe(ccoHash('+33100000030'))
            ->and(DB::table('commerciaux_collectes_oppositions')->where('workspace_id', $ws)->where('nature', 'url')->value('empreinte'))->toBe(ccoHash($c['url']));
    }
});

test('12 source : l url ne se remplace que si la fiche est effacée, et seulement par sa valeur d effacement', function () {
    [$ws, $site] = ccoEspaceSite();
    $c = ccoCommercial($ws, $site);
    DB::table('commerciaux_collectes')->insert($c);
    DB::table('commerciaux_collectes_sources')->insert($s = ccoSource($c));
    expect(ccoCode('proprio', $ws, fn () => DB::table('commerciaux_collectes_sources')->where('id', $s['id'])->update(['url' => 'https://efface.invalid/' . $s['id']])))->toBe('P0001');
});

test('13 insertion refusée (CC001) si le téléphone ou l url a déjà fait l objet d une opposition, même sans fiche restante', function () {
    foreach (CCO_MODES as $mode) {
        [$ws, $site] = ccoEspaceSite();
        $c = ccoCommercial($ws, $site, ['telephone' => '+33100000040']);
        DB::table('commerciaux_collectes')->insert($c);
        $autreUrl = 'https://exemple.test/autre/' . Str::lower(Str::random(8));
        DB::table('commerciaux_collectes_sources')->insert(ccoSource($c));
        DB::table('commerciaux_collectes_sources')->insert(['url' => $autreUrl] + ccoSource($c));
        DB::table('commerciaux_collectes')->where('id', $c['id'])->update(['oppose_le' => now()]);
        // Les urls des sources de la fiche sont au registre : une fiche portant cette url est refusée.
        expect(ccoCode($mode, $ws, fn () => DB::table('commerciaux_collectes')->insert(ccoCommercial($ws, $site, ['url' => $autreUrl]))))->toBe('CC001', "{$mode} url de source opposée");

        $parTelephone = ccoCommercial($ws, $site, ['telephone' => '+33100000040']);
        $parUrl = ccoCommercial($ws, $site, ['url' => $c['url'], 'telephone' => '+33100000041']);
        $nee_opposee = ccoCommercial($ws, $site, ['telephone' => '+33100000040', 'oppose_le' => now()]);
        $autreSite = ccoCommercial($ws, $site, ['telephone' => '+33100000042']);
        expect(ccoCode($mode, $ws, fn () => DB::table('commerciaux_collectes')->insert($parTelephone)))->toBe('CC001', "{$mode} téléphone opposé")
            ->and(ccoCode($mode, $ws, fn () => DB::table('commerciaux_collectes')->insert($parUrl)))->toBe('CC001', "{$mode} url opposée")
            ->and(ccoCode($mode, $ws, fn () => DB::table('commerciaux_collectes')->insert($nee_opposee)))->toBe('CC001', "{$mode} née opposée")
            ->and(ccoCode($mode, $ws, fn () => DB::table('commerciaux_collectes')->insert($autreSite)))->toBeNull("{$mode} valeur non opposée")
            ->and(ccoCode($mode, $ws, fn () => DB::table('commerciaux_collectes')->insertOrIgnore($parTelephone)))->toBe('CC001', "{$mode} insertOrIgnore ne contourne pas");
        // Un autre espace n'est pas concerné.
        [$autre, $siteAutre] = ccoEspaceSite();
        expect(ccoCode($mode, $autre, fn () => DB::table('commerciaux_collectes')->insert(ccoCommercial($autre, $siteAutre, ['telephone' => '+33100000040']))))->toBeNull("{$mode} autre espace");
    }
});

test('14 fusion : une fiche opposée ne se fusionne ni ne se supprime que dans une survivante opposée', function () {
    foreach (CCO_MODES as $mode) {
        [$ws, $site] = ccoEspaceSite();
        $opposee = ccoCommercial($ws, $site, ['telephone' => '+33100000050']);
        $survivante = ccoCommercial($ws, $site, ['telephone' => '+33100000051']);
        $survivanteOpposee = ccoCommercial($ws, $site, ['telephone' => '+33100000052']);
        DB::table('commerciaux_collectes')->insert([$opposee, $survivante, $survivanteOpposee]);
        DB::table('commerciaux_collectes')->whereIn('id', [$opposee['id'], $survivanteOpposee['id']])->update(['oppose_le' => now()]);

        // Poser fusionnee_dans vers une survivante non opposée : refusé.
        expect(ccoCode($mode, $ws, fn () => DB::table('commerciaux_collectes')->where('id', $opposee['id'])->update(['fusionnee_dans' => $survivante['id']])))->toBe('P0001', "{$mode} fusion vers non opposée")
            ->and(ccoCode($mode, $ws, fn () => DB::table('commerciaux_collectes')->where('id', $opposee['id'])->update(['fusionnee_dans' => $survivanteOpposee['id']])))->toBeNull("{$mode} fusion vers opposée");

        // Suppression : même règle, la survivante doit être opposée (sources recopiées dans les deux cas).
        // (Depuis le refus CC001 d'une url déjà au registre sur une fiche non opposée, la source recopiée sur la survivante non opposée se pose garde coupée : montage seulement.)
        DB::statement('ALTER TABLE commerciaux_collectes_sources DISABLE TRIGGER commerciaux_collectes_sources_garde_ligne');
        foreach ([$survivante, $survivanteOpposee] as $s) {
            DB::table('commerciaux_collectes_sources')->insertOrIgnore(ccoSource($opposee, $s['id']));
        }
        DB::statement('ALTER TABLE commerciaux_collectes_sources ENABLE TRIGGER commerciaux_collectes_sources_garde_ligne');
        DB::statement('ALTER TABLE commerciaux_collectes DISABLE TRIGGER commerciaux_collectes_garde_ligne');
        DB::table('commerciaux_collectes')->where('id', $opposee['id'])->update(['fusionnee_dans' => $survivante['id']]);
        DB::statement('ALTER TABLE commerciaux_collectes ENABLE TRIGGER commerciaux_collectes_garde_ligne');
        expect(ccoCode($mode, $ws, fn () => DB::table('commerciaux_collectes')->where('id', $opposee['id'])->delete()))->toBe('P0001', "{$mode} suppression vers non opposée");

        // Une fiche non opposée garde la fusion normale, même vers une survivante opposée.
        $doublon = ccoCommercial($ws, $site, ['telephone' => '+33100000053']);
        DB::table('commerciaux_collectes')->insert($doublon);
        expect(ccoCode($mode, $ws, fn () => DB::table('commerciaux_collectes')->where('id', $doublon['id'])->update(['fusionnee_dans' => $survivante['id']])))->toBeNull("{$mode} fusion ordinaire");
    }
});

test('15 effacement sans opposition préalable : les empreintes (téléphone, url, sources) entrent au registre et bloquent la recollecte', function () {
    foreach (CCO_MODES as $mode) {
        [$ws, $site] = ccoEspaceSite();
        $c = ccoCommercial($ws, $site, ['nom' => 'Agent Fictif', 'telephone' => '+33100000060']);
        DB::table('commerciaux_collectes')->insert($c);
        $src = ccoSource($c);
        DB::table('commerciaux_collectes_sources')->insert($src);
        $autreSource = ['id' => (string) Str::uuid(), 'url' => 'https://exemple.test/autre-page/' . Str::lower(Str::random(6))] + $src;
        DB::table('commerciaux_collectes_sources')->insert($autreSource);
        expect(DB::table('commerciaux_collectes_oppositions')->where('workspace_id', $ws)->count())->toBe(0);

        $efface = 'https://efface.invalid/' . $c['id'];
        DB::table('commerciaux_collectes')->where('id', $c['id'])->update(['efface_le' => now(), 'nom' => null, 'telephone' => null, 'url' => $efface]);
        DB::table('commerciaux_collectes_sources')->where('id', $src['id'])->update(['url' => 'https://efface.invalid/' . $src['id']]);
        DB::table('commerciaux_collectes_sources')->where('id', $autreSource['id'])->update(['url' => 'https://efface.invalid/' . $autreSource['id']]);

        $empreintes = DB::table('commerciaux_collectes_oppositions')->where('workspace_id', $ws)->pluck('empreinte', 'empreinte')->all();
        expect($empreintes)->toHaveKey(ccoHash('+33100000060'))->toHaveKey(ccoHash($c['url']))->toHaveKey(ccoHash($autreSource['url']))
            ->and(DB::table('commerciaux_collectes')->where('id', $c['id'])->value('oppose_le'))->toBeNull();
        // Recollecte du même numéro ou de la même page : refusée.
        expect(ccoCode($mode, $ws, fn () => DB::table('commerciaux_collectes')->insert(ccoCommercial($ws, $site, ['telephone' => '+33100000060']))))->toBe('CC001', "{$mode} recollecte par téléphone")
            ->and(ccoCode($mode, $ws, fn () => DB::table('commerciaux_collectes')->insert(ccoCommercial($ws, $site, ['url' => $c['url']]))))->toBe('CC001', "{$mode} recollecte par url");
    }
});

test('16 mise à jour normale d une fiche non opposée (téléphone, empreinte, région) ; téléphone déjà au registre refusé CC001', function () {
    foreach (CCO_MODES as $mode) {
        [$ws, $site] = ccoEspaceSite();
        $c = ccoCommercial($ws, $site, ['nom' => 'Agent Fictif']);
        DB::table('commerciaux_collectes')->insert($c);
        $autre = ccoCommercial($ws, $site, ['telephone' => '+33100000060']);
        DB::table('commerciaux_collectes')->insert($autre);
        DB::table('commerciaux_collectes')->where('id', $autre['id'])->update(['oppose_le' => now()]);

        expect(ccoCode($mode, $ws, function () use ($c) {
            DB::table('commerciaux_collectes')->where('id', $c['id'])->update(['telephone' => '+33100000061', 'empreinte_page' => str_repeat('a', 64), 'region' => 'Bretagne', 'region_methode' => 'manuelle']);
            DB::table('commerciaux_collectes')->where('id', $c['id'])->update(['region' => 'Normandie']);
            expect(DB::table('commerciaux_collectes')->where('id', $c['id'])->value('region'))->toBe('Normandie');
        }))->toBeNull("{$mode} mise à jour normale")
            ->and(ccoCode($mode, $ws, fn () => DB::table('commerciaux_collectes')->where('id', $c['id'])->update(['telephone' => '+33100000060'])))->toBe('CC001', "{$mode} téléphone au registre")
            ->and(ccoCode($mode, $ws, fn () => DB::table('commerciaux_collectes')->where('id', $c['id'])->update(['url' => 'https://exemple.test/x'])))->toBe('P0001', "{$mode} url figée");
    }
});

test('17 mise à jour normale : une valeur connue ne repasse jamais à NULL (nom, téléphone, code postal, région, empreinte)', function () {
    foreach (CCO_MODES as $mode) {
        [$ws, $site] = ccoEspaceSite();
        $c = ccoCommercial($ws, $site, ['nom' => 'Agent Fictif', 'telephone' => '+33100000070', 'code_postal' => '75001', 'region' => 'Région fictive', 'region_methode' => 'page', 'empreinte_page' => str_repeat('e', 64)]);
        DB::table('commerciaux_collectes')->insert($c);
        foreach (['nom' => ['nom' => null], 'téléphone' => ['telephone' => null], 'code postal' => ['code_postal' => null],
            'région' => ['region' => null, 'region_methode' => null], 'empreinte' => ['empreinte_page' => null]] as $nom => $plus) {
            expect(ccoCode($mode, $ws, fn () => DB::table('commerciaux_collectes')->where('id', $c['id'])->update($plus)))->toBe('P0001', "{$mode} {$nom} vers NULL");
        }
        // Remplacer par une autre valeur, ou renseigner une colonne vide, reste permis.
        expect(ccoCode($mode, $ws, fn () => DB::table('commerciaux_collectes')->where('id', $c['id'])->update(['nom' => 'Autre Nom', 'departement' => '75'])))->toBeNull("{$mode} remplacement");
        $l = DB::table('commerciaux_collectes')->where('id', $c['id'])->first();
        expect($l->nom)->toBe('Agent Fictif')->and($l->telephone)->toBe('+33100000070');
    }
});

test('18 fusion : le doublon porteur d un téléphone ou d une valeur différente n est pas supprimé (il reste, marqué fusionné)', function () {
    foreach (CCO_MODES as $mode) {
        foreach (['téléphone' => ['telephone' => '+33100000080'], 'nom différent' => ['nom' => 'Doublon'], 'code postal différent' => ['code_postal' => '69001'],
            'région différente' => ['region' => 'Autre', 'region_methode' => 'page']] as $nom => $plus) {
            [$ws, $site] = ccoEspaceSite();
            $garde = ccoCommercial($ws, $site, ['nom' => 'Survivante', 'code_postal' => '75001', 'region' => 'Région fictive', 'region_methode' => 'page']);
            $doublon = ccoCommercial($ws, $site, $plus);
            DB::table('commerciaux_collectes')->insert($garde);
            DB::table('commerciaux_collectes')->insert($doublon);
            DB::table('commerciaux_collectes_sources')->insert([ccoSource($garde), ccoSource($doublon, $garde['id'])]);
            DB::table('commerciaux_collectes')->where('id', $doublon['id'])->update(['fusionnee_dans' => $garde['id']]);
            expect(ccoCode($mode, $ws, fn () => DB::table('commerciaux_collectes')->where('id', $doublon['id'])->delete()))->toBe('P0001', "{$mode} {$nom}");
            expect(DB::table('commerciaux_collectes')->where('id', $doublon['id'])->count())->toBe(1);
        }
        // Mêmes valeurs que la survivante : la fusion passe.
        [$ws, $site] = ccoEspaceSite();
        $commun = ['nom' => 'Même Nom', 'code_postal' => '75001', 'region' => 'Région fictive', 'region_methode' => 'page'];
        $garde = ccoCommercial($ws, $site, $commun);
        $doublon = ccoCommercial($ws, $site, $commun);
        DB::table('commerciaux_collectes')->insert($garde);
        DB::table('commerciaux_collectes')->insert($doublon);
        DB::table('commerciaux_collectes_sources')->insert([ccoSource($garde), ccoSource($doublon, $garde['id'])]);
        DB::table('commerciaux_collectes')->where('id', $doublon['id'])->update(['fusionnee_dans' => $garde['id']]);
        expect(ccoCode($mode, $ws, function () use ($doublon) {
            expect(DB::table('commerciaux_collectes')->where('id', $doublon['id'])->delete())->toBe(1);
        }))->toBeNull("{$mode} valeurs identiques");
    }
});

test('19 sources : INSERT refusé si la fiche est effacée ; si elle est opposée, l url entre au registre', function () {
    foreach (CCO_MODES as $mode) {
        [$ws, $site] = ccoEspaceSite();
        $opposee = ccoCommercial($ws, $site);
        $effacee = ccoCommercial($ws, $site);
        DB::table('commerciaux_collectes')->insert([$opposee, $effacee]);
        DB::table('commerciaux_collectes')->where('id', $opposee['id'])->update(['oppose_le' => now()]);
        DB::table('commerciaux_collectes')->where('id', $effacee['id'])->update(['efface_le' => now(), 'url' => 'https://efface.invalid/' . $effacee['id']]);
        $nouvelle = 'https://exemple.test/nouvelle/' . Str::lower(Str::random(8));
        expect(ccoCode($mode, $ws, fn () => DB::table('commerciaux_collectes_sources')->insert(['url' => $nouvelle] + ccoSource($effacee))))->toBe('P0001', "{$mode} fiche effacée")
            ->and(ccoCode($mode, $ws, function () use ($ws, $opposee, $nouvelle) {
                DB::table('commerciaux_collectes_sources')->insert(['url' => $nouvelle] + ccoSource($opposee));
                expect(DB::table('commerciaux_collectes_oppositions')->where('workspace_id', $ws)->where('nature', 'url')->where('empreinte', ccoHash($nouvelle))->count())->toBe(1);
            }))->toBeNull("{$mode} fiche opposée");
    }
});

test('20 historique des valeurs remplacées : ajout seul, vidé par l effacement décidé, rattaché à la survivante par la fusion', function () {
    foreach (CCO_MODES as $mode) {
        [$ws, $site] = ccoEspaceSite();
        $c = ccoCommercial($ws, $site, ['nom' => 'Ancien Nom', 'telephone' => '+33100000090']);
        DB::table('commerciaux_collectes')->insert($c);
        expect(ccoCode($mode, $ws, function () use ($c) {
            DB::table('commerciaux_collectes')->where('id', $c['id'])->update(['nom' => 'Nouveau Nom', 'telephone' => '+33100000091']);
            $h = DB::table('commerciaux_collectes_historique')->where('commercial_id', $c['id'])->pluck('valeur', 'champ')->all();
            expect($h)->toBe(['telephone' => '+33100000090', 'nom' => 'Ancien Nom']);
        }))->toBeNull("{$mode} valeurs gardées");
        DB::table('commerciaux_collectes')->where('id', $c['id'])->update(['nom' => 'Nouveau Nom', 'telephone' => '+33100000091']);
        $id = DB::table('commerciaux_collectes_historique')->where('commercial_id', $c['id'])->value('id');
        expect(ccoCode($mode, $ws, fn () => DB::table('commerciaux_collectes_historique')->where('id', $id)->update(['valeur' => 'x'])))->not->toBeNull("{$mode} update direct")
            ->and(ccoCode($mode, $ws, fn () => DB::table('commerciaux_collectes_historique')->where('id', $id)->update(['valeur' => null])))->not->toBeNull("{$mode} vidage direct")
            ->and(ccoCode($mode, $ws, fn () => DB::table('commerciaux_collectes_historique')->where('id', $id)->delete()))->not->toBeNull("{$mode} delete direct")
            ->and(ccoCode($mode, $ws, fn () => DB::statement('TRUNCATE commerciaux_collectes_historique')))->not->toBeNull("{$mode} truncate");

        // Un seul remplacement de la même valeur ne crée rien ; un champ non remplacé non plus.
        $avant = DB::table('commerciaux_collectes_historique')->where('commercial_id', $c['id'])->count();
        DB::table('commerciaux_collectes')->where('id', $c['id'])->update(['code_postal' => '75001']);
        expect(DB::table('commerciaux_collectes_historique')->where('commercial_id', $c['id'])->count())->toBe($avant);

        // Effacement décidé : valeurs vidées, lignes gardées, ancien téléphone au registre.
        $efface = 'https://efface.invalid/' . $c['id'];
        DB::table('commerciaux_collectes')->where('id', $c['id'])->update(['efface_le' => now(), 'nom' => null, 'telephone' => null, 'url' => $efface]);
        expect(DB::table('commerciaux_collectes_historique')->where('commercial_id', $c['id'])->count())->toBe($avant)
            ->and(DB::table('commerciaux_collectes_historique')->where('commercial_id', $c['id'])->whereNotNull('valeur')->count())->toBe(0)
            ->and(DB::table('commerciaux_collectes_oppositions')->where('workspace_id', $ws)->where('nature', 'telephone')->pluck('empreinte')->all())
            ->toContain(ccoHash('+33100000090'), ccoHash('+33100000091'));
    }
});

test('20b historique : la fusion rattache les lignes du doublon à la survivante, sans rien perdre', function () {
    foreach (CCO_MODES as $mode) {
        [$ws, $site] = ccoEspaceSite();
        $garde = ccoCommercial($ws, $site);
        $doublon = ccoCommercial($ws, $site, ['nom' => 'Ancien']);
        DB::table('commerciaux_collectes')->insert($garde);
        DB::table('commerciaux_collectes')->insert($doublon);
        DB::table('commerciaux_collectes')->where('id', $doublon['id'])->update(['nom' => 'Remplaçant']);
        DB::table('commerciaux_collectes')->where('id', $garde['id'])->update(['nom' => 'Remplaçant']);
        DB::table('commerciaux_collectes_sources')->insert([ccoSource($garde), ccoSource($doublon, $garde['id'])]);
        DB::table('commerciaux_collectes')->where('id', $doublon['id'])->update(['fusionnee_dans' => $garde['id']]);
        expect(ccoCode($mode, $ws, function () use ($doublon, $garde) {
            expect(DB::table('commerciaux_collectes')->where('id', $doublon['id'])->delete())->toBe(1)
                ->and(DB::table('commerciaux_collectes_historique')->where('commercial_id', $garde['id'])->value('valeur'))->toBe('Ancien')
                ->and(DB::table('commerciaux_collectes_historique')->where('commercial_id', $doublon['id'])->count())->toBe(0);
        }))->toBeNull("{$mode} fusion");
    }
});

test('21 RLS : l historique est isolé par espace', function () {
    [$wsA, $siteA] = ccoEspaceSite();
    [$wsB] = ccoEspaceSite();
    $c = ccoCommercial($wsA, $siteA, ['nom' => 'Ancien']);
    DB::table('commerciaux_collectes')->insert($c);
    DB::table('commerciaux_collectes')->where('id', $c['id'])->update(['nom' => 'Nouveau']);
    expect(ccoCode('app', $wsB, function () {
        expect(DB::table('commerciaux_collectes_historique')->count())->toBe(0);
    }))->toBeNull()
        ->and(ccoCode('app', $wsB, fn () => DB::table('commerciaux_collectes_historique')->insert(['workspace_id' => $wsA, 'commercial_id' => $c['id'], 'champ' => 'nom', 'valeur' => 'x'])))->toBe('42501');
});

test('22 fusion : le doublon porteur d un département ou d une méthode de région différents n est pas supprimé', function () {
    foreach (CCO_MODES as $mode) {
        foreach (['département différent' => ['departement' => '69'], 'méthode de région différente' => ['region' => 'Région fictive', 'region_methode' => 'manuelle']] as $nom => $plus) {
            [$ws, $site] = ccoEspaceSite();
            $garde = ccoCommercial($ws, $site, ['departement' => '75', 'region' => 'Région fictive', 'region_methode' => 'page']);
            $doublon = ccoCommercial($ws, $site, $plus);
            DB::table('commerciaux_collectes')->insert($garde);
            DB::table('commerciaux_collectes')->insert($doublon);
            DB::table('commerciaux_collectes_sources')->insert([ccoSource($garde), ccoSource($doublon, $garde['id'])]);
            DB::table('commerciaux_collectes')->where('id', $doublon['id'])->update(['fusionnee_dans' => $garde['id']]);
            expect(ccoCode($mode, $ws, fn () => DB::table('commerciaux_collectes')->where('id', $doublon['id'])->delete()))->toBe('P0001', "{$mode} {$nom}");
            expect(DB::table('commerciaux_collectes')->where('id', $doublon['id'])->count())->toBe(1);
        }
    }
});

test('23 source ajoutée sur une fiche non opposée : url déjà au registre refusée (CC001), url libre acceptée', function () {
    foreach (CCO_MODES as $mode) {
        [$ws, $site] = ccoEspaceSite();
        $opposee = ccoCommercial($ws, $site);
        $normale = ccoCommercial($ws, $site);
        DB::table('commerciaux_collectes')->insert($opposee);
        DB::table('commerciaux_collectes')->insert($normale);
        DB::table('commerciaux_collectes')->where('id', $opposee['id'])->update(['oppose_le' => now()]);
        $libre = 'https://exemple.test/libre/' . Str::lower(Str::random(8));
        expect(ccoCode($mode, $ws, fn () => DB::table('commerciaux_collectes_sources')->insert(['url' => $opposee['url']] + ccoSource($normale))))->toBe('CC001', "{$mode} url au registre")
            ->and(ccoCode($mode, $ws, fn () => DB::table('commerciaux_collectes_sources')->insert(['url' => $libre] + ccoSource($normale))))->toBeNull("{$mode} url libre");
    }
});

test('24 historique : code postal, département et région remplacés sont gardés ; vidés par l effacement décidé', function () {
    foreach (CCO_MODES as $mode) {
        [$ws, $site] = ccoEspaceSite();
        $c = ccoCommercial($ws, $site, ['code_postal' => '75001', 'departement' => '75', 'region' => 'Ancienne région', 'region_methode' => 'page']);
        DB::table('commerciaux_collectes')->insert($c);
        expect(ccoCode($mode, $ws, function () use ($c) {
            DB::table('commerciaux_collectes')->where('id', $c['id'])->update(['code_postal' => '69001', 'departement' => '69', 'region' => 'Nouvelle région']);
            expect(DB::table('commerciaux_collectes_historique')->where('commercial_id', $c['id'])->pluck('valeur', 'champ')->all())
                ->toBe(['code_postal' => '75001', 'departement' => '75', 'region' => 'Ancienne région']);
        }))->toBeNull("{$mode} valeurs gardées");
        DB::table('commerciaux_collectes')->where('id', $c['id'])->update(['code_postal' => '69001', 'departement' => '69', 'region' => 'Nouvelle région']);
        // Répéter la même valeur n'historise rien.
        $avant = DB::table('commerciaux_collectes_historique')->where('commercial_id', $c['id'])->count();
        DB::table('commerciaux_collectes')->where('id', $c['id'])->update(['code_postal' => '69001']);
        expect(DB::table('commerciaux_collectes_historique')->where('commercial_id', $c['id'])->count())->toBe($avant);
        DB::table('commerciaux_collectes')->where('id', $c['id'])->update(['efface_le' => now(), 'code_postal' => null, 'region' => null, 'region_methode' => null, 'url' => 'https://efface.invalid/' . $c['id']]);
        expect(DB::table('commerciaux_collectes_historique')->where('commercial_id', $c['id'])->count())->toBe($avant)
            ->and(DB::table('commerciaux_collectes_historique')->where('commercial_id', $c['id'])->whereNotNull('valeur')->count())->toBe(0);
    }
});

test('25 fiche opposée : le département est figé comme le reste des données', function () {
    foreach (CCO_MODES as $mode) {
        [$ws, $site] = ccoEspaceSite();
        $c = ccoCommercial($ws, $site, ['departement' => '75']);
        DB::table('commerciaux_collectes')->insert($c);
        DB::table('commerciaux_collectes')->where('id', $c['id'])->update(['oppose_le' => now()]);
        expect(ccoCode($mode, $ws, fn () => DB::table('commerciaux_collectes')->where('id', $c['id'])->update(['departement' => '69'])))->toBe('P0001', $mode);
    }
});

test('26 fusion dans une survivante opposée : les anciens téléphones de l historique rattaché entrent au registre', function () {
    foreach (CCO_MODES as $mode) {
        [$ws, $site] = ccoEspaceSite();
        $garde = ccoCommercial($ws, $site);
        $doublon = ccoCommercial($ws, $site, ['telephone' => '+33100000095']);
        DB::table('commerciaux_collectes')->insert($garde);
        DB::table('commerciaux_collectes')->insert($doublon);
        DB::table('commerciaux_collectes')->where('id', $doublon['id'])->update(['telephone' => '+33100000096']); // +33100000095 va à l'historique
        // Le doublon porte encore un téléphone : on le retire par montage (garde coupée) pour que la fusion soit permise.
        DB::statement('ALTER TABLE commerciaux_collectes DISABLE TRIGGER commerciaux_collectes_garde_ligne');
        DB::table('commerciaux_collectes')->where('id', $doublon['id'])->update(['telephone' => null]);
        DB::statement('ALTER TABLE commerciaux_collectes ENABLE TRIGGER commerciaux_collectes_garde_ligne');
        DB::table('commerciaux_collectes')->where('id', $garde['id'])->update(['oppose_le' => now()]);
        DB::table('commerciaux_collectes_sources')->insert([ccoSource($garde), ccoSource($doublon, $garde['id'])]);
        DB::table('commerciaux_collectes')->where('id', $doublon['id'])->update(['fusionnee_dans' => $garde['id']]);
        expect(ccoCode($mode, $ws, function () use ($ws, $doublon) {
            expect(DB::table('commerciaux_collectes')->where('id', $doublon['id'])->delete())->toBe(1)
                ->and(DB::table('commerciaux_collectes_oppositions')->where('workspace_id', $ws)->where('nature', 'telephone')->pluck('empreinte')->all())
                ->toContain(ccoHash('+33100000095'));
        }))->toBeNull("{$mode} fusion dans opposée");
    }
});

test('27 opposition et changement de téléphone dans le même UPDATE : refusé (P0001), le nouveau numéro ne peut pas échapper au registre', function () {
    foreach (CCO_MODES as $mode) {
        [$ws, $site] = ccoEspaceSite();
        $c = ccoCommercial($ws, $site, ['telephone' => '+33100000110']);
        DB::table('commerciaux_collectes')->insert($c);
        expect(ccoCode($mode, $ws, fn () => DB::table('commerciaux_collectes')->where('id', $c['id'])->update(['oppose_le' => now(), 'telephone' => '+33100000111'])))->toBe('P0001', $mode)
            ->and(DB::table('commerciaux_collectes')->where('id', $c['id'])->value('oppose_le'))->toBeNull()
            ->and(DB::table('commerciaux_collectes')->where('id', $c['id'])->value('telephone'))->toBe('+33100000110');
    }
});
