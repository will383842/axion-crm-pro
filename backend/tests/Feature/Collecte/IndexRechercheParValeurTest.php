<?php

/*
 * V2-04 (suites) — index de la recherche par valeur : `NumeroOppose` cherche un numéro dans les valeurs vues et dans l'historique, à chaque
 * fiche collectée. EXPLAIN porte sur les VRAIES requêtes, sur une table assez grande pour qu'un balayage soit un choix. Numéros inventés.
 */

use App\Crm\Collecte\NumeroOppose;
use App\Support\WorkspaceContext;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const IRV_MIGRATION = 'migrations/2026_12_22_000850_commerciaux_collectes_index_recherche_par_valeur.php';

const IRV_INDEX = [
    'commerciaux_collectes_valeurs' => 'commerciaux_collectes_valeurs_par_telephone',
    'commerciaux_collectes_historique' => 'commerciaux_collectes_historique_par_telephone',
];

/** @return array<string, string> index présents et valides => définition */
function irvIndex(): array
{
    return DB::table('pg_indexes')->join('pg_class as c', 'c.relname', '=', 'indexname')->join('pg_index as i', 'i.indexrelid', '=', 'c.oid')
        ->where('schemaname', 'public')->where('i.indisvalid', true)->whereIn('indexname', array_values(IRV_INDEX))->orderBy('indexname')->pluck('indexdef', 'indexname')->all();
}

it('pose les deux index partiels attendus, sur les numéros seulement', function () {
    $definitions = irvIndex();
    expect($definitions)->toHaveCount(2);
    foreach (IRV_INDEX as $table => $nom) {
        expect($definitions[$nom])->toContain("ON public.{$table} USING btree (workspace_id, valeur) WHERE (champ = 'telephone'::text)");
    }
});

it('se rejoue, recrée un index resté invalide, et son retour ne retire que ces deux index', function () {
    $m = require database_path(IRV_MIGRATION);
    $autres = fn (): int => DB::table('pg_indexes')->where('schemaname', 'public')->whereNotIn('indexname', array_values(IRV_INDEX))->count();
    $avant = $autres();
    expect($m->withinTransaction)->toBeFalse(); // CONCURRENTLY est refusé dans une transaction

    DB::statement('UPDATE pg_index SET indisvalid = false WHERE indexrelid = ?::regclass', ['public.' . IRV_INDEX['commerciaux_collectes_valeurs']]);
    expect(irvIndex())->toHaveCount(1);
    $m->up();
    $m->up();
    expect(irvIndex())->toHaveCount(2);

    $m->down();
    expect(irvIndex())->toBe([])->and($autres())->toBe($avant);
    $m->up();
    expect(irvIndex())->toHaveCount(2);
});

it('sert les deux recherches par valeur de NumeroOppose, y compris sous le rôle applicatif et la RLS', function () {
    config()->set('crm.provenance_tiers.cle_empreinte_telephone', str_repeat('k', 40));
    $ws = (string) Str::uuid();
    $site = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $ws, 'name' => 'Irv', 'slug' => 'irv-' . substr($ws, 0, 8)]);
    WorkspaceContext::set($ws);
    DB::table('collecte_sites')->insert(['id' => $site, 'workspace_id' => $ws, 'domaine' => 'exemple.test']);
    DB::statement("INSERT INTO commerciaux_collectes (id, workspace_id, site_id, url, moteur) SELECT gen_random_uuid(), ?, ?, 'https://exemple.test/' || n, 'http' FROM generate_series(1, 200) n", [$ws, $site]);
    foreach (['commerciaux_collectes_valeurs' => ", 'manuelle'", 'commerciaux_collectes_historique' => ''] as $table => $origine) {
        DB::statement("INSERT INTO {$table} (workspace_id, commercial_id, champ, valeur" . ($origine === '' ? '' : ', origine') . ")
            SELECT ?, c.id, 'telephone', '+336' || lpad((n * 200 + row_number() OVER (PARTITION BY n ORDER BY c.id))::text, 8, '0'){$origine}
            FROM commerciaux_collectes c, generate_series(1, 100) n WHERE c.workspace_id = ?", [$ws, $ws]);
        DB::statement('ANALYZE ' . $table);
        expect(DB::table($table)->where('workspace_id', $ws)->count())->toBe(20_000);
    }

    $lues = [];
    DB::listen(function (QueryExecuted $q) use (&$lues): void {
        foreach (array_keys(IRV_INDEX) as $table) {
            str_contains($q->sql, 'from "' . $table . '"') && $lues[$table] = [$q->sql, $q->bindings];
        }
    });
    NumeroOppose::parmi($ws, ['+33612345678']);
    $requetes = $lues;
    expect(array_keys($requetes))->toEqualCanonicalizing(array_keys(IRV_INDEX));

    DB::statement('SET LOCAL ROLE ' . config('database.connections.pgsql_app.username'));
    foreach ($requetes as $table => [$sql, $valeurs]) {
        $plan = implode("\n", array_map(static fn (stdClass $l): string => (string) $l->{'QUERY PLAN'}, DB::select('EXPLAIN ' . $sql, $valeurs)));
        expect($plan)->toContain(IRV_INDEX[$table])->toMatch('/Index Cond: \(\(.*workspace_id = .*valeur = ANY/')->not->toContain('Seq Scan on ' . $table);
    }
    DB::statement('RESET ROLE');
});
