<?php

use App\Http\Middleware\EnsureTwoFactorPassed;
use App\Models\User;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BancMicroCrm;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * Pages techniques (`/docs`, `/horizon`) : qui les lit, et ce que reçoivent les autres.
 *
 * - `/docs` : ouverte en `local` et `testing` ; ailleurs, 404 sauf compte connecté portant `users.manage`,
 *   double authentification franchie.
 * - `/horizon` : 403 pour qui n'est pas connecté ou n'a pas le droit `viewHorizon`.
 */
beforeEach(function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->espace = BancMicroCrm::espace();
});

afterEach(fn () => app()->detectEnvironment(fn () => 'testing'));

function ptEnvironnement(string $env): void
{
    app()->detectEnvironment(fn () => $env);
}

function ptCompte(string $ws, string $role): User
{
    $u = BancMicroCrm::compte($ws, $role);
    setPermissionsTeamId(null); // l'espace doit être posé par la requête, pas par la préparation du test
    $u->unsetRelations();

    return $u;
}

dataset('pages de documentation', ['/docs', '/docs.json', '/docs.json/asset/swagger-ui.css']);

test('documentation : 404 sans session hors local et testing', function (string $page) {
    foreach (['production', 'staging'] as $env) {
        ptEnvironnement($env);
        $this->get($page)->assertNotFound();
        $this->getJson($page)->assertNotFound();
    }
})->with('pages de documentation');

test('documentation : 404 pour un compte sans droit d administration', function (string $role) {
    ptEnvironnement('production');
    $this->actingAs(ptCompte($this->espace, $role), 'web')->get('/docs')->assertNotFound();
})->with(['operator', 'viewer']);

test('documentation : lisible par un compte portant users.manage', function (string $role) {
    ptEnvironnement('production');
    $this->actingAs(ptCompte($this->espace, $role), 'web')->get('/docs')->assertOk()->assertSee('swagger-ui');
})->with(['owner', 'admin']);

test('documentation : 404 tant que la double authentification du compte n est pas franchie', function () {
    ptEnvironnement('production');
    $u = ptCompte($this->espace, 'owner');
    $u->forceFill(['totp_enabled_at' => now()])->save();

    $this->actingAs($u, 'web')->get('/docs')->assertNotFound();
    $this->actingAs($u, 'web')->withSession(['2fa_passed_at' => now()->toIso8601String()])->get('/docs')->assertOk();
});

test('documentation : 404 pour une session révoquée', function () {
    ptEnvironnement('production');
    $u = ptCompte($this->espace, 'owner');
    $u->forceFill(['sessions_valides_depuis' => now()])->save();

    $this->actingAs($u, 'web')->withSession(['connecte_le' => now()->subHour()->getTimestamp()])->get('/docs')->assertNotFound();
});

test('documentation : ouverte en local et en testing', function (string $env) {
    ptEnvironnement($env);
    $this->get('/docs')->assertOk();
})->with(['local', 'testing']);

test('horizon : 403 sans session', function (string $page) {
    ptEnvironnement('production');
    $this->get($page)->assertForbidden();
})->with(['/horizon', '/horizon/dashboard', '/horizon/api/stats']);

test('horizon : une requête JSON sans session reçoit 401', function () {
    ptEnvironnement('production');
    $this->getJson('/horizon/api/stats')->assertUnauthorized();
});

test('horizon : 403 pour un compte connecté sans droit', function (string $role) {
    ptEnvironnement('production');
    $this->actingAs(ptCompte($this->espace, $role), 'web')->get('/horizon')->assertForbidden();
})->with(['admin', 'operator', 'viewer']);

test('horizon : la double authentification est demandée avant le droit', function () {
    ptEnvironnement('production');
    expect(config('horizon.middleware'))->toContain(EnsureTwoFactorPassed::class);
    $u = ptCompte($this->espace, 'viewer');
    $u->forceFill(['totp_enabled_at' => now()])->save();

    $this->actingAs($u, 'web')->get('/horizon')->assertForbidden()->assertJsonPath('error', 'two_factor_required');
    $franchie = $this->actingAs($u, 'web')->withSession(['2fa_passed_at' => now()->toIso8601String()])->get('/horizon')->assertForbidden();
    expect((string) $franchie->getContent())->not->toContain('two_factor_required');
});

test('horizon : fermé tant qu un téléphone reste à inscrire', function () {
    ptEnvironnement('production');
    $u = ptCompte($this->espace, 'owner');
    $u->forceFill(['totp_enabled_at' => now(), 'first_login_completed_at' => null])->save();

    $this->actingAs($u, 'web')->withSession(['2fa_passed_at' => now()->toIso8601String()])->get('/horizon')
        ->assertForbidden()->assertJsonPath('error', 'first_login_required');
});

test('horizon : le propriétaire en règle y entre', function () {
    ptEnvironnement('production');
    $u = ptCompte($this->espace, 'owner');
    $u->forceFill(['totp_enabled_at' => now(), 'first_login_completed_at' => now()])->save();

    $this->actingAs($u, 'web')->withSession(['2fa_passed_at' => now()->toIso8601String()])->get('/horizon')->assertOk();
});
