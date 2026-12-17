<?php

use App\Crm\Taxonomy;
use App\Support\WorkspaceContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
 * MC-01m — tables reseau_enrichissements (file « À valider ») et reseau_enrichissements_journal. Schéma seul.
 * Sécurité rejouée sous le rôle applicatif ET sous le propriétaire. Données inventées seulement.
 */
uses(TestCase::class, RefreshDatabase::class);

const RE_MODES = ['app', 'proprio'];

function reEspace(): string
{
    $id = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $id, 'name' => 'Re', 'slug' => 're-' . substr($id, 0, 8), 'created_at' => now(), 'updated_at' => now()]);

    return $id;
}

function reLigne(string $ws, array $plus = []): array
{
    return $plus + ['workspace_id' => $ws, 'event_id' => (string) Str::uuid(),
        'subject_ref' => 'site:transmission:' . Str::uuid(), 'apporteur_ref' => 'site:apporteur:' . Str::uuid(),
        'type' => 'entreprise', 'charge' => '{"entreprise":{"denomination":"Exemple SAS"}}', 'action_proposee' => 'creer'];
}

function reJournal(string $ws, int $enr, array $plus = []): array
{
    return $plus + ['workspace_id' => $ws, 'lot_id' => (string) Str::uuid(), 'enrichissement_id' => $enr,
        'entite' => 'entreprise', 'entite_id' => 1, 'geste' => 'champ_rempli', 'champ' => 'site_web',
        'valeur_avant' => null, 'valeur_apres' => 'https://exemple.test'];
}

function reInserer(string $ws, array $ligne): int
{
    WorkspaceContext::set($ws);
    try {
        return (int) DB::table('reseau_enrichissements')->insertGetId($ligne);
    } finally {
        WorkspaceContext::clear();
    }
}

/** Rend null (accepté, puis annulé) ou « SQLSTATE|message ». */
function reCode(string $mode, string $ws, Closure $f): ?string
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

function reEtat(?string $code): ?string
{
    return $code === null ? null : explode('|', $code)[0];
}

test('1 RLS forcée et politiques nommées sur les deux tables', function () {
    foreach (['reseau_enrichissements', 'reseau_enrichissements_journal'] as $t) {
        $r = DB::selectOne('SELECT relrowsecurity, relforcerowsecurity FROM pg_class WHERE oid = to_regclass(?)', ['public.' . $t]);
        expect((bool) $r->relrowsecurity)->toBeTrue($t)->and((bool) $r->relforcerowsecurity)->toBeTrue($t);
        expect(DB::selectOne('SELECT 1 AS e FROM pg_policies WHERE tablename = ? AND policyname = ?', [$t, $t . '_workspace_isolation']))->not->toBeNull($t);
    }
});

test('2 aucun index ni colonne indexée sur apporteur_ref', function () {
    $n = DB::selectOne("SELECT count(*) AS n FROM pg_indexes WHERE tablename = 'reseau_enrichissements' AND indexdef ILIKE '%apporteur_ref%'");
    expect((int) $n->n)->toBe(0);
});

test('3 ajout légal ; valeurs hors liste refusées (23514) ; événement rejoué refusé (23505)', function () {
    foreach (RE_MODES as $mode) {
        $ws = reEspace();
        expect(reCode($mode, $ws, fn () => DB::table('reseau_enrichissements')->insert(reLigne($ws))))->toBeNull("{$mode} légal");
        $refus = [
            ['type' => 'journaliste'], ['action_proposee' => 'fusionner'], ['statut' => 'acceptee'],
            ['subject_ref' => 'transmission-1'], ['apporteur_ref' => 'Jeanne Exemple'], ['charge' => '[]'], ['candidats' => '{}'],
            ['information_tiers_version' => 'v5'], ['statut' => 'validee'], ['statut' => 'a_valider', 'decidee_le' => now()],
        ];
        foreach ($refus as $i => $plus) {
            expect(reEtat(reCode($mode, $ws, fn () => DB::table('reseau_enrichissements')->insert(reLigne($ws, $plus)))))->toBe('23514', "{$mode} #{$i}");
        }
        $e = (string) Str::uuid();
        expect(reEtat(reCode('proprio', $ws, function () use ($ws, $e) {
            DB::table('reseau_enrichissements')->insert(reLigne($ws, ['event_id' => $e]));
            DB::table('reseau_enrichissements')->insert(reLigne($ws, ['event_id' => $e]));
        })))->toBe('23505');
    }
});

test('4 validée avec décision acceptée ; statuts sans décision (opposée, remplacée) acceptés', function () {
    $ws = reEspace();
    expect(reCode('proprio', $ws, fn () => DB::table('reseau_enrichissements')->insert(reLigne($ws, ['statut' => 'validee', 'decidee_par' => (string) Str::uuid(), 'decidee_le' => now(), 'information_tiers_version' => 'information-article-14/v5']))))->toBeNull()
        ->and(reCode('proprio', $ws, fn () => DB::table('reseau_enrichissements')->insert(reLigne($ws, ['statut' => 'opposee', 'charge' => '{}']))))->toBeNull()
        ->and(reCode('proprio', $ws, fn () => DB::table('reseau_enrichissements')->insert(reLigne($ws, ['statut' => 'remplacee']))))->toBeNull();
});

test('5 file jamais supprimée : DELETE et TRUNCATE refusés, UPDATE de statut permis', function () {
    foreach (RE_MODES as $mode) {
        $ws = reEspace();
        $id = reInserer($ws, reLigne($ws));
        expect(reCode($mode, $ws, fn () => DB::table('reseau_enrichissements')->where('id', $id)->delete()))->not->toBeNull("{$mode} DELETE")
            ->and(reCode($mode, $ws, fn () => DB::statement('TRUNCATE reseau_enrichissements')))->not->toBeNull("{$mode} TRUNCATE")
            ->and(reCode($mode, $ws, fn () => DB::table('reseau_enrichissements')->where('id', $id)->update(['statut' => 'a_arbitrer'])))->toBeNull("{$mode} UPDATE");
    }
});

test('6 journal : ajout légal, geste et champ hors liste refusés, file d un autre espace refusée', function () {
    foreach (RE_MODES as $mode) {
        $ws = reEspace();
        $enr = reInserer($ws, reLigne($ws));
        expect(reCode($mode, $ws, fn () => DB::table('reseau_enrichissements_journal')->insert(reJournal($ws, $enr))))->toBeNull("{$mode} légal");
        foreach ([['geste' => 'fusion'], ['entite' => 'media'], ['champ' => 'Site Web'], ['valeur_apres' => str_repeat('x', 2001)]] as $i => $plus) {
            expect(reEtat(reCode($mode, $ws, fn () => DB::table('reseau_enrichissements_journal')->insert(reJournal($ws, $enr, $plus)))))->toBe('23514', "{$mode} #{$i}");
        }
        $autre = reEspace();
        $enrAutre = reInserer($autre, reLigne($autre));
        expect(reEtat(reCode('proprio', $ws, fn () => DB::table('reseau_enrichissements_journal')->insert(reJournal($ws, $enrAutre)))))->toBe('23503');
    }
});

test('7 journal ajout seul : DELETE, TRUNCATE et UPDATE ordinaire refusés, même au propriétaire', function () {
    foreach (RE_MODES as $mode) {
        $ws = reEspace();
        $enr = reInserer($ws, reLigne($ws));
        WorkspaceContext::set($ws);
        $jid = DB::table('reseau_enrichissements_journal')->insertGetId(reJournal($ws, $enr));
        WorkspaceContext::clear();
        expect(reCode($mode, $ws, fn () => DB::table('reseau_enrichissements_journal')->where('id', $jid)->delete()))->not->toBeNull("{$mode} DELETE")
            ->and(reCode($mode, $ws, fn () => DB::statement('TRUNCATE reseau_enrichissements_journal')))->not->toBeNull("{$mode} TRUNCATE")
            ->and(reCode($mode, $ws, fn () => DB::table('reseau_enrichissements_journal')->where('id', $jid)->update(['valeur_apres' => 'autre'])))->not->toBeNull("{$mode} UPDATE")
            ->and(reCode($mode, $ws, fn () => DB::table('reseau_enrichissements_journal')->where('id', $jid)->update(['valeur_apres' => '[effacé]'])))->not->toBeNull("{$mode} UPDATE sans la fonction");
        expect(DB::table('reseau_enrichissements_journal')->where('id', $jid)->value('valeur_apres'))->toBe('https://exemple.test');
    }
});

test('8 la fonction dédiée efface les valeurs d avant l échéance et laisse la ligne', function () {
    foreach (RE_MODES as $mode) {
        $ws = reEspace();
        $enr = reInserer($ws, reLigne($ws));
        WorkspaceContext::set($ws);
        $jid = DB::table('reseau_enrichissements_journal')->insertGetId(reJournal($ws, $enr, ['valeur_avant' => 'ancien']));
        WorkspaceContext::clear();
        $n = null;
        expect(reCode($mode, $ws, function () use (&$n, $jid, $enr) {
            // bornée à sa propre file : le propriétaire (hors RLS) verrait sinon la ligne du tour précédent
            $n = (int) DB::selectOne('SELECT reseau_enrichissements_journal_effacer(?, ?) AS n', [now()->addDay()->toDateTimeString(), $enr])->n;
            $l = DB::table('reseau_enrichissements_journal')->where('id', $jid)->first();
            if ($l === null || $l->valeur_avant !== '[effacé]' || $l->valeur_apres !== '[effacé]') {
                throw new LogicException('non effacé');
            }
        }))->toBeNull("{$mode}");
        expect($n)->toBe(1);
        expect(DB::table('reseau_enrichissements_journal')->where('id', $jid)->value('valeur_apres'))->toBe('https://exemple.test');
    }
});

test('9 RLS : un espace ne lit ni n écrit la file ni le journal d un autre', function () {
    $a = reEspace();
    $b = reEspace();
    $enr = reInserer($a, reLigne($a));
    WorkspaceContext::set($a);
    DB::table('reseau_enrichissements_journal')->insert(reJournal($a, $enr));
    WorkspaceContext::clear();

    $vu = [];
    reCode('app', $b, function () use (&$vu) {
        $vu = [DB::table('reseau_enrichissements')->count(), DB::table('reseau_enrichissements_journal')->count()];
    });
    expect($vu)->toBe([0, 0]);
    expect(reEtat(reCode('app', $b, fn () => DB::table('reseau_enrichissements')->insert(reLigne($a)))))->toBe('42501');
    expect(reEtat(reCode('app', $b, fn () => DB::table('reseau_enrichissements_journal')->insert(reJournal($a, $enr)))))->toBe('42501');

    $vuA = [];
    reCode('app', $a, function () use (&$vuA) {
        $vuA = [DB::table('reseau_enrichissements')->count(), DB::table('reseau_enrichissements_journal')->count()];
    });
    expect($vuA)->toBe([1, 1]);
});

test('10 Taxonomy et CHECK disent la même chose', function () {
    $def = fn (string $t, string $col) => (string) collect(DB::select("SELECT pg_get_constraintdef(c.oid) AS d FROM pg_constraint c WHERE c.conrelid = to_regclass(?) AND c.contype = 'c'", ['public.' . $t]))
        ->pluck('d')->first(fn ($d) => str_contains($d, "($col = ANY") || str_contains($d, "$col = ANY"));
    $cas = [['reseau_enrichissements', 'type', Taxonomy::ENRICHISSEMENT_TYPES], ['reseau_enrichissements', 'action_proposee', Taxonomy::ENRICHISSEMENT_ACTIONS],
        ['reseau_enrichissements', 'statut', Taxonomy::ENRICHISSEMENT_STATUTS], ['reseau_enrichissements_journal', 'geste', Taxonomy::ENRICHISSEMENT_GESTES]];
    foreach ($cas as [$t, $col, $valeurs]) {
        $d = $def($t, $col);
        expect($d)->not->toBe('', "$t.$col");
        preg_match_all("/'([a-z_]+)'::text/", $d, $m);
        expect(collect($m[1])->sort()->values()->all())->toBe(collect($valeurs)->sort()->values()->all(), "$t.$col");
    }
});

test('11 la migration est additive : aucun DROP de table ni DELETE de données, down() inerte', function () {
    $code = preg_replace('#/\*.*?\*/#s', '', (string) file_get_contents(database_path('migrations/2026_12_17_070100_reseau_enrichissements.php')));
    expect($code)->not->toMatch('/\bDROP\s+(TABLE|COLUMN|SCHEMA|INDEX|CONSTRAINT)\b|\bDELETE\s+FROM\b|\bTRUNCATE\s+TABLE\b/i');
    expect($code)->toMatch('/function down\(\): void \{\}/');
});

test('12 une opposition (ou un effacement) est définitive : opposee/effacee ne se rouvrent pas, en app et en proprio', function () {
    foreach (RE_MODES as $mode) {
        foreach (['opposee', 'effacee'] as $final) {
            $ws = reEspace();
            $id = reInserer($ws, reLigne($ws, ['statut' => $final, 'charge' => '{}']));
            foreach (['a_valider', 'a_arbitrer', 'refusee', 'annulee', 'remplacee'] as $vers) {
                expect(reCode($mode, $ws, fn () => DB::table('reseau_enrichissements')->where('id', $id)->update(['statut' => $vers])))->not->toBeNull("{$mode} {$final} -> {$vers}");
            }
            expect(reCode($mode, $ws, fn () => DB::table('reseau_enrichissements')->where('id', $id)->update([
                'statut' => 'validee', 'decidee_par' => (string) Str::uuid(), 'decidee_le' => now(),
            ])))->not->toBeNull("{$mode} {$final} -> validee");
            expect(DB::table('reseau_enrichissements')->where('id', $id)->value('statut'))->toBe($final);
        }
        // Une ligne effacée ne reprend jamais de charge.
        $ws = reEspace();
        $id = reInserer($ws, reLigne($ws, ['statut' => 'effacee', 'charge' => '{}']));
        expect(reCode($mode, $ws, fn () => DB::table('reseau_enrichissements')->where('id', $id)->update(['charge' => '{"entreprise":{"denomination":"Exemple SAS"}}'])))->not->toBeNull("{$mode} charge sur effacee");
        // Le chemin légal reste ouvert : passer à opposée / effacée depuis un statut ouvert, charge vidée.
        $ws = reEspace();
        $id = reInserer($ws, reLigne($ws));
        expect(reCode($mode, $ws, fn () => DB::table('reseau_enrichissements')->where('id', $id)->update(['statut' => 'opposee', 'charge' => '{}'])))->toBeNull("{$mode} a_valider -> opposee")
            ->and(reCode($mode, $ws, fn () => DB::table('reseau_enrichissements')->where('id', $id)->update(['statut' => 'effacee', 'charge' => '{}'])))->toBeNull("{$mode} a_valider -> effacee");
    }
});
