<?php

use App\Http\Middleware\SessionsRevoquees;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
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
    // Instants nettement séparés, écrits dans le fuseau de l'application (la colonne n'en porte pas).
    $depuis = now()->subHour();
    $user = sessionsRevoqueesUtilisateur($depuis->toDateTimeString());
    $ancien = $user->createToken('ancien')->plainTextToken;
    $recent = $user->createToken('recent')->plainTextToken;
    DB::table('personal_access_tokens')->where('id', explode('|', $ancien)[0])->update(['created_at' => now()->subHours(3)]);
    DB::table('personal_access_tokens')->where('id', explode('|', $recent)[0])->update(['created_at' => now()->addMinutes(5)]);

    $this->withToken($ancien)->getJson('/api/v1/auth/me')->assertUnauthorized();
    $this->app['auth']->forgetGuards();
    $this->withToken($recent)->getJson('/api/v1/auth/me')->assertOk();
});

test('jeton créé à la seconde exacte de la révocation : 401 (borne fermée)', function () {
    $depuis = now()->subHour()->startOfSecond();
    $user = sessionsRevoqueesUtilisateur($depuis->toDateTimeString());
    $jeton = $user->createToken('pile')->plainTextToken;
    DB::table('personal_access_tokens')->where('id', explode('|', $jeton)[0])->update(['created_at' => $depuis]);

    $this->withToken($jeton)->getJson('/api/v1/auth/me')->assertUnauthorized();
});

test('session ouverte à la seconde exacte de la révocation : 401 (borne fermée)', function () {
    $user = sessionsRevoqueesUtilisateur('2026-12-22 12:00:00+00');
    sessionOuverteLe($this, $user, '2026-12-22 12:00:00+00')->getJson('/api/v1/auth/me')->assertUnauthorized();
});

test('session révoquée : refusée ET invalidée (la marque et le garde sont vidés)', function () {
    $user = sessionsRevoqueesUtilisateur('2026-12-22 12:00:00+00');
    sessionOuverteLe($this, $user, '2026-12-22 11:00:00+00')->getJson('/api/v1/auth/me')->assertUnauthorized();

    expect(session()->has('connecte_le'))->toBeFalse();
});

test('session révoquée : la même session peut se reconnecter (POST /auth/login = 200)', function () {
    $user = sessionsRevoqueesUtilisateur('2026-12-22 12:00:00+00');
    $avant = time();

    sessionOuverteLe($this, $user, '2026-12-22 11:00:00+00')
        ->withHeader('X-CSRF-TOKEN', 'jeton-csrf-fictif')
        ->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'MotDePasseFictif12345!'])
        ->assertOk();

    expect((int) session('connecte_le'))->toBeGreaterThanOrEqual($avant);
});

test('session révoquée : la déconnexion aboutit (pas de 401 sans issue)', function () {
    $user = sessionsRevoqueesUtilisateur('2026-12-22 12:00:00+00');

    sessionOuverteLe($this, $user, '2026-12-22 11:00:00+00')
        ->withHeader('X-CSRF-TOKEN', 'jeton-csrf-fictif')
        ->postJson('/api/v1/auth/logout')
        ->assertSuccessful();
});

test('connexion par lien magique après la révocation : connecte_le posé, /auth/me = 200', function () {
    $user = sessionsRevoqueesUtilisateur(now()->subHour()->toDateTimeString());
    $jeton = Str::random(64);
    DB::table('magic_links')->insert([
        'id' => (string) Str::uuid(),
        'user_id' => $user->id,
        'email' => $user->email,
        'token_hash' => hash('sha256', $jeton),
        'expires_at' => now()->addMinutes(10),
        'created_at' => now(),
    ]);
    $avant = time();

    $this->withHeader('Origin', $this->domaineStateful)
        ->withSession(['_token' => 'jeton-csrf-fictif'])
        ->withHeader('X-CSRF-TOKEN', 'jeton-csrf-fictif')
        ->postJson('/api/v1/auth/magic-link/verify', ['token' => $jeton])
        ->assertOk();

    expect((int) session('connecte_le'))->toBeGreaterThanOrEqual($avant);

    $this->withHeader('Origin', $this->domaineStateful)->getJson('/api/v1/auth/me')->assertOk();
});

test('Horizon et Telescope (groupe web) portent la garde de révocation', function () {
    expect(config('horizon.middleware'))->toContain(SessionsRevoquees::class)
        ->and(config('telescope.middleware'))->toContain(SessionsRevoquees::class);
});

test('une route du groupe Horizon refuse une session révoquée et accepte une session récente', function () {
    Route::middleware((array) config('horizon.middleware'))->get('/_sonde-horizon', fn () => response()->json(['ok' => true]));

    $user = sessionsRevoqueesUtilisateur('2026-12-22 12:00:00+00');
    // Première connexion terminée : le groupe Horizon l'exige aussi.
    $user->forceFill(['first_login_completed_at' => now()])->save();
    sessionOuverteLe($this, $user, '2026-12-22 11:00:00+00')->getJson('/_sonde-horizon')->assertUnauthorized();
    sessionOuverteLe($this, $user, '2026-12-22 13:00:00+00')->getJson('/_sonde-horizon')->assertOk();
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

test('/broadcasting/auth porte la garde de révocation (middleware de la route)', function () {
    $route = app('router')->getRoutes()->match(
        Request::create('/broadcasting/auth', 'POST'),
    );

    expect($route->gatherMiddleware())->toContain(SessionsRevoquees::class);
});

test('/broadcasting/auth : session révoquée = 401, session récente = pas de 401', function () {
    $user = sessionsRevoqueesUtilisateur('2026-12-22 12:00:00+00');

    sessionOuverteLe($this, $user, '2026-12-22 11:00:00+00')
        ->postJson('/broadcasting/auth', ['socket_id' => '1.1', 'channel_name' => 'private-user.' . $user->id])
        ->assertUnauthorized();

    $this->app['auth']->forgetGuards();
    $recent = sessionOuverteLe($this, $user, '2026-12-22 13:00:00+00')
        ->postJson('/broadcasting/auth', ['socket_id' => '1.1', 'channel_name' => 'private-user.' . $user->id]);

    expect($recent->getStatusCode())->not->toBe(401);
});
