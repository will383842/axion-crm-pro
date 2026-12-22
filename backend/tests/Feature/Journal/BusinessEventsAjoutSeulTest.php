<?php

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/* CRM v2 · L8-01 — `business_events` en ajout seul + index du journal. Données fictives. */
uses(TestCase::class, RefreshDatabase::class);

/** @return array{0: string, 1: string, 2: int} espace, utilisateur, id d'un événement */
function jeEvenement(string $action = 'zz.test', ?string $ressource = '42'): array
{
    $ws = (string) Str::uuid();
    $user = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $ws, 'name' => 'Je', 'slug' => 'je-' . substr($ws, 0, 8), 'created_at' => now(), 'updated_at' => now()]);
    DB::table('users')->insert(['id' => $user, 'name' => 'Je', 'email' => 'je-' . substr($user, 0, 8) . '@example.invalid', 'password_hash' => 'x', 'created_at' => now(), 'updated_at' => now()]);
    $id = (int) DB::table('business_events')->insertGetId([
        'workspace_id' => $ws, 'actor_user_id' => $user, 'action' => $action,
        'resource_type' => 'company', 'resource_id' => $ressource, 'context' => '{"k":1}', 'created_at' => now(),
    ]);

    return [$ws, $user, $id];
}

function jeRefuse(Closure $f): bool
{
    try {
        DB::transaction($f);
    } catch (QueryException) {
        return true;
    }

    return false;
}

/** Exécute $f sous le rôle applicatif (non propriétaire), le contexte d'espace posé. */
function jeSousRoleApp(string $ws, Closure $f): mixed
{
    DB::statement('SET LOCAL ROLE "' . str_replace('"', '""', (string) config('database.connections.pgsql_app.username')) . '"');
    DB::statement("SELECT set_config('app.current_workspace_id', ?, true)", [$ws]);
    try {
        return $f();
    } finally {
        DB::statement('RESET ROLE');
    }
}

test('DELETE et TRUNCATE sont refusés', function () {
    [$ws, , $id] = jeEvenement();
    expect(jeRefuse(fn () => DB::statement('DELETE FROM business_events WHERE id = ?', [$id])))->toBeTrue()
        ->and(jeRefuse(fn () => DB::statement('TRUNCATE business_events')))->toBeTrue()
        ->and(DB::table('business_events')->where('workspace_id', $ws)->count())->toBe(1);
});

test('UPDATE de action, resource_type, context ou created_at est refusé', function () {
    [, , $id] = jeEvenement();
    foreach (["action = 'zz.autre'", "resource_type = 'contact'", "context = '{}'", "created_at = created_at + interval '1 second'"] as $set) {
        expect(jeRefuse(fn () => DB::statement("UPDATE business_events SET {$set} WHERE id = ?", [$id])))->toBeTrue($set);
    }
    expect(DB::table('business_events')->where('id', $id)->value('action'))->toBe('zz.test');
});

test('UPDATE de resource_id seul est accepté (fusion et défusion)', function () {
    [, , $id] = jeEvenement();
    expect(DB::update("UPDATE business_events SET resource_id = '99' WHERE id = ?", [$id]))->toBe(1)
        ->and(DB::update("UPDATE business_events SET resource_id = '42' WHERE id = ?", [$id]))->toBe(1)
        ->and(DB::table('business_events')->where('id', $id)->value('resource_id'))->toBe('42');
});

test('actor_user_id vers NULL est accepté, toute autre valeur est refusée', function () {
    [, $user, $id] = jeEvenement();
    $autre = (string) Str::uuid();
    DB::table('users')->insert(['id' => $autre, 'name' => 'Je2', 'email' => 'je2-' . substr($autre, 0, 8) . '@example.invalid', 'password_hash' => 'x', 'created_at' => now(), 'updated_at' => now()]);
    expect(jeRefuse(fn () => DB::statement('UPDATE business_events SET actor_user_id = ? WHERE id = ?', [$autre, $id])))->toBeTrue()
        ->and(DB::update('UPDATE business_events SET actor_user_id = NULL WHERE id = ?', [$id]))->toBe(1);
    // Un acteur déjà NULL ne peut pas être « réattribué ».
    expect(jeRefuse(fn () => DB::statement('UPDATE business_events SET actor_user_id = ? WHERE id = ?', [$user, $id])))->toBeTrue();
});

test('la suppression d’un compte met l’acteur à NULL sans casser le déclencheur', function () {
    [, $user, $id] = jeEvenement();
    DB::table('users')->where('id', $user)->delete();
    expect(DB::table('business_events')->where('id', $id)->value('actor_user_id'))->toBeNull();
});

test('les mêmes garanties tiennent sous le rôle applicatif', function () {
    [$ws, , $id] = jeEvenement();
    expect(jeRefuse(fn () => jeSousRoleApp($ws, fn () => DB::statement('DELETE FROM business_events WHERE id = ?', [$id]))))->toBeTrue()
        ->and(jeRefuse(fn () => jeSousRoleApp($ws, fn () => DB::statement("UPDATE business_events SET action = 'x' WHERE id = ?", [$id]))))->toBeTrue();
    $n = DB::transaction(fn () => jeSousRoleApp($ws, fn () => DB::update("UPDATE business_events SET resource_id = '7' WHERE id = ?", [$id])));
    expect($n)->toBe(1);
});

test('l’index du journal existe, en ordre décroissant, et la fonction fixe son search_path', function () {
    $def = (string) DB::selectOne("SELECT indexdef FROM pg_indexes WHERE schemaname = 'public' AND indexname = 'idx_business_events_journal'")?->indexdef;
    expect($def)->toContain('(workspace_id, created_at DESC, id DESC)');
    $conf = (string) DB::selectOne("SELECT array_to_string(proconfig, ',') AS c FROM pg_proc WHERE proname = 'business_events_ajout_seul'")?->c;
    expect($conf)->toContain('search_path=pg_catalog, public');
});
