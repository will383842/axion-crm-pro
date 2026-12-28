<?php

/** Secours de connexion : le code envoyé ne vaut qu'après le mot de passe, une fois, et oblige à réinscrire un téléphone. Données fictives. */

use App\Models\User;
use App\Models\Workspace;
use App\Services\Auth\CodeCourriel\AppareilsConfiance;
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
    sdaSaisir($code)->assertOk()->assertJsonPath('reinscription', true);

    test()->getJson('/api/v1/contacts')->assertStatus(403)->assertJsonPath('error', 'first_login_required');
    test()->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('reinscription_double_auth', true);

    // L'ancien téléphone et les anciens codes ne valent plus rien.
    $g = new Google2FA;
    expect(app(TwoFactorService::class)->verify($this->moi->fresh(), $g->getCurrentOtp($ancienSecret)))->toBeFalse()
        ->and(app(TwoFactorService::class)->verify($this->moi->fresh(), 'AncienCode'))->toBeFalse()
        ->and($this->moi->fresh()->totp_enabled_at)->not->toBeNull();

    $reponse = sdaSuivre(test()->postJson('/api/v1/auth/2fa/setup')->assertOk());
    $secret = (string) ($reponse->json('secret'));
    $confirme = test()->postJson('/api/v1/auth/2fa/confirm', ['code' => $g->getCurrentOtp($secret)])->assertOk();

    expect($confirme->json('recovery_codes'))->toHaveCount(10);
    sdaSuivre($confirme);
    expect(test()->getJson('/api/v1/contacts')->status())->not->toBe(403);
    test()->getJson('/api/v1/auth/me')->assertJsonPath('reinscription_double_auth', false);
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

/** Inscrit un téléphone depuis la session courante. */
function sdaInscrire(): void
{
    $reponse = sdaSuivre(test()->postJson('/api/v1/auth/2fa/setup')->assertOk());
    $code = (new Google2FA)->getCurrentOtp((string) $reponse->json('secret'));
    sdaSuivre(test()->postJson('/api/v1/auth/2fa/confirm', ['code' => $code])->assertOk());
}

function sdaLien(User $u): TestResponse
{
    $jeton = Str::random(64);
    DB::table('magic_links')->insert([
        'id' => (string) Str::uuid(), 'user_id' => $u->id, 'email' => $u->email,
        'token_hash' => hash('sha256', $jeton), 'expires_at' => now()->addMinutes(10), 'created_at' => now(),
    ]);

    return sdaSuivre(test()->postJson('/api/v1/auth/magic-link/verify', ['token' => $jeton]));
}

it('le code servi ferme ce qui s\'est ouvert depuis l\'envoi, et garde la session du propriétaire', function () {
    $code = sdaEnvoyer();
    sdaConnexion($this->moi)->assertOk();
    $autreSession = session()->all();
    $this->moi->createToken('depuis-l-envoi');
    app(AppareilsConfiance::class)->ajouter($this->moi, '192.0.2.1', 'navigateur');

    $this->travel(5)->seconds();
    sdaNouveauNavigateur();
    sdaConnexion($this->moi)->assertOk();
    sdaSaisir($code)->assertOk();
    test()->getJson('/api/v1/auth/me')->assertOk();
    sdaInscrire();
    test()->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('reinscription_double_auth', false);
    test()->getJson('/api/v1/contacts')->assertOk();

    expect(DB::table('personal_access_tokens')->where('tokenable_id', $this->moi->id)->count())->toBe(0)
        ->and(DB::table('appareils_confiance')->where('user_id', $this->moi->id)->whereNull('retire_le')->count())->toBe(0);
    sdaNouveauNavigateur();
    test()->withSession($autreSession);
    test()->getJson('/api/v1/auth/me')->assertUnauthorized();
});

it('mot de passe : le second compte d\'une même session ne reprend aucune marque du premier', function () {
    $second = secoursProprietaire($this->espace);
    sdaConnexion($this->moi)->assertOk();
    sdaSaisir((new Google2FA)->getCurrentOtp((string) $this->moi->totp_secret))->assertOk();

    sdaConnexion($second)->assertOk();

    test()->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('user.id', $second->id);
    test()->getJson('/api/v1/contacts')->assertStatus(403)->assertJsonPath('error', 'two_factor_required');
});

it('lien : le second compte d\'une même session ne reprend aucune marque du premier', function () {
    $second = secoursProprietaire($this->espace);
    sdaConnexion($this->moi)->assertOk();
    sdaSaisir((new Google2FA)->getCurrentOtp((string) $this->moi->totp_secret))->assertOk();

    sdaLien($second)->assertOk();

    test()->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('user.id', $second->id);
    test()->getJson('/api/v1/contacts')->assertStatus(403)->assertJsonPath('error', 'two_factor_required');
});

it('ouverture par lien puis mot de passe d\'un autre compte : l\'ancien mot de passe est exigé', function () {
    $second = secoursProprietaire($this->espace);
    sdaLien($this->moi)->assertOk();
    sdaSaisir((new Google2FA)->getCurrentOtp((string) $this->moi->totp_secret))->assertOk();

    sdaConnexion($second)->assertOk();
    sdaSaisir((new Google2FA)->getCurrentOtp((string) $second->totp_secret))->assertOk();

    test()->getJson('/api/v1/auth/password/change')->assertOk()->assertJsonPath('mot_de_passe_actuel_requis', true);
});

it('la réinscription est écrite dans l\'espace principal, comme le code servi', function () {
    $autre = Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'ws-autre', 'name' => 'Autre espace fictif', 'settings' => []]);
    DB::table('user_workspaces')->insert([
        'user_id' => $this->moi->id, 'workspace_id' => $autre->id, 'role_slug' => 'owner',
        'invited_at' => now(), 'joined_at' => now(), 'revoked_at' => null,
    ]);
    $this->moi->forceFill(['current_workspace_id' => $autre->id])->save();
    $code = sdaEnvoyer();
    sdaConnexion($this->moi)->assertOk();
    sdaSaisir($code)->assertOk();
    sdaInscrire();

    expect(DB::table('business_events')->whereIn('action', ['compte.double_auth.secours.utilise', 'compte.double_auth.secours.reinscrit'])
        ->pluck('workspace_id', 'action')->all())->toBe([
            'compte.double_auth.secours.utilise' => $this->espace->id,
            'compte.double_auth.secours.reinscrit' => $this->espace->id,
        ]);
});
