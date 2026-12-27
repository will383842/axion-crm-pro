<?php

/**
 * Mémoire durable des requêtes signées (1/2) : la table `canaux_requetes_vues`. Aucun code ne l'écrit encore.
 * Forme, unicité, contraintes, droits du rôle applicatif, migration rejouable. Empreintes de fixture seulement.
 */

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const CRV_MIGRATION = 'migrations/2026_12_27_000899_canaux_requetes_vues.php';

function crvInserer(string $canal, string $empreinte): int
{
    return DB::affectingStatement(
        "INSERT INTO canaux_requetes_vues (canal, empreinte, expire_le) VALUES (?, ?, now() + interval '10 minutes') ON CONFLICT (canal, empreinte) DO NOTHING",
        [$canal, $empreinte],
    );
}

/** Code SQLSTATE rendu par la base, ou null si l'écriture passe ; la transaction de l'essai reste utilisable. */
function crvRefus(string $canal, string $empreinte): ?string
{
    try {
        DB::transaction(fn () => crvInserer($canal, $empreinte));
    } catch (QueryException $e) {
        return (string) $e->getCode();
    }

    return null;
}

test('trois colonnes obligatoires, et rien d’autre : ni corps, ni adresse, ni espace de travail', function () {
    $colonnes = DB::select("SELECT column_name AS nom, data_type AS type, is_nullable AS nul FROM information_schema.columns
        WHERE table_schema = 'public' AND table_name = 'canaux_requetes_vues' ORDER BY ordinal_position");

    expect(array_map(fn ($c) => [$c->nom, $c->type, $c->nul], $colonnes))->toBe([
        ['canal', 'character varying', 'NO'],
        ['empreinte', 'character', 'NO'],
        ['expire_le', 'timestamp with time zone', 'NO'],
    ]);
});

test('une même empreinte n’entre qu’une fois par canal', function () {
    $empreinte = hash('sha256', 'crv-1');

    expect(crvInserer('canal-a', $empreinte))->toBe(1)
        ->and(crvInserer('canal-a', $empreinte))->toBe(0)
        ->and(crvInserer('canal-b', $empreinte))->toBe(1)
        ->and(crvInserer('canal-a', hash('sha256', 'crv-2')))->toBe(1)
        ->and(DB::table('canaux_requetes_vues')->count())->toBe(3);
});

test('seule une empreinte SHA-256 en minuscules est admise, avec un canal nommé', function () {
    expect(crvRefus('canal-a', str_repeat('Z', 64)))->toBe('23514')
        ->and(crvRefus('canal-a', 'abc'))->toBe('23514')
        ->and(crvRefus('', hash('sha256', 'crv')))->toBe('23514')
        ->and(crvRefus('canal-a', hash('sha256', 'crv')))->toBeNull();
});

test('un index sert le retrait des lignes expirées', function () {
    $index = DB::select("SELECT indexdef FROM pg_indexes WHERE schemaname = 'public' AND tablename = 'canaux_requetes_vues'");

    expect(implode("\n", array_column($index, 'indexdef')))->toContain('(canal, empreinte)')->toContain('(expire_le)');
});

test('le rôle applicatif lit, ajoute et retire ; il ne modifie ni ne vide', function () {
    $role = (string) config('database.connections.pgsql_app.username');
    $droit = fn (string $d): bool => (bool) DB::selectOne('SELECT has_table_privilege(?, ?, ?) AS a', [$role, 'public.canaux_requetes_vues', $d])->a;

    expect(array_map($droit, ['SELECT', 'INSERT', 'DELETE']))->toBe([true, true, true])
        ->and(array_map($droit, ['UPDATE', 'TRUNCATE', 'REFERENCES', 'TRIGGER']))->toBe([false, false, false, false]);
});

test('la migration se rejoue sans rien perdre, et son retour est réel', function () {
    $migration = require database_path(CRV_MIGRATION);
    crvInserer('canal-a', hash('sha256', 'crv'));

    $migration->up();
    expect(DB::table('canaux_requetes_vues')->count())->toBe(1);

    $migration->down();
    expect(DB::selectOne("SELECT to_regclass('public.canaux_requetes_vues') AS t")->t)->toBeNull();

    $migration->up();
    expect(crvInserer('canal-a', hash('sha256', 'crv')))->toBe(1);
});
