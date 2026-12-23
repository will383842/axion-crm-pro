<?php

/**
 * V3-20 — les index partiels de la sélection des fiches à enrichir (`PerimetreEnrichissement`).
 *
 * Le plan est lu sur les VRAIES requêtes de la classe, sous le rôle de production (`axion_app`, sécurité par
 * espace forcée), balayage séquentiel PERMIS et table assez grande pour qu'il soit un choix. Si le périmètre
 * change sans son index, le plan change et ce test rougit. Données FICTIVES (dépôt public).
 */

use App\Crm\Sites\PerimetreEnrichissement as P;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\StatistiquesPlanStables;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const EI_MIGRATION = 'migrations/2026_12_22_000860_index_partiel_enrichissement.php';

/** Index attendu pour chaque lot. */
const EI_INDEX_DU_LOT = [
    1 => 'idx_companies_enrichissement_lot_1',
    2 => 'idx_companies_enrichissement_lots_2_a_6',
    3 => 'idx_companies_enrichissement_lots_2_a_6',
    4 => 'idx_companies_enrichissement_lots_2_a_6',
    5 => 'idx_companies_enrichissement_lots_2_a_6',
    6 => 'idx_companies_enrichissement_lots_2_a_6',
    7 => 'idx_companies_enrichissement_lot_7',
];

/** @return array<string, string> index présents et VALIDES => définition */
function eiIndex(): array
{
    return DB::table('pg_index as i')->join('pg_class as c', 'c.oid', '=', 'i.indexrelid')
        ->where('i.indisvalid', true)->whereIn('c.relname', array_values(EI_INDEX_DU_LOT))
        ->orderBy('c.relname')->selectRaw('c.relname, pg_get_indexdef(i.indexrelid) AS def')->pluck('def', 'relname')->all();
}

/** @param  array{0: string, 1: list<mixed>}  $requete */
function eiPlan(Connection $connexion, array $requete): string
{
    $lignes = $connexion->select('EXPLAIN ' . $requete[0], $requete[1]);

    return implode("\n", array_map(static fn (stdClass $l): string => (string) $l->{'QUERY PLAN'}, $lignes));
}

/** 20 000 fiches fictives, toutes tranches, dont les deux tiers hors périmètre. */
function eiPeupler(Connection $connexion, string $espace): void
{
    $connexion->insert('INSERT INTO workspaces (id, slug, name) VALUES (?, ?, ?)', [$espace, 'zz-ei-' . Str::random(6), 'ZZ index']);
    $connexion->insert("INSERT INTO companies (workspace_id, siren, denomination, effectif_range, region_code, discovery_source, enriched_at)
        SELECT ?, (944000000 + n)::text, 'ZZ index ' || n,
               (ARRAY['53', '11', '21', '03', '02', '01', '00', 'NN', 'NN', 'NN', NULL])[1 + n % 11],
               (ARRAY['84', '11', '93', NULL])[1 + n % 4], 'insee', CASE WHEN n % 3 > 0 THEN now() END
          FROM generate_series(1, 20000) n", [$espace]);
}

it('pose trois index partiels valides, disjoints par tranche, dans l\'ordre de traitement', function () {
    $definitions = eiIndex();
    expect(array_keys($definitions))->toEqualCanonicalizing(array_values(array_unique(EI_INDEX_DU_LOT)));
    foreach ($definitions as $definition) {
        expect($definition)->toContain('(workspace_id, effectif_range DESC NULLS LAST, (')->toContain('), id) WHERE')
            ->toContain('enriched_at IS NULL')->toContain("'" . P::MARQUEUR . "'");
    }
});

it('se rejoue, recrée un index resté invalide, et son retour ne retire que ces trois index', function () {
    $m = require database_path(EI_MIGRATION);
    $noms = array_values(array_unique(EI_INDEX_DU_LOT));
    $autres = static fn (): int => DB::table('pg_indexes')->where('schemaname', 'public')->whereNotIn('indexname', $noms)->count();
    $avant = $autres();
    expect($m->withinTransaction)->toBeFalse(); // CONCURRENTLY est refusé dans une transaction

    DB::statement('UPDATE pg_index SET indisvalid = false WHERE indexrelid = ?::regclass', ['public.' . $noms[0]]);
    expect(eiIndex())->toHaveCount(2);
    $m->up();
    $m->up();
    expect(eiIndex())->toHaveCount(3);

    $m->down();
    expect(eiIndex())->toBe([])->and($autres())->toBe($avant);
    $m->up();
    expect(eiIndex())->toHaveCount(3);
});

it('sous axion_app : chaque lot est lu par son index, déjà trié, sans parcourir la table', function () {
    // Connexion propriétaire, hors de la transaction du test : les statistiques posées sont rendues à la fin.
    $proprietaire = DB::connection('pgsql_owner');
    $espace = (string) Str::uuid();
    $role = (string) config('database.connections.pgsql_app.username');

    try {
        [$avec, $sans] = StatistiquesPlanStables::figer($proprietaire, ['companies'], function () use ($proprietaire, $espace, $role): array {
            $proprietaire->beginTransaction();
            try {
                eiPeupler($proprietaire, $espace);
                StatistiquesPlanStables::analyser($proprietaire, ['companies']);
                $proprietaire->select('SELECT set_config(?, ?, true)', ['app.current_workspace_id', $espace]);
                $lire = static function () use ($proprietaire, $espace, $role): array {
                    $proprietaire->statement('SET LOCAL ROLE ' . $role);
                    $r = $proprietaire->selectOne('SELECT rolsuper, rolbypassrls FROM pg_roles WHERE rolname = current_user');
                    expect($r->rolsuper)->toBeFalse()->and($r->rolbypassrls)->toBeFalse();
                    $plans = [];
                    foreach (P::LOTS as $lot) {
                        $plans[$lot] = [eiPlan($proprietaire, P::selectionSql($espace, $lot, 40)), eiPlan($proprietaire, P::compteSql($espace, $lot))];
                    }
                    $proprietaire->statement('RESET ROLE');

                    return $plans;
                };
                $avec = $lire();
                // TÉMOIN : les mêmes requêtes sans ces index (annulé avec la transaction).
                foreach (array_unique(EI_INDEX_DU_LOT) as $nom) {
                    $proprietaire->statement('DROP INDEX public.' . $nom);
                }

                return [$avec, $lire()];
            } finally {
                $proprietaire->rollBack();
            }
        }, $proprietaire);
    } finally {
        $proprietaire->disconnect();
    }

    foreach (P::LOTS as $lot) {
        [$selection, $compte] = $avec[$lot];
        expect($selection)->toContain('Index Scan using ' . EI_INDEX_DU_LOT[$lot])
            ->not->toContain('Seq Scan on companies')
            // Aucun tri : le paquet s'arrête à sa limite au lieu de lire tout le lot.
            ->not->toContain('Sort')
            ->and($compte)->toContain(EI_INDEX_DU_LOT[$lot])->not->toContain('Seq Scan on companies')
            // Sans l'index : la même requête relit la table et trie.
            ->and($sans[$lot][0])->toContain('Sort')->toContain('Seq Scan on companies');
    }
});
