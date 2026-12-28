<?php

/** Secours de connexion : le code envoyé ne vaut qu'après le mot de passe, une fois, et oblige à réinscrire un téléphone. Données fictives. */

use App\Models\User;
use App\Services\Auth\ConfirmationForte;
use App\Services\Auth\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

require_once __DIR__ . '/../../Support/SecoursFictif.php';

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->espace = secoursDecor();
    $this->moi = secoursProprietaire($this->espace);
    $domaine = trim((string) (array_values(array_filter((array) config('sanctum.stateful')))[0] ?? 'localhost'));
    $this->withHeader('Origin', 'https://' . $domaine);
    sdaNouveauNavigateur();
});

/** Session neuve, adresse neuve (les limites par adresse ne sont pas l'objet ici). */
function sdaNouveauNavigateur(): void
{
    $t = test();
    $t->flushSession();
    app('auth')->forgetGuards();
    $t->withServerVariables(['REMOTE_ADDR' => '10.' . random_int(0, 255) . '.' . random_int(0, 255) . '.' . random_int(1, 254)]);
    $t->withSession(['_token' => 'sda-csrf'])->withHeader('X-CSRF-TOKEN', 'sda-csrf');
}

/** Rejoue les cookies de la réponse et resynchronise le CSRF. */
function sdaSuivre(TestResponse $reponse): TestResponse
{
    $t = test();
    foreach ($reponse->baseResponse->headers->getCookies() as $c) {
        if ((string) $c->getValue() !== '') {
            $t->withCookie($c->getName(), $c->getValue());
        }
    }
    $t->withHeader('X-CSRF-TOKEN', app('session.store')->token());
    app('auth')->forgetGuards();

    return $reponse;
}

function sdaConnexion(User $u, string $motDePasse = 'MotDePasseDeTest12345!'): TestResponse
{
    return sdaSuivre(test()->postJson('/api/v1/auth/login', ['email' => $u->email, 'password' => $motDePasse]));
}

function sdaSaisir(string $code): TestResponse
{
    return sdaSuivre(test()->postJson('/api/v1/auth/2fa/verify', ['code' => $code]));
}

function sdaEnvoyer(): string
{
    expect(Artisan::call('crm:secours-double-auth', ['action' => 'envoyer']))->toBe(0);

    return secoursCodeRecu();
}

it('mot de passe puis code : réinscription obligatoire, puis le CRM rouvre', function () {
    $ancienSecret = (string) $this->moi->totp_secret;
    $this->moi->forceFill(['totp_recovery_codes' => [Hash::make('AncienCode')]])->save();
    $code = sdaEnvoyer();

    sdaConnexion($this->moi)->assertOk();
    sdaSaisir($code)->assertOk()->assertJsonPath('data.reinscription', true);

    test()->getJson('/api/v1/contacts')->assertStatus(403)->assertJsonPath('error', 'first_login_required');
    test()->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.reinscription_double_auth', true);

    // L'ancien téléphone et les anciens codes ne valent plus rien.
    $g = new Google2FA;
    expect(app(TwoFactorService::class)->verify($this->moi->fresh(), $g->getCurrentOtp($ancienSecret)))->toBeFalse()
        ->and(app(TwoFactorService::class)->verify($this->moi->fresh(), 'AncienCode'))->toBeFalse()
        ->and($this->moi->fresh()->totp_enabled_at)->not->toBeNull();

    $reponse = sdaSuivre(test()->postJson('/api/v1/auth/2fa/setup')->assertOk());
    $secret = (string) ($reponse->json('data.secret') ?: $reponse->json('secret'));
    $confirme = test()->postJson('/api/v1/auth/2fa/confirm', ['code' => $g->getCurrentOtp($secret)])->assertOk();

    expect($confirme->json('data.recovery_codes'))->toHaveCount(10);
    sdaSuivre($confirme);
    expect(test()->getJson('/api/v1/contacts')->status())->not->toBe(403);
    test()->getJson('/api/v1/auth/me')->assertJsonPath('data.reinscription_double_auth', false);
    expect(DB::table('business_events')->where('action', 'like', 'compte.double_auth.secours.%')->orderBy('id')->pluck('action')->all())
        ->toBe(['compte.double_auth.secours.emis', 'compte.double_auth.secours.utilise', 'compte.double_auth.secours.reinscrit']);
});

it('le mot de passe seul n\'ouvre rien', function () {
    sdaEnvoyer();
    sdaConnexion($this->moi)->assertOk();

    test()->getJson('/api/v1/contacts')->assertStatus(403)->assertJsonPath('error', 'two_factor_required');
});

it('une session ouverte par lien magique refuse le bon code', function () {
    $code = sdaEnvoyer();
    $jeton = Str::random(64);
    DB::table('magic_links')->insert([
        'id' => (string) Str::uuid(), 'user_id' => $this->moi->id, 'email' => $this->moi->email,
        'token_hash' => hash('sha256', $jeton), 'expires_at' => now()->addMinutes(10), 'created_at' => now(),
    ]);
    sdaSuivre(test()->postJson('/api/v1/auth/magic-link/verify', ['token' => $jeton]))->assertOk();

    sdaSaisir($code)->assertStatus(422);
});

it('le code ne sert qu\'une fois', function () {
    $code = sdaEnvoyer();
    sdaConnexion($this->moi);
    sdaSaisir($code)->assertOk();

    sdaNouveauNavigateur();
    sdaConnexion($this->moi);
    sdaSaisir($code)->assertStatus(422);
});

it('un code déjà réclamé par une requête concurrente est refusé', function () {
    $code = sdaEnvoyer();
    Cache::add('secours-double-auth-servi|' . $this->moi->id . '|' . hash_hmac('sha256', $code, (string) config('app.key')), true, 1200);
    sdaConnexion($this->moi);

    sdaSaisir($code)->assertStatus(422);
});

it('le code expire après 20 minutes', function () {
    $code = sdaEnvoyer();
    $this->travel(21)->minutes();
    sdaNouveauNavigateur();
    sdaConnexion($this->moi);

    sdaSaisir($code)->assertStatus(422);
});

it('un mot de passe changé après l\'envoi invalide le code', function () {
    $code = sdaEnvoyer();
    $this->moi->forceFill(['password_hash' => Hash::make('AutreMotDePasse12345!')])->save();
    sdaConnexion($this->moi, 'AutreMotDePasse12345!')->assertOk();

    sdaSaisir($code)->assertStatus(422);
});

it('un second envoi remplace le premier code', function () {
    $premier = sdaEnvoyer();
    $second = sdaEnvoyer();
    sdaConnexion($this->moi);

    sdaSaisir($premier)->assertStatus(422);
    sdaSaisir($second)->assertOk();
});

it('le code ne vaut ni pour un autre compte, ni pour confirmer un geste', function () {
    $code = sdaEnvoyer();
    $autre = secoursProprietaire($this->espace);
    sdaConnexion($autre)->assertOk();
    sdaSaisir($code)->assertStatus(422);

    expect(app(ConfirmationForte::class)->verifier($this->moi->fresh(), $code))->toBe('confirmation_refusee');
});

it('hors secours, réinscrire exige toujours un code de confirmation', function () {
    $g = new Google2FA;
    sdaConnexion($this->moi);
    sdaSaisir($g->getCurrentOtp((string) $this->moi->totp_secret))->assertOk();

    test()->postJson('/api/v1/auth/2fa/setup')->assertForbidden()->assertJsonPath('error', 'confirmation_requise');
});
