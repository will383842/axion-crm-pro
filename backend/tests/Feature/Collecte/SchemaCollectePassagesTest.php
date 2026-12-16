<?php

use App\Support\WorkspaceContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
 * V1-20 — table collecte_passages (journal commun des collectes). Schéma seul.
 * Les tests de sécurité sont rejoués sous le rôle applicatif ET sous le propriétaire.
 * Données fictives seulement.
 */
uses(TestCase::class, RefreshDatabase::class);

// Ne pas laisser un espace de travail posé aux tests suivants (ordre aléatoire).
afterEach(fn () => WorkspaceContext::clear());

const CPASS_MODES = ['app', 'proprio'];

function cpassEspace(): string
{
    $id = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $id, 'name' => 'Cpass', 'slug' => 'cpass-' . substr($id, 0, 8), 'created_at' => now(), 'updated_at' => now()]);

    return $id;
}

function cpassLigne(string $ws, array $plus = []): array
{
    return $plus + ['id' => (string) Str::uuid(), 'workspace_id' => $ws, 'systeme' => 'sites', 'mode' => 'essai', 'declencheur' => 'ecran'];
}

/** Insère des lignes de préparation avec le contexte d espace posé (RLS forcée : robuste si le propriétaire n est pas superuser). */
function cpassInserer(string $ws, array $lignes): void
{
    WorkspaceContext::set($ws);
    DB::table('collecte_passages')->insert($lignes);
}

/** Rend null (accepté, puis annulé) ou « SQLSTATE|message ». */
function cpassCode(string $mode, string $ws, Closure $f): ?string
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
    }

    return 'inattendu';
}

function cpassEtat(?string $code): ?string
{
    return $code === null ? null : explode('|', $code)[0];
}

test('1 colonnes : types, nullabilité, défauts', function () {
    $cols = collect(DB::select("SELECT column_name, data_type, is_nullable, column_default FROM information_schema.columns WHERE table_name = 'collecte_passages'"))->keyBy('column_name');
    $attendu = [
        'id' => ['uuid', 'NO'], 'workspace_id' => ['uuid', 'NO'], 'systeme' => ['text', 'NO'], 'site_id' => ['uuid', 'YES'],
        'recette_version' => ['integer', 'YES'], 'mode' => ['text', 'NO'], 'moteur' => ['text', 'YES'], 'declencheur' => ['text', 'NO'],
        'lance_par' => ['uuid', 'YES'], 'debut_le' => ['timestamp with time zone', 'NO'], 'fin_le' => ['timestamp with time zone', 'YES'],
        'issue' => ['text', 'NO'], 'compteurs' => ['jsonb', 'NO'], 'motif_arret' => ['text', 'YES'],
        'premier_contact_prevu_le' => ['date', 'YES'], 'dedup_key' => ['text', 'YES'],
    ];
    expect($cols->keys()->sort()->values()->all())->toBe(collect(array_keys($attendu))->sort()->values()->all());
    foreach ($attendu as $nom => [$type, $nul]) {
        expect($cols[$nom]->data_type)->toBe($type, $nom)->and($cols[$nom]->is_nullable)->toBe($nul, $nom);
    }
    expect($cols['issue']->column_default)->toContain('en_cours')->and($cols['compteurs']->column_default)->toContain('{}');
});

test('2 aucune colonne de donnée personnelle', function () {
    $noms = collect(DB::select("SELECT column_name FROM information_schema.columns WHERE table_name = 'collecte_passages'"))->pluck('column_name')->all();
    foreach ($noms as $nom) {
        expect($nom)->not->toMatch('/mail|courriel|telephone|nom_|prenom|adresse|^nom$|siren|linkedin/');
    }
});

test('3 RLS forcée, index, unicité du double clic, aucun droit DELETE ni TRUNCATE', function () {
    $app = (string) config('database.connections.pgsql_app.username');
    $r = DB::selectOne("SELECT relrowsecurity, relforcerowsecurity FROM pg_class WHERE oid = to_regclass('public.collecte_passages')");
    expect((bool) $r->relrowsecurity)->toBeTrue()->and((bool) $r->relforcerowsecurity)->toBeTrue();
    foreach (['SELECT' => true, 'INSERT' => true, 'UPDATE' => true, 'DELETE' => false, 'TRUNCATE' => false] as $droit => $ok) {
        expect((bool) DB::selectOne('SELECT has_table_privilege(?, ?, ?) AS ok', [$app, 'public.collecte_passages', $droit])->ok)->toBe($ok, $droit);
    }
    expect(DB::selectOne("SELECT 1 AS e FROM pg_indexes WHERE indexname = 'collecte_passages_par_systeme' AND indexdef ILIKE '%(workspace_id, systeme, debut_le DESC)%'"))->not->toBeNull();
    expect(DB::selectOne("SELECT 1 AS e FROM pg_constraint WHERE conname = 'collecte_passages_un_par_double_clic' AND contype = 'u'"))->not->toBeNull();
});

test('4 ajout légal et valeurs refusées (23514)', function () {
    foreach (CPASS_MODES as $mode) {
        $ws = cpassEspace();
        expect(cpassCode($mode, $ws, fn () => DB::table('collecte_passages')->insert(cpassLigne($ws, ['moteur' => 'http', 'recette_version' => 1]))))->toBeNull("{$mode} légal");
        $mauvaises = [
            ['mode' => 'autre'], ['moteur' => 'curl'], ['declencheur' => 'robot'], ['issue' => 'inconnue'], ['systeme' => 'Sites'],
            ['recette_version' => 0], ['fin_le' => '2000-01-01 00:00:00+00', 'debut_le' => '2001-01-01 00:00:00+00'],
            ['compteurs' => json_encode(['x' => 'a@exemple.test'])], ['compteurs' => json_encode(['x' => str_repeat('a', 5000)])],
            ['compteurs' => json_encode([1, 2, 3])], ['compteurs' => json_encode('texte')], ['compteurs' => 'null'],
            ['motif_arret' => 'refus de a@exemple.test'], ['motif_arret' => str_repeat('a', 301)],
        ];
        foreach ($mauvaises as $i => $plus) {
            expect(cpassEtat(cpassCode($mode, $ws, fn () => DB::table('collecte_passages')->insert(cpassLigne($ws, $plus)))))->toBe('23514', "{$mode} #{$i}");
        }
        foreach (['en_cours', 'reussi', 'echec', 'arrete_plafond_jour', 'arrete_plafond_passage', 'arrete_refus_site', 'arrete_recette_cassee', 'arrete_manuel', 'pause'] as $issue) {
            expect(cpassCode($mode, $ws, fn () => DB::table('collecte_passages')->insert(cpassLigne($ws, ['issue' => $issue]))))->toBeNull("{$mode} {$issue}");
        }
    }
});

test('5 un seul passage par double clic (23505), deux espaces distincts permis', function () {
    foreach (CPASS_MODES as $mode) {
        $ws = cpassEspace();
        $ws2 = cpassEspace();
        cpassInserer($ws, cpassLigne($ws, ['dedup_key' => 'double-clic-' . $mode]));
        expect(cpassEtat(cpassCode($mode, $ws, fn () => DB::table('collecte_passages')->insert(cpassLigne($ws, ['dedup_key' => 'double-clic-' . $mode])))))->toBe('23505');
        cpassInserer($ws2, cpassLigne($ws2, ['dedup_key' => 'double-clic-' . $mode]));
        expect(cpassCode($mode, $ws, fn () => DB::table('collecte_passages')->insert([cpassLigne($ws), cpassLigne($ws)])))->toBeNull('sans clé : plusieurs permis');
    }
});

test('6 aucune purge possible : DELETE et TRUNCATE refusés, UPDATE de clôture permis', function () {
    foreach (CPASS_MODES as $mode) {
        $ws = cpassEspace();
        $l = cpassLigne($ws);
        cpassInserer($ws, $l);
        expect(cpassCode($mode, $ws, fn () => DB::table('collecte_passages')->where('id', $l['id'])->update(['issue' => 'reussi', 'fin_le' => DB::raw("debut_le + interval '1 minute'")])))->toBeNull("{$mode} clôture");
        expect(cpassCode($mode, $ws, fn () => DB::table('collecte_passages')->where('id', $l['id'])->delete()))->not->toBeNull("{$mode} DELETE");
        expect(cpassCode($mode, $ws, fn () => DB::statement('TRUNCATE collecte_passages')))->not->toBeNull("{$mode} TRUNCATE");
        WorkspaceContext::set($ws);
        expect(DB::table('collecte_passages')->where('id', $l['id'])->count())->toBe(1);
    }
    // Le propriétaire (superuser) est arrêté par le déclencheur, pas seulement par les droits.
    $ws = cpassEspace();
    $l = cpassLigne($ws);
    cpassInserer($ws, $l);
    expect(cpassCode('proprio', $ws, fn () => DB::table('collecte_passages')->where('id', $l['id'])->delete()))->toContain('jamais purgé');
});

test('7 RLS : un espace ne lit ni n écrit les passages d un autre', function () {
    $a = cpassEspace();
    $b = cpassEspace();
    cpassInserer($a, [cpassLigne($a, ['dedup_key' => 'passage-espace-a'])]);
    $lu = null;
    $ecriture = cpassCode('app', $b, function () use (&$lu, $a) {
        $lu = DB::table('collecte_passages')->where('workspace_id', $a)->count();
        DB::table('collecte_passages')->insert(cpassLigne($a));
    });
    expect($lu)->toBe(0)->and(cpassEtat($ecriture))->toBe('42501');
    $vu = null;
    cpassCode('app', $b, function () use (&$vu, $a) {
        $vu = DB::table('collecte_passages')->where('workspace_id', $a)->count();
    });
    expect($vu)->toBe(0);
});

test('8 bis lance_par : ON DELETE SET NULL (colonne facultative, la suppression d un utilisateur ne bloque pas le journal)', function () {
    $r = DB::selectOne("SELECT confdeltype FROM pg_constraint WHERE conrelid = to_regclass('public.collecte_passages') AND contype = 'f' AND confrelid = to_regclass('public.users')");
    expect($r)->not->toBeNull()->and($r->confdeltype)->toBe('n');
});

test('8 la migration est additive : aucun DROP ni DELETE, down() inerte', function () {
    $src = (string) file_get_contents(database_path('migrations/2026_12_14_000100_collecte_passages.php'));
    $code = preg_replace('#/\*.*?\*/#s', '', $src);
    expect($code)->not->toMatch('/\bDROP\s+(TABLE|COLUMN|SCHEMA|INDEX|CONSTRAINT)\b|\bDELETE\s+FROM\b|\bTRUNCATE\s+TABLE\b/i');
});
