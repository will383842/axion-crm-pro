<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/* Migration `2026_12_30_000906` : colonne `famille_id`, droit d'écriture à la création seulement, index ; pose rejouable, retour réel. */
function fcsMigration(): object
{
    return require database_path('migrations/2026_12_30_000906_envoi_campagnes_famille.php');
}

/** @return array{bool, bool} [colonne présente, index valide] */
function fcsEtat(): array
{
    return [
        DB::selectOne("SELECT 1 AS x FROM information_schema.columns WHERE table_name = 'envoi_campagnes' AND column_name = 'famille_id' AND is_nullable = 'YES' AND column_default IS NULL") !== null,
        (bool) (DB::selectOne("SELECT indisvalid AS ok FROM pg_index WHERE indexrelid = to_regclass('idx_envoi_campagnes_famille')")->ok ?? false),
    ];
}

/** @return list<string> droits du rôle applicatif sur la colonne */
function fcsDroits(): array
{
    $role = (string) config('database.connections.pgsql_app.username');

    return array_values(array_filter(['SELECT', 'INSERT', 'UPDATE'], static fn (string $d): bool => (bool) DB::selectOne("SELECT has_column_privilege(?, 'envoi_campagnes', 'famille_id', ?) AS oui", [$role, $d])->oui));
}

test('pose rejouable, droits de lecture et de création seulement, retour réel, délai de la connexion rendu', function () {
    $delai = DB::selectOne('SHOW lock_timeout')->lock_timeout;
    fcsMigration()->up();
    expect(fcsEtat())->toBe([true, true])->and(fcsDroits())->toBe(['SELECT', 'INSERT'])->and(DB::selectOne('SHOW lock_timeout')->lock_timeout)->toBe($delai);

    fcsMigration()->down();
    expect(fcsEtat())->toBe([false, false]);

    fcsMigration()->up();
    expect(fcsEtat())->toBe([true, true])->and(fcsDroits())->toBe(['SELECT', 'INSERT']);
});

test('une transaction ouverte ailleurs, sans lien avec la table, n\'empêche ni la pose ni le retour', function () {
    DB::rollBack(); // `CONCURRENTLY` est interdit dans une transaction ; la base est seulement migrée, aucune donnée semée
    expect(DB::transactionLevel())->toBe(0);
    $c = config('database.connections.pgsql');
    $tiers = new PDO(sprintf('pgsql:host=%s;port=%s;dbname=%s', $c['host'], $c['port'], $c['database']), $c['username'], $c['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $tiers->exec('BEGIN ISOLATION LEVEL REPEATABLE READ');
    $tiers->query('SELECT count(*) FROM migrations')->fetchAll();
    $migration = fcsMigration();
    $migration->attente = '500ms';
    try {
        $debut = microtime(true);
        $migration->down();
        expect(fcsEtat())->toBe([false, false]);
        $migration->up();

        expect(fcsEtat())->toBe([true, true])->and(microtime(true) - $debut)->toBeLessThan(5.0)
            ->and($tiers->query('SELECT 1')->fetchColumn())->toBe(1); // ni annulée, ni terminée
    } finally {
        $tiers = null;
        fcsMigration()->up();
    }
});
