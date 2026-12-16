<?php

use App\Support\WorkspaceContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
 * V1-35 — tables collecte_sites et collecte_recettes. Schéma seul.
 * Les tests de sécurité sont rejoués sous le rôle applicatif ET sous le propriétaire.
 * Données fictives seulement (domaines exemple.test).
 */
uses(TestCase::class, RefreshDatabase::class);

// Ne pas laisser un espace de travail posé aux tests suivants (ordre aléatoire).
afterEach(fn () => WorkspaceContext::clear());

const CSR_MODES = ['app', 'proprio'];

function csrEspace(): string
{
    $id = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $id, 'name' => 'Csr', 'slug' => 'csr-' . substr($id, 0, 8), 'created_at' => now(), 'updated_at' => now()]);

    return $id;
}

function csrSite(string $ws, array $plus = []): array
{
    return $plus + ['id' => (string) Str::uuid(), 'workspace_id' => $ws, 'domaine' => 'site-' . Str::lower(Str::random(8)) . '.exemple.test'];
}

function csrRecette(string $ws, string $site, array $plus = []): array
{
    return $plus + ['id' => (string) Str::uuid(), 'workspace_id' => $ws, 'site_id' => $site, 'version' => 1, 'definition' => json_encode(['format' => 'recette.v2']),
        'empreinte' => str_repeat('a', 64), 'moteur' => 'http', 'origine' => 'developpeur', 'auteur' => 'responsable'];
}

/** Rend null (accepté, puis annulé) ou « SQLSTATE|message ». */
function csrCode(string $mode, string $ws, Closure $f): ?string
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
        return $e->getCode() . '|' . $e->getMessage();
    } catch (RuntimeException $e) {
        return $e->getMessage() === '__annule__' ? null : 'autre:' . $e->getMessage();
    }

    return 'inattendu';
}

function csrEtat(?string $code): ?string
{
    return $code === null ? null : explode('|', $code)[0];
}

test('1 colonnes de collecte_sites : types, nullabilité, défauts', function () {
    $cols = collect(DB::select("SELECT column_name, data_type, is_nullable, column_default FROM information_schema.columns WHERE table_name = 'collecte_sites'"))->keyBy('column_name');
    $attendu = [
        'id' => 'NO', 'workspace_id' => 'NO', 'domaine' => 'NO', 'nom' => 'YES', 'reseau' => 'YES', 'statut' => 'NO', 'secteur_defaut' => 'YES',
        'cible_defaut' => 'YES', 'qualite_defaut' => 'YES', 'clic_autorise' => 'NO', 'respect_robots' => 'NO', 'plafond_jour' => 'YES',
        'plafond_passage' => 'NO', 'delai_ms' => 'NO', 'concurrence' => 'NO', 'plage_horaire' => 'NO', 'jours' => 'NO',
        'remplissage_reference' => 'YES', 'cgu_lues_le' => 'YES', 'cree_par' => 'YES', 'cree_le' => 'NO', 'modifie_le' => 'NO',
        'actif' => 'YES', 'jours_semaine' => 'YES', 'clientele_defaut' => 'YES',
    ];
    expect($cols->keys()->sort()->values()->all())->toBe(collect(array_keys($attendu))->sort()->values()->all());
    foreach ($attendu as $nom => $nul) {
        expect($cols[$nom]->is_nullable)->toBe($nul, $nom);
    }
    expect($cols['domaine']->data_type)->toBe('USER-DEFINED')
        ->and($cols['clic_autorise']->column_default)->toBe('false')
        ->and($cols['respect_robots']->column_default)->toBe('true')
        ->and($cols['plafond_jour']->column_default)->toBeNull()
        ->and($cols['plafond_passage']->column_default)->toBe('2000')
        ->and($cols['delai_ms']->column_default)->toBe('3000')
        ->and($cols['concurrence']->column_default)->toBe('1')
        ->and($cols['statut']->column_default)->toContain('brouillon');
});

test('2 colonnes de collecte_recettes : types, nullabilité, défauts', function () {
    $cols = collect(DB::select("SELECT column_name, is_nullable, column_default FROM information_schema.columns WHERE table_name = 'collecte_recettes'"))->keyBy('column_name');
    $attendu = ['id' => 'NO', 'workspace_id' => 'NO', 'site_id' => 'NO', 'version' => 'NO', 'format' => 'NO', 'definition' => 'NO', 'empreinte' => 'NO',
        'moteur' => 'NO', 'etat' => 'NO', 'origine' => 'NO', 'version_parente' => 'YES', 'cout_claude_micro' => 'YES', 'auteur' => 'NO', 'cree_le' => 'NO'];
    expect($cols->keys()->sort()->values()->all())->toBe(collect(array_keys($attendu))->sort()->values()->all());
    foreach ($attendu as $nom => $nul) {
        expect($cols[$nom]->is_nullable)->toBe($nul, $nom);
    }
    expect($cols['format']->column_default)->toContain('recette.v2');
});

test('3 RLS forcée, droits, déclencheurs et unicités', function () {
    $app = (string) config('database.connections.pgsql_app.username');
    $droits = [
        'collecte_sites' => ['SELECT' => true, 'INSERT' => true, 'UPDATE' => true, 'DELETE' => false, 'TRUNCATE' => false],
        'collecte_recettes' => ['SELECT' => true, 'INSERT' => true, 'UPDATE' => false, 'DELETE' => false, 'TRUNCATE' => false],
    ];
    foreach ($droits as $t => $liste) {
        $r = DB::selectOne('SELECT relrowsecurity, relforcerowsecurity FROM pg_class WHERE oid = to_regclass(?)', ['public.' . $t]);
        expect((bool) $r->relrowsecurity)->toBeTrue($t)->and((bool) $r->relforcerowsecurity)->toBeTrue($t);
        foreach ($liste as $droit => $ok) {
            expect((bool) DB::selectOne('SELECT has_table_privilege(?, ?, ?) AS ok', [$app, 'public.' . $t, $droit])->ok)->toBe($ok, "{$t} {$droit}");
        }
    }
    foreach (['collecte_sites_un_domaine_par_espace', 'collecte_recettes_une_version_par_site', 'collecte_recettes_site_fk', 'collecte_recettes_parente_fk', 'collecte_passages_site_fk', 'collecte_passages_recette_fk', 'collecte_recettes_auteur_long', 'collecte_sites_plage_ordre'] as $c) {
        expect(DB::selectOne('SELECT 1 AS e FROM pg_constraint WHERE conname = ?', [$c]))->not->toBeNull($c);
    }
    foreach (['collecte_sites_pas_de_suppression', 'collecte_sites_pas_de_truncate', 'collecte_recettes_ajout_seul', 'collecte_recettes_pas_de_truncate'] as $trg) {
        expect(DB::selectOne('SELECT 1 AS e FROM pg_trigger WHERE tgname = ? AND NOT tgisinternal', [$trg]))->not->toBeNull($trg);
    }
});

test('4 site : ajout légal, valeurs refusées (23514), doublon de domaine (23505, casse comprise)', function () {
    foreach (CSR_MODES as $mode) {
        $ws = csrEspace();
        expect(csrCode($mode, $ws, fn () => DB::table('collecte_sites')->insert(csrSite($ws))))->toBeNull("{$mode} légal");
        $mauvaises = [
            'domaine ip' => ['domaine' => '192.168.0.10'], 'domaine url' => ['domaine' => 'https://exemple.test'], 'domaine sans point' => ['domaine' => 'localhost'],
            'statut' => ['statut' => 'supprime'], 'plafond 0' => ['plafond_jour' => 0], 'plafond négatif' => ['plafond_jour' => -5],
            'passage 0' => ['plafond_passage' => 0], 'passage 20001' => ['plafond_passage' => 20001], 'délai 999' => ['delai_ms' => 999],
            'concurrence 0' => ['concurrence' => 0], 'concurrence 3' => ['concurrence' => 3], 'plage' => ['plage_horaire' => '9h-19h'],
            'plage inversée' => ['plage_horaire' => '19:00-09:00'], 'plage nulle' => ['plage_horaire' => '09:00-09:00'], 'jours vide' => ['jours' => '{}'], 'jour 8' => ['jours' => '{1,8}'], 'référence non objet' => ['remplissage_reference' => '[1]'],
        ];
        foreach ($mauvaises as $nom => $plus) {
            expect(csrEtat(csrCode($mode, $ws, fn () => DB::table('collecte_sites')->insert(csrSite($ws, $plus)))))->toBe('23514', "{$mode} {$nom}");
        }
        DB::table('collecte_sites')->insert(csrSite($ws, ['domaine' => 'double.exemple.test']));
        expect(csrEtat(csrCode($mode, $ws, fn () => DB::table('collecte_sites')->insert(csrSite($ws, ['domaine' => 'DOUBLE.exemple.test'])))))->toBe('23505', "{$mode} doublon");
    }
});

test('5 site : défauts du plan, plafond par jour vide = sans plafond', function () {
    $ws = csrEspace();
    $s = csrSite($ws);
    DB::table('collecte_sites')->insert($s);
    $l = DB::table('collecte_sites')->where('id', $s['id'])->first();
    expect($l->plafond_jour)->toBeNull()
        ->and((int) $l->plafond_passage)->toBe(2000)->and((int) $l->delai_ms)->toBe(3000)->and((int) $l->concurrence)->toBe(1)
        ->and((bool) $l->clic_autorise)->toBeFalse()->and((bool) $l->respect_robots)->toBeTrue()
        ->and($l->statut)->toBe('brouillon')->and($l->plage_horaire)->toBe('09:00-19:00')->and($l->jours)->toBe('{1,2,3,4,5}');
    foreach (CSR_MODES as $mode) {
        expect(csrCode($mode, $ws, fn () => DB::table('collecte_sites')->where('id', $s['id'])->update(['plafond_jour' => 500, 'concurrence' => 2, 'modifie_le' => now()])))->toBeNull("{$mode} réglage");
        expect(csrCode($mode, $ws, fn () => DB::table('collecte_sites')->where('id', $s['id'])->update(['plafond_jour' => null])))->toBeNull("{$mode} retour sans plafond");
    }
});

test('6 recette : ajout légal, valeurs refusées, version unique par site, site du même espace', function () {
    foreach (CSR_MODES as $mode) {
        $ws = csrEspace();
        $autre = csrEspace();
        $s = csrSite($ws);
        $sAutre = csrSite($autre);
        DB::table('collecte_sites')->insert($s);
        DB::table('collecte_sites')->insert($sAutre);
        expect(csrCode($mode, $ws, fn () => DB::table('collecte_recettes')->insert(csrRecette($ws, $s['id']))))->toBeNull("{$mode} légal");
        $mauvaises = [
            'format' => ['format' => 'recette.v1'], 'moteur' => ['moteur' => 'curl'], 'état' => ['etat' => 'inconnu'], 'origine' => ['origine' => 'robot'],
            'empreinte' => ['empreinte' => 'xyz'], 'version 0' => ['version' => 0], 'coût négatif' => ['cout_claude_micro' => -1],
            'parente après' => ['version' => 2, 'version_parente' => 3], 'auteur trop long' => ['auteur' => str_repeat('x', 101)], 'définition liste' => ['definition' => '[]'],
        ];
        foreach ($mauvaises as $nom => $plus) {
            expect(csrEtat(csrCode($mode, $ws, fn () => DB::table('collecte_recettes')->insert(csrRecette($ws, $s['id'], $plus)))))->toBe('23514', "{$mode} {$nom}");
        }
        DB::table('collecte_recettes')->insert(csrRecette($ws, $s['id']));
        expect(csrEtat(csrCode($mode, $ws, fn () => DB::table('collecte_recettes')->insert(csrRecette($ws, $s['id'])))))->toBe('23505', "{$mode} version en double");
        expect(csrEtat(csrCode($mode, $ws, fn () => DB::table('collecte_recettes')->insert(csrRecette($ws, $sAutre['id'])))))->toBe('23503', "{$mode} site d'un autre espace");
        expect(csrEtat(csrCode($mode, $ws, fn () => DB::table('collecte_recettes')->insert(csrRecette($ws, $s['id'], ['version' => 2, 'version_parente' => 1])))))->toBeNull("{$mode} parente existante");
        expect(csrEtat(csrCode($mode, $ws, fn () => DB::table('collecte_recettes')->insert(csrRecette($ws, $s['id'], ['version' => 5, 'version_parente' => 4])))))->toBe('23503', "{$mode} parente inexistante");
    }
});

test('7 aucune purge : sites jamais supprimés, recettes en ajout seul', function () {
    foreach (CSR_MODES as $mode) {
        $ws = csrEspace();
        $s = csrSite($ws);
        DB::table('collecte_sites')->insert($s);
        $r = csrRecette($ws, $s['id']);
        DB::table('collecte_recettes')->insert($r);
        expect(csrCode($mode, $ws, fn () => DB::table('collecte_sites')->where('id', $s['id'])->update(['statut' => 'archive'])))->toBeNull("{$mode} archivage");
        expect(csrCode($mode, $ws, fn () => DB::table('collecte_sites')->where('id', $s['id'])->delete()))->not->toBeNull("{$mode} DELETE site");
        expect(csrCode($mode, $ws, fn () => DB::statement('TRUNCATE collecte_sites CASCADE')))->not->toBeNull("{$mode} TRUNCATE sites");
        expect(csrCode($mode, $ws, fn () => DB::table('collecte_recettes')->where('id', $r['id'])->update(['etat' => 'validee'])))->not->toBeNull("{$mode} UPDATE recette");
        expect(csrCode($mode, $ws, fn () => DB::table('collecte_recettes')->where('id', $r['id'])->delete()))->not->toBeNull("{$mode} DELETE recette");
        expect(csrCode($mode, $ws, fn () => DB::statement('TRUNCATE collecte_recettes')))->not->toBeNull("{$mode} TRUNCATE recettes");
    }
    // Le propriétaire (superuser) est arrêté par les déclencheurs, pas seulement par les droits.
    $ws = csrEspace();
    $s = csrSite($ws);
    DB::table('collecte_sites')->insert($s);
    $r = csrRecette($ws, $s['id']);
    DB::table('collecte_recettes')->insert($r);
    expect(csrCode('proprio', $ws, fn () => DB::table('collecte_recettes')->where('id', $r['id'])->update(['etat' => 'validee'])))->toContain('ajout seulement')
        ->and(csrCode('proprio', $ws, fn () => DB::table('collecte_sites')->where('id', $s['id'])->delete()))->toContain('jamais supprimé');
    expect(DB::table('collecte_sites')->where('id', $s['id'])->count())->toBe(1)->and(DB::table('collecte_recettes')->where('id', $r['id'])->count())->toBe(1);
});

test('8 RLS : un espace ne lit ni n écrit les sites et recettes d un autre', function () {
    $a = csrEspace();
    $b = csrEspace();
    $s = csrSite($a);
    DB::table('collecte_sites')->insert($s);
    DB::table('collecte_recettes')->insert(csrRecette($a, $s['id']));
    $vu = [];
    csrCode('app', $b, function () use (&$vu) {
        $vu = [DB::table('collecte_sites')->count(), DB::table('collecte_recettes')->count()];
    });
    expect($vu)->toBe([0, 0]);
    expect(csrEtat(csrCode('app', $b, fn () => DB::table('collecte_sites')->insert(csrSite($a)))))->toBe('42501');
    expect(csrEtat(csrCode('app', $b, fn () => DB::table('collecte_recettes')->insert(csrRecette($a, $s['id'])))))->toBe('42501');
    $modif = null;
    csrCode('app', $b, function () use (&$modif, $s) {
        $modif = DB::table('collecte_sites')->where('id', $s['id'])->update(['nom' => 'pirate']);
    });
    expect($modif)->toBe(0);
});

test('9 la migration est additive : aucun DROP ni DELETE de données, down() inerte', function () {
    $code = preg_replace('#/\*.*?\*/#s', '', (string) file_get_contents(database_path('migrations/2026_12_14_000200_collecte_sites_recettes.php')));
    expect($code)->not->toMatch('/\bDROP\s+(TABLE|COLUMN|SCHEMA|INDEX|CONSTRAINT)\b|\bDELETE\s+FROM\b|\bTRUNCATE\s+TABLE\b/i');
});

test('10 colonnes ajoutées : actif, jours_semaine, clientele_defaut suivent statut, jours, cible_defaut (une seule vérité)', function () {
    $ws = csrEspace();
    $s = csrSite($ws, ['statut' => 'actif', 'cible_defaut' => 'pme', 'jours' => '{1,3}']);
    DB::table('collecte_sites')->insert($s);
    $l = DB::table('collecte_sites')->where('id', $s['id'])->first();
    expect((bool) $l->actif)->toBeTrue()->and($l->jours_semaine)->toBe('{1,3}')->and($l->clientele_defaut)->toBe('pme');
    DB::table('collecte_sites')->where('id', $s['id'])->update(['statut' => 'archive']);
    expect((bool) DB::table('collecte_sites')->where('id', $s['id'])->value('actif'))->toBeFalse();
    expect(csrEtat(csrCode('proprio', $ws, fn () => DB::table('collecte_sites')->where('id', $s['id'])->update(['actif' => true]))))->not->toBeNull();
});

test('11 collecte_passages : site_id doit désigner un site du même espace (FK composite)', function () {
    $ws = csrEspace();
    $autre = csrEspace();
    $s = csrSite($ws);
    $sAutre = csrSite($autre);
    DB::table('collecte_sites')->insert($s);
    DB::table('collecte_sites')->insert($sAutre);
    $passage = fn (string $site) => ['id' => (string) Str::uuid(), 'workspace_id' => $ws, 'site_id' => $site, 'systeme' => 'sites', 'mode' => 'essai', 'declencheur' => 'commande'];
    foreach (CSR_MODES as $mode) {
        expect(csrCode($mode, $ws, fn () => DB::table('collecte_passages')->insert($passage($s['id']))))->toBeNull("{$mode} site du même espace");
        expect(csrEtat(csrCode($mode, $ws, fn () => DB::table('collecte_passages')->insert($passage($sAutre['id'])))))->toBe('23503', "{$mode} site d'un autre espace");
        expect(csrEtat(csrCode($mode, $ws, fn () => DB::table('collecte_passages')->insert($passage((string) Str::uuid())))))->toBe('23503', "{$mode} site inconnu");
    }
    expect((bool) DB::selectOne("SELECT convalidated AS v FROM pg_constraint WHERE conname = 'collecte_passages_site_fk'")->v)->toBeTrue();
});

test('12 la colonne etat de collecte_recettes est documentée « état initial seulement »', function () {
    $c = (string) DB::selectOne("SELECT col_description('public.collecte_recettes'::regclass, (SELECT attnum FROM pg_attribute WHERE attrelid = 'public.collecte_recettes'::regclass AND attname = 'etat')) AS c")->c;
    expect($c)->toContain('état initial seulement');
});

test('13 collecte_passages : recette_version doit désigner une version existante du site (FK composite)', function () {
    $ws = csrEspace();
    $s = csrSite($ws);
    DB::table('collecte_sites')->insert($s);
    DB::table('collecte_recettes')->insert(csrRecette($ws, $s['id']));
    $passage = fn (int $v) => ['id' => (string) Str::uuid(), 'workspace_id' => $ws, 'site_id' => $s['id'], 'recette_version' => $v, 'systeme' => 'sites', 'mode' => 'essai', 'declencheur' => 'commande'];
    foreach (CSR_MODES as $mode) {
        expect(csrCode($mode, $ws, fn () => DB::table('collecte_passages')->insert($passage(1))))->toBeNull("{$mode} version existante");
        expect(csrEtat(csrCode($mode, $ws, fn () => DB::table('collecte_passages')->insert($passage(9)))))->toBe('23503', "{$mode} version inconnue");
    }
    expect((bool) DB::selectOne("SELECT convalidated AS v FROM pg_constraint WHERE conname = 'collecte_passages_recette_fk'")->v)->toBeTrue();
});

test('14 cree_par : l effacement d un utilisateur n est pas bloqué (ON DELETE SET NULL)', function () {
    $r = DB::selectOne("SELECT confdeltype AS t FROM pg_constraint WHERE conrelid = 'public.collecte_sites'::regclass AND contype = 'f' AND confrelid = 'public.users'::regclass");
    expect($r->t)->toBe('n');
});
