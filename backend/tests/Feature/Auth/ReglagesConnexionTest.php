<?php

/**
 * Réglages de la connexion : réinitialisation du mot de passe, essais du code à la connexion, contenu des journaux.
 * Comptes fictifs en example.test ; adresses IP de documentation ; aucun courriel réel (transport `array`).
 */

use App\Crm\Journal\JournalActions;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Auth\HibpChecker;
use App\Services\Auth\MagicLinkService;
use Carbon\Carbon;
use Database\Seeders\PermissionsAndRolesSeeder;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Illuminate\Cache\RateLimiter as Limiteur;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const RGCO_ACTUEL = 'MotDePasseFictif2026!';
const RGCO_NOUVEAU = 'NouveauMotDePasseFictif-2026';

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-28 10:00:00', 'UTC'));
    $domaine = trim((string) (array_values(array_filter((array) config('sanctum.stateful')))[0] ?? 'localhost'));
    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.200']);
    $this->withHeader('Origin', 'https://' . $domaine);
    $this->withSession(['_token' => 'rgco-csrf'])->withHeader('X-CSRF-TOKEN', 'rgco-csrf');
    $this->withCredentials();
    $pile = HandlerStack::create(fn () => Create::promiseFor(new Response(200, [], str_repeat('A', 35) . ":0\r\n")));
    app()->instance(HibpChecker::class, new HibpChecker(new Client(['handler' => $pile])));
});

afterEach(fn () => Carbon::setTestNow());

/** @param  array<string, mixed>  $plus */
function rgcoCompte(array $plus = []): User
{
    $espace = Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'rgco-' . Str::lower(Str::random(8)), 'name' => 'RGCO']);

    return User::create($plus + [
        'id' => (string) Str::uuid(),
        'email' => 'rgco-' . Str::lower(Str::random(8)) . '@example.test',
        'name' => 'Compte fictif',
        'password_hash' => password_hash(RGCO_ACTUEL, PASSWORD_BCRYPT, ['cost' => 4]),
        'current_workspace_id' => $espace->id,
        'first_login_completed_at' => now(),
    ])->fresh();
}

function rgcoReinitialiser(User $u): TestResponse
{
    $jeton = Str::random(64);
    DB::table('password_reset_tokens')->updateOrInsert(['email' => $u->email], ['token' => hash('sha256', $jeton), 'created_at' => now()]);

    return test()->postJson('/api/v1/auth/password/reset', [
        'email' => $u->email, 'token' => $jeton, 'password' => RGCO_NOUVEAU, 'password_confirmation' => RGCO_NOUVEAU,
    ]);
}

/** Compte à double authentification, avec deux codes de secours, connecté par mot de passe. */
function rgcoConnecterAvecCode(string $secret): User
{
    $u = rgcoCompte([
        'totp_secret' => $secret,
        'totp_enabled_at' => now(),
        'totp_recovery_codes' => [Hash::make('SecoursUn1'), Hash::make('SecoursDe2')],
    ]);
    $r = test()->postJson('/api/v1/auth/login', ['email' => $u->email, 'password' => RGCO_ACTUEL])->assertOk();
    foreach ($r->baseResponse->headers->getCookies() as $c) {
        if ((string) $c->getValue() !== '') {
            test()->withCookie($c->getName(), $c->getValue());
        }
    }
    app('auth')->forgetGuards();

    return $u;
}

/** Chaque essai vient d'une adresse différente : seul le compteur du compte peut répondre. */
function rgcoEssayer(string $code): TestResponse
{
    static $n = 0;
    $n = $n % 190 + 1;

    return test()->withServerVariables(['REMOTE_ADDR' => '192.0.2.' . $n])->postJson('/api/v1/auth/2fa/verify', ['code' => $code]);
}

function rgcoFaux(int $fois): void
{
    for ($i = 0; $i < $fois; $i++) {
        rgcoEssayer('pas-un-code-' . $i)->assertStatus(422)
            ->assertJsonPath('errors.code.0', 'Code incorrect ou déjà utilisé. Attendez le code suivant et réessayez.');
    }
}

/** @return ArrayObject<int, string> les lignes écrites au journal à partir de maintenant */
function rgcoJournal(): ArrayObject
{
    $lignes = new ArrayObject;
    Log::listen(function ($m) use ($lignes): void {
        $lignes->append($m->message . ' ' . json_encode($m->context, JSON_UNESCAPED_SLASHES));
    });

    return $lignes;
}

/** @param  ArrayObject<int, string>  $lignes */
function rgcoJournalSobre(ArrayObject $lignes, string $adresse): string
{
    $journal = implode("\n", $lignes->getArrayCopy());
    expect($journal)->not->toContain($adresse)
        ->not->toContain(urlencode($adresse))
        ->not->toContain('://')
        ->not->toContain('token=')
        ->not->toMatch('/[A-Za-z0-9]{64}/');

    return $journal;
}

// ── Réinitialisation du mot de passe ────────────────────────────────────────

test('réinitialisation : les sessions déjà ouvertes répondent 401, une nouvelle connexion est acceptée', function () {
    $u = rgcoCompte();
    $ouverteLe = now()->subMinute()->getTimestamp();

    rgcoReinitialiser($u)->assertOk()->assertJsonPath('reset', true);

    expect($u->fresh()->sessions_valides_depuis?->getTimestamp())->toBe(now()->getTimestamp());
    $this->withSession(['_token' => 'rgco-csrf', 'connecte_le' => $ouverteLe])->actingAs($u->fresh(), 'web')
        ->getJson('/api/v1/auth/me')->assertUnauthorized();

    app('auth')->forgetGuards();
    Carbon::setTestNow(now()->addSeconds(5));
    $this->withSession(['_token' => 'rgco-csrf'])->withHeader('X-CSRF-TOKEN', 'rgco-csrf')
        ->postJson('/api/v1/auth/login', ['email' => $u->email, 'password' => RGCO_NOUVEAU])->assertOk();
    $this->getJson('/api/v1/auth/me')->assertOk();
});

test('réinitialisation : le jeton « se souvenir » est renouvelé, le cookie d’avant n’ouvre rien', function () {
    $u = rgcoCompte();
    $r = $this->postJson('/api/v1/auth/login', ['email' => $u->email, 'password' => RGCO_ACTUEL, 'remember' => true])->assertOk();
    $nom = Auth::guard('web')->getRecallerName();
    $cookie = $r->getCookie($nom)?->getValue();
    $jeton = (string) $u->fresh()->remember_token;
    expect($cookie)->toBeString()->and($jeton)->not->toBe('');

    // Témoin : le cookie seul, sans session, ouvre bien une session avant la réinitialisation.
    $seul = function () use ($nom, $cookie): TestResponse {
        app('auth')->forgetGuards();
        session()->invalidate();

        return test()->withCookie($nom, (string) $cookie)->getJson('/api/v1/auth/me');
    };
    $seul()->assertOk();

    app('auth')->forgetGuards();
    session()->invalidate();
    $this->withSession(['_token' => 'rgco-csrf'])->withHeader('X-CSRF-TOKEN', 'rgco-csrf');
    rgcoReinitialiser($u)->assertOk();

    expect((string) $u->fresh()->remember_token)->not->toBe('')->not->toBe($jeton);
    expect(Auth::guard('web')->getProvider()->retrieveByToken($u->id, $jeton))->toBeNull();
    $seul()->assertUnauthorized();
});

test('réinitialisation : tout ou rien, une erreur laisse le compte tel quel', function () {
    $u = rgcoCompte();
    $u->forceFill(['remember_token' => 'jeton-fictif'])->save();
    $u->createToken('fictif');
    DB::unprepared("CREATE FUNCTION rgco_panne() RETURNS trigger LANGUAGE plpgsql AS \$\$ BEGIN RAISE EXCEPTION 'panne simulée'; END; \$\$");
    DB::unprepared('CREATE TRIGGER rgco_panne BEFORE DELETE ON personal_access_tokens FOR EACH ROW EXECUTE FUNCTION rgco_panne()');

    rgcoReinitialiser($u)->assertStatus(500);

    $frais = $u->fresh();
    expect(Hash::check(RGCO_ACTUEL, (string) $frais->password_hash))->toBeTrue()
        ->and($frais->remember_token)->toBe('jeton-fictif')
        ->and($frais->sessions_valides_depuis)->toBeNull();
});

// ── Code à la connexion : essais comptés par compte ─────────────────────────

test('code à la connexion : cinq essais, le sixième attend même depuis une autre adresse', function () {
    $g = new Google2FA;
    $secret = $g->generateSecretKey();
    rgcoConnecterAvecCode($secret);
    rgcoFaux(5);

    Carbon::setTestNow(now()->addMinutes(4));
    $r = rgcoEssayer($g->getCurrentOtp($secret))->assertStatus(422);
    expect($r->json('errors.code.0'))->toBe('Trop d’essais. Réessayez dans 360 secondes.')
        ->and(session()->has('2fa_passed_at'))->toBeFalse();
});

test('code à la connexion : le code juste est accepté après dix minutes, même si on a insisté entre-temps', function () {
    $g = new Google2FA;
    $secret = $g->generateSecretKey();
    rgcoConnecterAvecCode($secret);
    $debut = now();
    rgcoFaux(5);
    foreach ([3, 6, 9] as $minute) {
        Carbon::setTestNow($debut->copy()->addMinutes($minute));
        rgcoEssayer('pas-un-code')->assertStatus(422);
    }

    Carbon::setTestNow($debut->copy()->addSeconds(601));
    rgcoEssayer($g->getCurrentOtp($secret))->assertOk()->assertJsonPath('verified', true);
});

test('code à la connexion : un code juste remet le compteur à zéro', function () {
    $g = new Google2FA;
    $secret = $g->generateSecretKey();
    rgcoConnecterAvecCode($secret);
    rgcoFaux(4);
    rgcoEssayer($g->getCurrentOtp($secret))->assertOk();
    rgcoFaux(4);
    rgcoEssayer('SecoursUn1')->assertOk();
});

test('code à la connexion : un code de secours passe par le même compteur et reste utilisable après l’attente', function () {
    $u = rgcoConnecterAvecCode((new Google2FA)->generateSecretKey());
    $debut = now();
    rgcoFaux(5);

    rgcoEssayer('SecoursUn1')->assertStatus(422);
    expect($u->fresh()->totp_recovery_codes)->toHaveCount(2);

    Carbon::setTestNow($debut->copy()->addSeconds(601));
    rgcoEssayer('SecoursUn1')->assertOk();
    expect($u->fresh()->totp_recovery_codes)->toHaveCount(1);
});

test('code à la connexion : le compteur d’un compte ne touche pas un autre compte', function () {
    rgcoConnecterAvecCode((new Google2FA)->generateSecretKey());
    rgcoFaux(5);
    rgcoEssayer('pas-un-code')->assertJsonPath('errors.code.0', 'Trop d’essais. Réessayez dans 600 secondes.');

    $g = new Google2FA;
    $secret = $g->generateSecretKey();
    $this->defaultCookies = []; // un autre navigateur
    app('auth')->forgetGuards();
    session()->invalidate();
    $this->withSession(['_token' => 'rgco-csrf'])->withHeader('X-CSRF-TOKEN', 'rgco-csrf');
    rgcoConnecterAvecCode($secret);
    rgcoEssayer($g->getCurrentOtp($secret))->assertOk();
});

test('code à la connexion : compteur illisible, aucun code n’est accepté', function () {
    $g = new Google2FA;
    $secret = $g->generateSecretKey();
    rgcoConnecterAvecCode($secret);
    // La limite par adresse de la route s'appuie sur le même outil : on l'écarte pour mesurer le compteur du compte.
    $this->withoutMiddleware(ThrottleRequests::class);
    RateLimiter::swap(new class(app('cache')->store()) extends Limiteur
    {
        public function tooManyAttempts($key, $maxAttempts)
        {
            throw new RuntimeException('mémoire indisponible');
        }
    });

    rgcoEssayer($g->getCurrentOtp($secret))->assertStatus(500);
    expect(session()->has('2fa_passed_at'))->toBeFalse();
});

// ── Journaux ────────────────────────────────────────────────────────────────

test('journal : une demande de lien de connexion ou de réinitialisation y laisse un identifiant, ni lien ni adresse', function (bool $simule) {
    config(['crm.mock_mode' => $simule, 'crm.mock_mail' => $simule, 'mail.auth_mailer' => 'array']);
    $u = rgcoCompte();
    $lignes = rgcoJournal();

    app(MagicLinkService::class)->issue($u->email, '192.0.2.7');
    $this->postJson('/api/v1/auth/password/forgot', ['email' => $u->email])->assertOk();

    expect(rgcoJournalSobre($lignes, $u->email))->toContain($u->id);
})->with(['simulé' => true, 'réel' => false]);

test('journal : une adresse sans compte y laisse une empreinte courte', function () {
    config(['crm.mock_mode' => true, 'crm.mock_mail' => true]);
    $adresse = 'sans-compte@example.test';
    $lignes = rgcoJournal();

    app(MagicLinkService::class)->issue($adresse);
    $this->postJson('/api/v1/auth/password/forgot', ['email' => $adresse])->assertOk();

    expect(rgcoJournalSobre($lignes, $adresse))->toContain(substr(app(JournalActions::class)->empreinte($adresse), 0, 16));
});

test('journal : une invitation y laisse l’identifiant du compte, ni lien ni adresse', function (bool $simule) {
    config(['crm.mock_mail' => $simule, 'mail.auth_mailer' => 'array']);
    $this->seed(PermissionsAndRolesSeeder::class);
    $admin = rgcoCompte();
    setPermissionsTeamId($admin->current_workspace_id);
    $admin->assignRole('admin');
    $adresse = 'rgco-invitee@example.test';
    $lignes = rgcoJournal();

    $this->actingAs($admin)->postJson('/api/v1/users', ['email' => $adresse, 'name' => 'Invitée fictive', 'role' => 'operator'])
        ->assertCreated()->assertJsonPath('invitation_envoyee', ! $simule);

    expect(rgcoJournalSobre($lignes, $adresse))->toContain((string) User::query()->where('email', $adresse)->value('id'));
})->with(['simulé' => true, 'réel' => false]);
