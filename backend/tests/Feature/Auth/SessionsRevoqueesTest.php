<?php

use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * L8-05 — révocation des sessions : `users.sessions_valides_depuis`.
 * Colonne NULL = aucun effet (comportement d'avant). Sinon, toute session ouverte
 * (`connecte_le` en session) ou tout jeton créé AVANT cet instant est refusé (401).
 */
function sessionsRevoqueesUtilisateur(?string $depuis = null): User
{
    $workspace = Workspace::create([
        'id' => (string) Str::uuid(),
        'slug' => 'rev-ws-' . Str::random(6),
        'name' => 'Espace révocation',
    ]);

    $user = User::create([
        'id' => (string) Str::uuid(),
        'email' => 'rev-' . Str::random(6) . '@example.test',
        'name' => 'Compte fictif',
        'password_hash' => Hash::make('MotDePasseFictif12345!'),
        'current_workspace_id' => $workspace->id,
    ]);
    DB::table('users')->where('id', $user->id)->update(['sessions_valides_depuis' => $depuis]);

    return $user->fresh();
}

beforeEach(function () {
    $domaine = trim((string) (array_values(array_filter((array) config('sanctum.stateful')))[0] ?? 'localhost'));
    $this->domaineStateful = 'https://' . $domaine;
    $this->withServerVariables(['REMOTE_ADDR' => '10.' . random_int(0, 255) . '.' . random_int(0, 255) . '.' . random_int(1, 254)]);
});

function sessionOuverteLe(mixed $test, User $user, ?string $connecteLe): mixed
{
    $session = ['_token' => 'jeton-csrf-fictif'];
    if ($connecteLe !== null) {
        $session['connecte_le'] = strtotime($connecteLe);
    }

    return $test->withHeader('Origin', $test->domaineStateful)
        ->withSession($session)
        ->actingAs($user, 'web');
}

test('session ouverte avant sessions_valides_depuis : 401', function () {
    $user = sessionsRevoqueesUtilisateur('2026-12-22 12:00:00+00');
    sessionOuverteLe($this, $user, '2026-12-22 11:00:00+00')->getJson('/api/v1/auth/me')->assertUnauthorized();
});

test('session sans connecte_le alors que la colonne est posée : 401', function () {
    $user = sessionsRevoqueesUtilisateur('2026-12-22 12:00:00+00');
    sessionOuverteLe($this, $user, null)->getJson('/api/v1/auth/me')->assertUnauthorized();
});

test('session ouverte après sessions_valides_depuis : 200', function () {
    $user = sessionsRevoqueesUtilisateur('2026-12-22 12:00:00+00');
    sessionOuverteLe($this, $user, '2026-12-22 13:00:00+00')->getJson('/api/v1/auth/me')->assertOk();
});

test('colonne NULL : aucun effet, même sans connecte_le', function () {
    $user = sessionsRevoqueesUtilisateur(null);
    sessionOuverteLe($this, $user, null)->getJson('/api/v1/auth/me')->assertOk();
});

test('jeton créé avant sessions_valides_depuis : 401 ; créé après : 200', function () {
    $user = sessionsRevoqueesUtilisateur('2026-12-22 12:00:00+00');
    $ancien = $user->createToken('ancien')->plainTextToken;
    $recent = $user->createToken('recent')->plainTextToken;
    $id = explode('|', $recent)[0];
    DB::table('personal_access_tokens')->where('id', explode('|', $ancien)[0])->update(['created_at' => '2026-12-22 11:00:00+00']);
    DB::table('personal_access_tokens')->where('id', $id)->update(['created_at' => '2026-12-22 13:00:00+00']);

    $this->withToken($ancien)->getJson('/api/v1/auth/me')->assertUnauthorized();
    $this->app['auth']->forgetGuards();
    $this->withToken($recent)->getJson('/api/v1/auth/me')->assertOk();
});

test('jeton avec colonne NULL : aucun effet', function () {
    $user = sessionsRevoqueesUtilisateur(null);
    $this->withToken($user->createToken('t')->plainTextToken)->getJson('/api/v1/auth/me')->assertOk();
});

test('compte en corbeille : 401', function () {
    $user = sessionsRevoqueesUtilisateur(null);
    $jeton = $user->createToken('t')->plainTextToken;
    DB::table('users')->where('id', $user->id)->update(['deleted_at' => now()]);

    $this->withToken($jeton)->getJson('/api/v1/auth/me')->assertUnauthorized();
});

test('la connexion pose connecte_le en session', function () {
    $user = sessionsRevoqueesUtilisateur(null);
    $avant = time();
    $this->withHeader('Origin', $this->domaineStateful)
        ->withSession(['_token' => 'jeton-csrf-fictif'])
        ->withHeader('X-CSRF-TOKEN', 'jeton-csrf-fictif')
        ->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'MotDePasseFictif12345!'])
        ->assertOk();

    expect((int) session('connecte_le'))->toBeGreaterThanOrEqual($avant);
});

test('migration : colonne nullable, down() inerte', function () {
    expect(Schema::hasColumn('users', 'sessions_valides_depuis'))->toBeTrue();
    $migration = require database_path('migrations/2026_12_22_000720_users_sessions_valides_depuis.php');
    $migration->up();
    $migration->down();
    expect(Schema::hasColumn('users', 'sessions_valides_depuis'))->toBeTrue();
});
