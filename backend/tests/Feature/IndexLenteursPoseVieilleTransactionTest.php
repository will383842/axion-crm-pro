<?php

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/*
 * Pose de `2026_12_27_000893` pendant qu'une AUTRE connexion garde une transaction ouverte (déploiement arrêté le 27/12 : 8 minutes
 * d'attente derrière une tâche de fond sans lien avec la table). Les essais se jouent hors de la transaction de `RefreshDatabase`
 * (`CONCURRENTLY` y est interdit), ne sèment aucune donnée, ferment toujours la seconde connexion et reposent les deux index.
 */
const ILV_CONTACTS = 'idx_contacts_ws_id_desc_couvrant';
const ILV_SOCIETES = 'idx_companies_ws_site_media_verifie';

beforeEach(function () {
    DB::rollBack(); // rien n'a encore été écrit : la base est seulement migrée
    expect(DB::transactionLevel())->toBe(0);
    $c = config('database.connections.pgsql');
    $this->tiers = new PDO(sprintf('pgsql:host=%s;port=%s;dbname=%s', $c['host'], $c['port'], $c['database']), $c['username'], $c['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $this->sql = [];
    DB::listen(function ($requete): void {
        $this->sql[] = $requete->sql;
    });
});

afterEach(function () {
    $this->tiers = null; // PDO fermé : PostgreSQL annule sa transaction
    ilvJouer(ilvMigration());
    expect(ilvValides())->toBe([true, true]);
});

function ilvMigration(): object
{
    $migration = require database_path('migrations/2026_12_27_000893_index_lenteurs_contacts_medias.php');
    $migration->attente = '20s';
    $migration->attenteCourte = '1s';

    return $migration;
}

/** Joue la pose et rend ce qu'elle a écrit au journal du déploiement. */
function ilvJouer(object $migration): string
{
    ob_start();
    try {
        $migration->up();
    } finally {
        $sortie = (string) ob_get_clean();
    }

    return $sortie;
}

/** @return list<bool> les deux index existent et sont valides */
function ilvValides(): array
{
    return array_map(static fn (string $nom): bool => (bool) (DB::selectOne('SELECT indisvalid AS ok FROM pg_index WHERE indexrelid = to_regclass(?)', [$nom])->ok ?? false), [ILV_CONTACTS, ILV_SOCIETES]);
}

function ilvInvalider(string $nom): int
{
    DB::update('UPDATE pg_index SET indisvalid = false WHERE indexrelid = to_regclass(?)', [$nom]);

    return ilvOid($nom);
}

function ilvOid(string $nom): int
{
    return (int) DB::selectOne('SELECT to_regclass(?)::oid::bigint AS o', [$nom])->o;
}

/** Une transaction qui tient un instantané, sans aucun lien avec les tables indexées. */
function ilvOuvrir(PDO $tiers, string $puis = 'SELECT count(*) FROM migrations'): void
{
    $tiers->exec('BEGIN ISOLATION LEVEL REPEATABLE READ');
    $tiers->query($puis)->fetchAll();
}

/** @param list<string> $sql */
function ilvPoses(array $sql): array
{
    return array_values(array_map(static fn (string $s): bool => str_contains($s, 'CONCURRENTLY'), array_filter($sql, static fn (string $s): bool => str_starts_with($s, 'CREATE INDEX'))));
}

it('aboutit pendant qu\'une autre connexion garde une transaction ouverte, sans y toucher', function () {
    DB::statement('DROP INDEX ' . ILV_CONTACTS);
    DB::statement('DROP INDEX ' . ILV_SOCIETES);
    ilvOuvrir($this->tiers);
    usleep(1_200_000);
    $migration = ilvMigration();
    $migration->vieille = 1;

    $debut = microtime(true);
    $sortie = ilvJouer($migration);

    expect(ilvValides())->toBe([true, true])
        ->and(microtime(true) - $debut)->toBeLessThan(10.0)
        ->and(ilvPoses($this->sql))->toBe([false, false])
        ->and($this->sql)->toContain("SET lock_timeout = '1s'", "SET statement_timeout = '5min'")
        ->and($sortie)->toContain('pose sans CONCURRENTLY')
        ->and($this->tiers->query('SELECT 1')->fetchColumn())->toBe(1) // ni annulée, ni terminée
        ->and(DB::selectOne('SHOW lock_timeout')->lock_timeout)->toBe('0')
        ->and(DB::selectOne('SHOW statement_timeout')->statement_timeout)->toBe('0');
});

it('garde CONCURRENTLY sans vieille transaction, et remplace un index invalide', function () {
    $avant = ilvInvalider(ILV_CONTACTS);

    ilvJouer(ilvMigration());

    expect(ilvValides())->toBe([true, true])
        ->and(ilvOid(ILV_CONTACTS))->not->toBe($avant)
        ->and(ilvPoses($this->sql))->toBe([true, true]);
});

it('remplace un index invalide pendant une vieille transaction', function () {
    $avant = ilvInvalider(ILV_CONTACTS);
    ilvOuvrir($this->tiers);
    usleep(1_200_000);
    $migration = ilvMigration();
    $migration->vieille = 1;

    ilvJouer($migration);

    expect(ilvValides())->toBe([true, true])->and(ilvOid(ILV_CONTACTS))->not->toBe($avant);
});

it('reconstruit sur place un index invalide quand une transaction tient sa table', function () {
    ilvInvalider(ILV_SOCIETES);
    ilvOuvrir($this->tiers, 'LOCK TABLE companies IN ACCESS SHARE MODE');
    usleep(1_200_000);
    $migration = ilvMigration();
    $migration->vieille = 1;

    expect(ilvJouer($migration))->toContain('reconstruction sur place')
        ->and(ilvValides())->toBe([true, true]);
});

it('se rabat sur la pose simple quand la transaction qui fait attendre a vieilli pendant l\'attente', function () {
    DB::statement('DROP INDEX ' . ILV_CONTACTS);
    ilvOuvrir($this->tiers);
    $migration = ilvMigration();
    $migration->vieille = 2;
    $migration->attente = '3s';

    $debut = microtime(true);
    $sortie = ilvJouer($migration);

    // Une instruction en échec n'est pas vue par `DB::listen` : l'attente de la pose CONCURRENTLY se lit à sa durée.
    expect(ilvValides())->toBe([true, true])
        ->and(microtime(true) - $debut)->toBeGreaterThan(2.9)
        ->and($sortie)->toContain('pose sans CONCURRENTLY')
        ->and(ilvPoses($this->sql))->toBe([false, false]);
});

it('échoue vite et ne laisse aucun index invalide si une écriture ouverte tient la table', function () {
    DB::statement('DROP INDEX ' . ILV_CONTACTS);
    ilvOuvrir($this->tiers, 'LOCK TABLE contacts IN ROW EXCLUSIVE MODE');
    usleep(1_200_000);
    $migration = ilvMigration();
    $migration->vieille = 1;

    $debut = microtime(true);
    expect(fn () => ilvJouer($migration))->toThrow(QueryException::class, '55P03');
    expect(microtime(true) - $debut)->toBeLessThan(10.0)
        ->and(DB::selectOne('SELECT to_regclass(?) AS i', [ILV_CONTACTS])->i)->toBeNull()
        ->and(DB::selectOne('SHOW lock_timeout')->lock_timeout)->toBe('0');
});

it('2026_12_27_000895 pose l\'index des noms de la même façon : sans CONCURRENTLY derrière une vieille transaction, avec sinon', function () {
    $nom = 'idx_contacts_nom_personne_trgm';
    $valide = fn (): bool => (bool) (DB::selectOne('SELECT indisvalid AS ok FROM pg_index WHERE indexrelid = to_regclass(?)', [$nom])->ok ?? false);
    $jouer = function (int $vieille): string {
        $migration = require database_path('migrations/2026_12_27_000895_recherche_personnes_par_nom.php');
        [$migration->attente, $migration->attenteCourte, $migration->vieille] = ['20s', '1s', $vieille];

        return ilvJouer($migration);
    };

    DB::statement('DROP INDEX ' . $nom);
    ilvOuvrir($this->tiers);
    usleep(1_200_000);
    expect($jouer(1))->toContain('pose sans CONCURRENTLY')->and($valide())->toBeTrue()->and(ilvPoses($this->sql))->toBe([false]);

    $this->tiers->exec('ROLLBACK');
    $avant = ilvInvalider($nom);
    $this->sql = [];
    $jouer(60);
    expect($valide())->toBeTrue()->and(ilvOid($nom))->not->toBe($avant)->and(ilvPoses($this->sql))->toBe([true]);
});

it('2026_12_27_000895 relève les statistiques de contacts après la pose, et aboutit quand ce relevé ne passe pas', function () {
    $jouer = function (int $vieille): string {
        $migration = require database_path('migrations/2026_12_27_000895_recherche_personnes_par_nom.php');
        [$migration->attente, $migration->attenteCourte, $migration->vieille] = ['20s', '1s', $vieille];

        return ilvJouer($migration);
    };
    $jouer(60);
    expect(array_values(array_filter($this->sql, static fn (string $s): bool => str_contains($s, 'ANALYZE'))))->toBe(['ANALYZE contacts']);

    // Ce verrou laisse passer la pose sans CONCURRENTLY, pas l'ANALYZE.
    ilvOuvrir($this->tiers, 'LOCK TABLE contacts IN SHARE MODE');
    usleep(1_200_000);
    expect($jouer(1))->toContain('statistiques de contacts non relevées (55P03)')
        ->and(DB::selectOne('SHOW lock_timeout')->lock_timeout)->toBe('0')
        ->and(DB::selectOne('SHOW statement_timeout')->statement_timeout)->toBe('0');
});
