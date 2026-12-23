<?php

/**
 * Durcissement de l'enrôlement 2FA.
 *
 * Un compte dont la 2FA est déjà active ne peut ni recommencer ni confirmer un
 * enrôlement sans avoir franchi son second facteur dans la session courante.
 * Un compte sans 2FA active garde exactement le parcours d'avant.
 */

use App\Models\User;
use App\Models\Workspace;
use App\Services\Auth\ReenrolementRefuse;
use App\Services\Auth\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function utilisateurEnr2fa(string $email, ?string $totp = null): User
{
    $ws = Workspace::create([
        'id' => (string) Str::uuid(),
        'slug' => 'enr-' . Str::random(8),
        'name' => 'ENR',
    ]);

    return accorderLectureEspace(User::create([
        'id' => (string) Str::uuid(),
        'email' => $email,
        'name' => 'ENR',
        'password_hash' => password_hash('CorrectPassword12345!', PASSWORD_BCRYPT, ['cost' => 4]),
        'current_workspace_id' => $ws->id,
        'first_login_completed_at' => now(),
        'totp_secret' => $totp,
        'totp_enabled_at' => $totp ? now() : null,
    ]));
}

/** Connexion par vraie session (cookie rejoué, gardes oubliées, CSRF resynchronisé). */
function connexionEnr2fa(string $email): TestResponse
{
    $t = test();
    $reponse = $t->postJson('/api/v1/auth/login', ['email' => $email, 'password' => 'CorrectPassword12345!']);
    foreach ($reponse->baseResponse->headers->getCookies() as $c) {
        if ((string) $c->getValue() !== '') {
            $t->withCookie($c->getName(), $c->getValue());
        }
    }
    $t->withHeader('X-CSRF-TOKEN', app('session.store')->token());
    app('auth')->forgetGuards();

    return $reponse;
}

beforeEach(function () {
    $domaine = trim((string) (array_values(array_filter((array) config('sanctum.stateful')))[0] ?? 'localhost'));
    $csrf = 'enr-2fa-csrf';

    $this->withServerVariables(['REMOTE_ADDR' => '10.' . random_int(0, 255) . '.' . random_int(0, 255) . '.' . random_int(1, 254)]);
    $this->withHeader('Origin', 'https://' . $domaine);
    $this->withSession(['_token' => $csrf])->withHeader('X-CSRF-TOKEN', $csrf);
});

test('enrolement refuse si la 2FA est deja active et non franchie', function () {
    $secret = (new Google2FA)->generateSecretKey();
    $utilisateur = utilisateurEnr2fa('actif@enr.test', totp: $secret);
    connexionEnr2fa($utilisateur->email);

    expect(test()->postJson('/api/v1/auth/2fa/setup')->status())->toBe(403);
    expect(test()->postJson('/api/v1/auth/2fa/confirm', ['code' => '123456'])->status())->toBe(403);

    $frais = $utilisateur->fresh();
    expect($frais->totp_secret)->toBe($secret);
    expect($frais->totp_enabled_at)->not->toBeNull();
});

test('le service refuse l enrolement et la confirmation quand la 2FA est active', function () {
    $g = new Google2FA;
    $secret = $g->generateSecretKey();
    $utilisateur = utilisateurEnr2fa('service@enr.test', totp: $secret);
    $service = app(TwoFactorService::class);

    expect(fn () => $service->startEnrolment($utilisateur))->toThrow(ReenrolementRefuse::class);
    expect(fn () => $service->confirmEnrolment($utilisateur, $g->getCurrentOtp($secret)))
        ->toThrow(ReenrolementRefuse::class);
    expect($utilisateur->fresh()->totp_secret)->toBe($secret);
});

test('le refus porte un code stable', function () {
    $utilisateur = utilisateurEnr2fa('jeton@enr.test', totp: (new Google2FA)->generateSecretKey());

    // Jeton d'API : pas de session, donc pas de franchissement de session.
    $jeton = $utilisateur->createToken('test')->plainTextToken;
    app('auth')->forgetGuards();

    test()->withHeader('Authorization', 'Bearer ' . $jeton)
        ->postJson('/api/v1/auth/2fa/setup')
        ->assertStatus(403)
        ->assertJsonPath('error', 'two_factor_already_enabled');
});

test('re-enrolement possible apres verification 2FA reussie dans la session', function () {
    $g = new Google2FA;
    $secret = $g->generateSecretKey();
    $utilisateur = utilisateurEnr2fa('reverifie@enr.test', totp: $secret);
    connexionEnr2fa($utilisateur->email);

    test()->postJson('/api/v1/auth/2fa/verify', ['code' => $g->getCurrentOtp($secret)])->assertOk();

    // ENV-L4B : la session ne suffit plus, et le code de la connexion a déjà servi : il faut le suivant.
    test()->postJson('/api/v1/auth/2fa/setup')->assertForbidden()->assertJsonPath('error', 'confirmation_requise');
    test()->postJson('/api/v1/auth/2fa/setup', [], ['X-Code-Confirmation' => $g->getCurrentOtp($secret)])
        ->assertForbidden()->assertJsonPath('error', 'confirmation_refusee');
    expect($utilisateur->fresh()->totp_secret)->toBe($secret);

    $suivant = $g->oathTotp($secret, $g->getTimestamp() + 1);
    $reponse = test()->postJson('/api/v1/auth/2fa/setup', [], ['X-Code-Confirmation' => $suivant])->assertOk();
    $nouveau = (string) $reponse->json('data.secret') ?: (string) $reponse->json('secret');
    expect($nouveau)->not->toBe('')->not->toBe($secret);

    test()->postJson('/api/v1/auth/2fa/confirm', ['code' => $g->getCurrentOtp($nouveau)])->assertOk();
    expect($utilisateur->fresh()->totp_secret)->toBe($nouveau);
});

test('enrolement normal sans 2FA active : inchange', function () {
    $g = new Google2FA;
    $utilisateur = utilisateurEnr2fa('neuf@enr.test');
    connexionEnr2fa($utilisateur->email);

    $reponse = test()->postJson('/api/v1/auth/2fa/setup')->assertOk();
    $secret = (string) $reponse->json('data.secret') ?: (string) $reponse->json('secret');
    expect($secret)->not->toBe('');

    test()->postJson('/api/v1/auth/2fa/confirm', ['code' => $g->getCurrentOtp($secret)])
        ->assertOk();
    expect($utilisateur->fresh()->totp_enabled_at)->not->toBeNull();
});

test('les routes d enrolement restent sous session authentifiee et sous la garde 2FA', function () {
    foreach (['api/v1/auth/2fa/setup', 'api/v1/auth/2fa/confirm'] as $uri) {
        $route = collect(Route::getRoutes()->getRoutes())
            ->first(fn ($r) => $r->uri() === $uri && in_array('POST', $r->methods(), true));
        expect($route)->not->toBeNull();

        $intergiciels = $route->gatherMiddleware();
        $resolus = Route::gatherRouteMiddleware($route);
        expect($intergiciels)->toContain('auth:sanctum');
        expect(collect($resolus)->contains(fn ($m) => str_contains((string) $m, 'EnsureTwoFactorPassed')))
            ->toBeTrue();
    }

    // Sans session : refus d'authentification, jamais d'enrôlement.
    app('auth')->forgetGuards();
    expect(test()->postJson('/api/v1/auth/2fa/setup')->status())->toBe(401);
});
