<?php

use App\Models\User;
use App\Models\Workspace;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/* CRM v2 · L8-06 — « déconnecter partout » (soi, tiers) et fermeture de compte. Données fictives. */
uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-22 12:00:00', 'UTC'));
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->espace = Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'ws-l806', 'name' => 'WS', 'settings' => []]);
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->espace->id);
    $this->domaine = 'https://' . trim((string) (array_values(array_filter((array) config('sanctum.stateful')))[0] ?? 'localhost'));
    $this->withServerVariables(['REMOTE_ADDR' => '10.20.30.40']);
});

afterEach(fn () => Carbon::setTestNow());

function l806Compte(string $espaceId, string $role): User
{
    $u = User::create([
        'id' => (string) Str::uuid(), 'email' => Str::uuid() . '@example.test', 'name' => 'Personne factice',
        'password_hash' => Hash::make('MotDePasseDeTest12345!'), 'current_workspace_id' => $espaceId,
        'first_login_completed_at' => now(),
    ]);
    setPermissionsTeamId($espaceId);
    $u->assignRole($role);
    l806Appartenance($u, $espaceId, $role);

    return $u;
}

function l806Session(mixed $t, User $u, string $connecteLe): mixed
{
    return $t->withHeader('Origin', $t->domaine)
        ->withSession(['_token' => 'csrf-fictif', 'connecte_le' => strtotime($connecteLe)])
        ->actingAs($u, 'web');
}

function l806Jetons(User $u): int
{
    return DB::table('personal_access_tokens')->where('tokenable_id', $u->id)->count();
}

test('soi : les autres jetons tombent, la session courante survit', function () {
    $moi = l806Compte($this->espace->id, 'operator');
    $moi->createToken('autre-appareil');
    Carbon::setTestNow(Carbon::parse('2026-12-22 12:30:00', 'UTC'));

    l806Session($this, $moi, '2026-12-22 11:00:00+00')->postJson('/api/v1/auth/sessions/fermer-toutes')->assertOk();

    expect(l806Jetons($moi))->toBe(0)
        ->and($moi->fresh()->sessions_valides_depuis)->not->toBeNull();
    // la session courante porte maintenant une marque postérieure à la révocation
    expect(session('connecte_le'))->toBeGreaterThan(now()->getTimestamp());
});

test('soi : une session plus ancienne est refusée ensuite', function () {
    $moi = l806Compte($this->espace->id, 'operator');
    l806Session($this, $moi, '2026-12-22 11:00:00+00')->postJson('/api/v1/auth/sessions/fermer-toutes')->assertOk();

    $this->flushSession();
    Auth::forgetGuards(); // le garde garde l'utilisateur de la 1re requête
    l806Session($this, $moi->fresh(), '2026-12-22 11:30:00+00')->getJson('/api/v1/auth/me')->assertUnauthorized();
});

test('soi : non authentifié → 401', function () {
    $this->postJson('/api/v1/auth/sessions/fermer-toutes')->assertUnauthorized();
});

test('tiers du même espace : ses jetons tombent, une ligne de journal sans IP', function () {
    $admin = l806Compte($this->espace->id, 'admin');
    $cible = l806Compte($this->espace->id, 'viewer');
    $cible->createToken('t1');
    $cible->createToken('t2');

    $this->actingAs($admin)->postJson('/api/v1/users/' . $cible->id . '/sessions/fermer')->assertOk();

    expect(l806Jetons($cible))->toBe(0)
        ->and($cible->fresh()->sessions_valides_depuis)->not->toBeNull();
    $l = DB::table('business_events')->where('action', 'sessions.fermees')->get();
    expect($l)->toHaveCount(1)
        ->and($l[0]->resource_id)->toBe((string) $cible->id)
        ->and($l[0]->actor_user_id)->toBe((string) $admin->id)
        ->and((string) $l[0]->context)->not->toContain('10.20.30.40');
});

test('tiers d’un autre espace : 404, rien n’est révoqué', function () {
    $autre = Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'ws-l806b', 'name' => 'B', 'settings' => []]);
    $etranger = l806Compte($autre->id, 'viewer');
    $etranger->createToken('t');
    $admin = l806Compte($this->espace->id, 'admin');

    $this->actingAs($admin)->postJson('/api/v1/users/' . $etranger->id . '/sessions/fermer')->assertNotFound();

    expect(l806Jetons($etranger))->toBe(1);
});

test('owner par un admin : 403, rien n’est révoqué', function () {
    $owner = l806Compte($this->espace->id, 'owner');
    $owner->createToken('t');
    $admin = l806Compte($this->espace->id, 'admin');

    $this->actingAs($admin)->postJson('/api/v1/users/' . $owner->id . '/sessions/fermer')->assertForbidden();

    expect(l806Jetons($owner))->toBe(1);
});

test('sans users.manage : 403', function () {
    $cible = l806Compte($this->espace->id, 'viewer');
    $this->actingAs(l806Compte($this->espace->id, 'operator'))
        ->postJson('/api/v1/users/' . $cible->id . '/sessions/fermer')->assertForbidden();
});

test('journal en échec : 503 et rien n’est révoqué', function () {
    $admin = l806Compte($this->espace->id, 'admin');
    $cible = l806Compte($this->espace->id, 'viewer');
    $cible->createToken('t');
    DB::unprepared(<<<'SQL'
        CREATE FUNCTION zz_l806_echec() RETURNS trigger AS $f$ BEGIN RAISE EXCEPTION 'journal simulé en échec'; END $f$ LANGUAGE plpgsql;
        CREATE TRIGGER zz_l806 BEFORE INSERT ON business_events FOR EACH ROW EXECUTE FUNCTION zz_l806_echec();
    SQL);

    $this->actingAs($admin)->postJson('/api/v1/users/' . $cible->id . '/sessions/fermer')->assertStatus(503);

    expect(l806Jetons($cible))->toBe(1)
        ->and($cible->fresh()->sessions_valides_depuis)->toBeNull();
});

test('fermeture de compte : les jetons sont révoqués', function () {
    $admin = l806Compte($this->espace->id, 'admin');
    $cible = l806Compte($this->espace->id, 'viewer');
    $cible->createToken('t');

    $this->actingAs($admin)->deleteJson('/api/v1/users/' . $cible->id)->assertOk();

    expect(l806Jetons($cible))->toBe(0);
    expect(DB::table('business_events')->where('action', 'compte.ferme')->count())->toBe(1)
        ->and(DB::table('business_events')->where('action', 'sessions.fermees')->count())->toBe(0);
});

/* Correctifs de relecture L8-06 : cloisonnement et geste « soi ». */

function l806Appartenance(User $u, string $espaceId, string $role): void
{
    DB::table('user_workspaces')->insertOrIgnore([
        'user_id' => $u->id, 'workspace_id' => $espaceId, 'role_slug' => $role,
        'invited_at' => now(), 'joined_at' => now(), 'revoked_at' => null,
    ]);
}

test('tiers sans espace courant : 404, rien n’est révoqué', function () {
    $admin = l806Compte($this->espace->id, 'admin');
    $cible = l806Compte($this->espace->id, 'viewer');
    DB::table('users')->where('id', $cible->id)->update(['current_workspace_id' => null]);
    $cible->createToken('t');

    $this->actingAs($admin)->postJson('/api/v1/users/' . $cible->id . '/sessions/fermer')->assertNotFound();

    expect(l806Jetons($cible))->toBe(1)
        ->and($cible->fresh()->sessions_valides_depuis)->toBeNull()
        ->and(DB::table('business_events')->where('action', 'sessions.fermees')->count())->toBe(0);
});

test('tiers multi-espaces, owner ailleurs : 403, rien n’est révoqué', function () {
    $autre = Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'ws-l806c', 'name' => 'C', 'settings' => []]);
    $admin = l806Compte($this->espace->id, 'admin');
    $cible = l806Compte($this->espace->id, 'viewer');
    l806Appartenance($cible, $this->espace->id, 'viewer');
    l806Appartenance($cible, $autre->id, 'owner');
    $cible->createToken('t');

    $this->actingAs($admin)->postJson('/api/v1/users/' . $cible->id . '/sessions/fermer')->assertForbidden();

    expect(l806Jetons($cible))->toBe(1)
        ->and($cible->fresh()->sessions_valides_depuis)->toBeNull()
        ->and(DB::table('business_events')->where('action', 'sessions.fermees')->count())->toBe(0);
});

test('tiers multi-espaces dont l’appartenance ailleurs est révoquée : accepté', function () {
    $autre = Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'ws-l806d', 'name' => 'D', 'settings' => []]);
    $admin = l806Compte($this->espace->id, 'admin');
    $cible = l806Compte($this->espace->id, 'viewer');
    l806Appartenance($cible, $this->espace->id, 'viewer');
    l806Appartenance($cible, $autre->id, 'viewer');
    DB::table('user_workspaces')->where('user_id', $cible->id)->where('workspace_id', $autre->id)->update(['revoked_at' => now()]);
    $cible->createToken('t');

    $this->actingAs($admin)->postJson('/api/v1/users/' . $cible->id . '/sessions/fermer')->assertOk();

    expect(l806Jetons($cible))->toBe(0);
});

test('tiers : appartenance révoquée dans l’espace courant → 404', function () {
    $admin = l806Compte($this->espace->id, 'admin');
    $cible = l806Compte($this->espace->id, 'viewer');
    l806Appartenance($cible, $this->espace->id, 'viewer');
    DB::table('user_workspaces')->where('user_id', $cible->id)->update(['revoked_at' => now()]);
    $cible->createToken('t');

    $this->actingAs($admin)->postJson('/api/v1/users/' . $cible->id . '/sessions/fermer')->assertNotFound();

    expect(l806Jetons($cible))->toBe(1);
});

test('soi par la route tiers : mes autres jetons tombent, le journal dit « soi »', function () {
    $moi = l806Compte($this->espace->id, 'admin');
    $moi->createToken('autre');

    $this->actingAs($moi)->postJson('/api/v1/users/' . $moi->id . '/sessions/fermer')->assertOk();

    expect(l806Jetons($moi))->toBe(0);
    $l = DB::table('business_events')->where('action', 'sessions.fermees')->get();
    expect($l)->toHaveCount(1)
        ->and((string) $l[0]->context)->toContain('soi');
});

test('soi : le jeton courant survit, les autres tombent', function () {
    $moi = l806Compte($this->espace->id, 'operator');
    $a = $moi->createToken('courant')->plainTextToken;
    $moi->createToken('b');
    Carbon::setTestNow(Carbon::parse('2026-12-22 12:30:00', 'UTC'));

    $this->withToken($a)->postJson('/api/v1/auth/sessions/fermer-toutes')->assertOk()->assertJsonPath('fermees', 1);

    expect(l806Jetons($moi))->toBe(1);
    Auth::forgetGuards();
    $this->withToken($a)->getJson('/api/v1/auth/me')->assertOk();
});

test('soi : la session courante reste utilisable à la requête suivante', function () {
    $moi = l806Compte($this->espace->id, 'operator');
    l806Session($this, $moi, '2026-12-22 11:00:00+00')->postJson('/api/v1/auth/sessions/fermer-toutes')->assertOk();
    $marque = session('connecte_le');

    Auth::forgetGuards();
    $this->flushSession();
    $this->withHeader('Origin', $this->domaine)
        ->withSession(['_token' => 'csrf-fictif', 'connecte_le' => $marque])
        ->actingAs($moi->fresh(), 'web')->getJson('/api/v1/auth/me')->assertOk();
});

test('soi : une ligne de journal « soi », sans IP', function () {
    $moi = l806Compte($this->espace->id, 'operator');
    l806Session($this, $moi, '2026-12-22 11:00:00+00')->postJson('/api/v1/auth/sessions/fermer-toutes')->assertOk();

    $l = DB::table('business_events')->where('action', 'sessions.fermees')->get();
    expect($l)->toHaveCount(1)
        ->and($l[0]->resource_id)->toBe((string) $moi->id)
        ->and((string) $l[0]->context)->toContain('soi')
        ->and((string) $l[0]->context)->not->toContain('10.20.30.40');
});

test('soi : journal en échec → 503 et rien n’est révoqué', function () {
    $moi = l806Compte($this->espace->id, 'operator');
    $moi->createToken('autre');
    DB::unprepared(<<<'SQL'
        CREATE FUNCTION zz_l806_echec() RETURNS trigger AS $f$ BEGIN RAISE EXCEPTION 'journal simulé en échec'; END $f$ LANGUAGE plpgsql;
        CREATE TRIGGER zz_l806 BEFORE INSERT ON business_events FOR EACH ROW EXECUTE FUNCTION zz_l806_echec();
    SQL);

    l806Session($this, $moi, '2026-12-22 11:00:00+00')->postJson('/api/v1/auth/sessions/fermer-toutes')->assertStatus(503);

    expect(l806Jetons($moi))->toBe(1)
        ->and($moi->fresh()->sessions_valides_depuis)->toBeNull();
});

test('tiers : current_workspace_id = espace mais aucune ligne user_workspaces → 404, rien n’est révoqué', function () {
    $admin = l806Compte($this->espace->id, 'admin');
    $cible = l806Compte($this->espace->id, 'viewer');
    DB::table('user_workspaces')->where('user_id', $cible->id)->delete();
    $cible->createToken('t');

    $this->actingAs($admin)->postJson('/api/v1/users/' . $cible->id . '/sessions/fermer')->assertNotFound();

    expect(l806Jetons($cible))->toBe(1)
        ->and($cible->fresh()->sessions_valides_depuis)->toBeNull()
        ->and(DB::table('business_events')->where('action', 'sessions.fermees')->count())->toBe(0);
});

/* Preuves demandées par les gardes de permission : route « soi » sans permission, route « tiers » d'administration. */

test('soi : la route ne peut pas toucher un autre compte, même désigné dans la requête', function () {
    $moi = l806Compte($this->espace->id, 'owner'); // le rôle le plus fort : ce n'est pas le droit qui retient
    $voisin = l806Compte($this->espace->id, 'viewer');
    $moi->createToken('mien');
    $voisin->createToken('sien');
    $id = (string) $voisin->id;

    $designe = ['user' => $id, 'user_id' => $id, 'id' => $id, 'tokenable_id' => $id, 'email' => $voisin->email];
    l806Session($this, $moi, '2026-12-22 11:00:00+00')
        ->postJson('/api/v1/auth/sessions/fermer-toutes?' . http_build_query($designe), $designe)
        ->assertOk()->assertJsonPath('fermees', 1);

    expect(l806Jetons($moi))->toBe(0)
        ->and(l806Jetons($voisin))->toBe(1)
        ->and($voisin->fresh()->sessions_valides_depuis)->toBeNull()
        ->and(DB::table('business_events')->where('action', 'sessions.fermees')->pluck('resource_id')->all())->toBe([(string) $moi->id]);
    // Aucun identifiant de compte ne peut entrer par l'adresse.
    $route = Route::getRoutes()->match(Request::create('/api/v1/auth/sessions/fermer-toutes', 'POST'));
    expect($route->parameterNames())->toBe([]);
    $this->postJson('/api/v1/auth/sessions/fermer-toutes/' . $id)->assertNotFound();
});

test('tiers : la route exige users.manage, et un rôle sans ce droit ne révoque rien', function (string $role) {
    $cible = l806Compte($this->espace->id, 'viewer');
    $cible->createToken('t');

    $route = Route::getRoutes()->match(Request::create('/api/v1/users/' . $cible->id . '/sessions/fermer', 'POST'));
    expect($route->gatherMiddleware())->toContain('auth:sanctum', 'workspace', 'permission:users.manage');

    $this->actingAs(l806Compte($this->espace->id, $role))
        ->postJson('/api/v1/users/' . $cible->id . '/sessions/fermer')->assertForbidden();

    expect(l806Jetons($cible))->toBe(1)
        ->and($cible->fresh()->sessions_valides_depuis)->toBeNull();
})->with(['operator', 'viewer']);
