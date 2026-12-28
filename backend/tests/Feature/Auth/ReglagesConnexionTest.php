<?php

/**
 * Réglages de la connexion : réinitialisation du mot de passe, essais du code à la connexion, contenu des journaux.
 * Comptes fictifs en example.test ; adresses IP de documentation ; aucun courriel réel (transport `array`).
 */

use App\Crm\Journal\JournalActions;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Auth\CourrielsAuthentification;
use App\Services\Auth\DeconnexionPartout;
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
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Pest\TestSuite;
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

/** @return ArrayObject<int, array{0: string, 1: array<string, mixed>}> les messages écrits au journal à partir de maintenant */
function rgcoJournal(): ArrayObject
{
    $messages = new ArrayObject;
    Log::listen(function ($m) use ($messages): void {
        $messages->append([$m->message, $m->context]);
    });

    return $messages;
}

/**
 * Chaque message est relu seul : ni adresse, ni lien, ni jeton. Puis chaque message attendu porte exactement son contexte.
 *
 * @param  ArrayObject<int, array{0: string, 1: array<string, mixed>}>  $messages
 * @param  array<string, array<string, mixed>>  $attendus
 */
function rgcoVerifierJournal(ArrayObject $messages, string $adresse, array $attendus): void
{
    foreach ($messages as [$titre, $contexte]) {
        expect($titre . ' ' . json_encode($contexte, JSON_UNESCAPED_SLASHES))
            ->not->toContain($adresse)->not->toContain(urlencode($adresse))
            ->not->toContain('://')->not->toContain('token=')
            ->not->toMatch('/[A-Za-z0-9]{64}/');
    }
    $parTitre = array_column($messages->getArrayCopy(), 1, 0);
    foreach ($attendus as $titre => $contexte) {
        expect($parTitre)->toHaveKey($titre)->and($parTitre[$titre])->toBe($contexte);
    }
}

/** Repart sans session ni cookie, puis pose les cookies donnés. @param  array<string, string>  $cookies */
function rgcoNavigateur(array $cookies = []): void
{
    app('auth')->forgetGuards();
    Auth::shouldUse('web'); // la requête précédente du même essai a pu laisser un autre garde par défaut
    session()->invalidate();
    (fn () => $this->defaultCookies = $cookies)->call(TestSuite::getInstance()->test);
    test()->withSession(['_token' => 'rgco-csrf'])->withHeader('X-CSRF-TOKEN', 'rgco-csrf');
}

/** Connexion avec « se souvenir » ; rend le cookie. @return array<string, string> */
function rgcoSeSouvenir(User $u, string $motDePasse): array
{
    rgcoNavigateur();
    $r = test()->postJson('/api/v1/auth/login', ['email' => $u->email, 'password' => $motDePasse, 'remember' => true])->assertOk();
    $nom = Auth::guard('web')->getRecallerName();

    return [$nom => (string) $r->getCookie($nom)?->getValue()];
}

function rgcoMoi(): TestResponse
{
    app('auth')->forgetGuards();

    return test()->getJson('/api/v1/auth/me');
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

test('réinitialisation : le jeton « se souvenir » est renouvelé, seul le nouveau cookie rouvre une session', function () {
    $u = rgcoCompte();
    $ancien = rgcoSeSouvenir($u, RGCO_ACTUEL);
    rgcoNavigateur($ancien);
    rgcoMoi()->assertOk(); // témoin : le cookie seul rouvre une session
    $jeton = (string) $u->fresh()->remember_token;

    rgcoNavigateur();
    rgcoReinitialiser($u)->assertOk();
    expect((string) $u->fresh()->remember_token)->not->toBe('')->not->toBe($jeton);

    Carbon::setTestNow(now()->addMinute());
    $nouveau = rgcoSeSouvenir($u, RGCO_NOUVEAU);

    rgcoNavigateur($ancien);
    rgcoMoi()->assertUnauthorized();

    rgcoNavigateur($nouveau);
    rgcoMoi()->assertOk();
    expect(session('connecte_le'))->toBe(now()->getTimestamp());
});

test('déconnecter partout : les cookies « se souvenir » d’avant sont refusés, celui de l’appareil courant est remplacé', function () {
    $u = rgcoCompte();
    $ancien = rgcoSeSouvenir($u, RGCO_ACTUEL);
    app('auth')->forgetGuards();
    $r = $this->withCookies($ancien)->postJson('/api/v1/auth/sessions/fermer-toutes')->assertOk();
    $nom = (string) array_key_first($ancien);
    $courant = (string) $r->getCookie($nom)?->getValue();
    expect($courant)->not->toBe('');
    rgcoMoi()->assertOk(); // la session courante reste ouverte

    Carbon::setTestNow(now()->addMinute());
    rgcoNavigateur($ancien);
    rgcoMoi()->assertUnauthorized();

    rgcoNavigateur([$nom => $courant]);
    rgcoMoi()->assertOk();
});

test('déconnecter partout : une session fermée laisse intact le cookie « se souvenir » d’une connexion plus récente', function () {
    $u = rgcoCompte();
    app(DeconnexionPartout::class)->revoquerAcces($u);
    $ouverteLe = now()->subMinute()->getTimestamp();
    Carbon::setTestNow(now()->addMinute());
    $nouveau = rgcoSeSouvenir($u, RGCO_ACTUEL);

    rgcoNavigateur();
    $this->withSession(['connecte_le' => $ouverteLe])->actingAs($u->fresh(), 'web')->getJson('/api/v1/auth/me')->assertUnauthorized();

    rgcoNavigateur($nouveau);
    rgcoMoi()->assertOk();
});

test('réinitialisation : une connexion dans la même seconde reste valable', function (string $voie) {
    $u = rgcoCompte();
    rgcoReinitialiser($u)->assertOk();

    rgcoNavigateur();
    if ($voie === 'lien') {
        $jeton = Str::random(64);
        rgcoLien($u, $jeton);
        $this->postJson('/api/v1/auth/magic-link/verify', ['token' => $jeton])->assertOk();
    } else {
        $cookie = rgcoSeSouvenir($u, RGCO_NOUVEAU);
        if ($voie === 'cookie') {
            rgcoNavigateur($cookie);
            rgcoMoi()->assertOk();
        }
    }
    rgcoMoi()->assertOk();
})->with(['mot de passe', 'cookie', 'lien']);

function rgcoLien(User $u, string $jeton): void
{
    DB::table('magic_links')->insert([
        'id' => (string) Str::uuid(), 'user_id' => $u->id, 'email' => $u->email, 'token_hash' => hash('sha256', $jeton),
        'expires_at' => now()->addMinutes(15), 'created_at' => now(),
    ]);
}

test('réinitialisation : les liens de connexion en cours du compte sont consommés, pas ceux d’un autre', function () {
    [$u, $autre] = [rgcoCompte(), rgcoCompte()];
    [$jeton, $jetonAutre] = [Str::random(64), Str::random(64)];
    rgcoLien($u, $jeton);
    rgcoLien($autre, $jetonAutre);

    rgcoReinitialiser($u)->assertOk();

    expect(app(MagicLinkService::class)->consume($jeton))->toBeNull()
        ->and(app(MagicLinkService::class)->consume($jetonAutre)?->id)->toBe($autre->id)
        ->and(DB::table('magic_links')->where('user_id', $u->id)->count())->toBe(1);
});

test('réinitialisation : tout ou rien, une erreur laisse le compte tel quel', function () {
    $u = rgcoCompte();
    $u->forceFill(['remember_token' => 'jeton-fictif'])->save();
    $u->createToken('fictif');
    rgcoLien($u, Str::random(64));
    DB::unprepared("CREATE FUNCTION rgco_panne() RETURNS trigger LANGUAGE plpgsql AS \$\$ BEGIN RAISE EXCEPTION 'panne simulée'; END; \$\$");
    DB::unprepared('CREATE TRIGGER rgco_panne BEFORE DELETE ON personal_access_tokens FOR EACH ROW EXECUTE FUNCTION rgco_panne()');

    rgcoReinitialiser($u)->assertStatus(500);

    $frais = $u->fresh();
    expect(Hash::check(RGCO_ACTUEL, (string) $frais->password_hash))->toBeTrue()
        ->and($frais->remember_token)->toBe('jeton-fictif')
        ->and($frais->sessions_valides_depuis)->toBeNull()
        ->and(DB::table('magic_links')->where('user_id', $u->id)->whereNull('consumed_at')->count())->toBe(1);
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

test('code à la connexion : un code de secours ouvre la session, une seule fois', function () {
    rgcoConnecterAvecCode((new Google2FA)->generateSecretKey());
    $this->getJson('/api/v1/contacts')->assertStatus(403)->assertJsonPath('error', 'two_factor_required');

    rgcoEssayer('SecoursUn1')->assertOk()->assertJsonPath('verified', true);
    expect($this->getJson('/api/v1/contacts')->json('error'))->not->toBe('two_factor_required');

    Carbon::setTestNow(now()->addMinutes(5));
    rgcoEssayer('SecoursUn1')->assertStatus(422);
});

test('code à la connexion : le compteur d’un compte ne touche pas un autre compte', function () {
    rgcoConnecterAvecCode((new Google2FA)->generateSecretKey());
    rgcoFaux(5);
    rgcoEssayer('pas-un-code')->assertJsonPath('errors.code.0', 'Trop d’essais. Réessayez dans 600 secondes.');

    $g = new Google2FA;
    $secret = $g->generateSecretKey();
    rgcoNavigateur();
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
    $messages = rgcoJournal();

    app(MagicLinkService::class)->issue($u->email, '192.0.2.7');
    $this->postJson('/api/v1/auth/password/forgot', ['email' => $u->email])->assertOk()->assertJsonPath('courriels_actifs', ! $simule);

    rgcoVerifierJournal($messages, $u->email, $simule
        ? ['magic_link.simule' => ['user_id' => $u->id], 'password_reset.simule' => ['user_id' => $u->id]]
        : ['password_reset.envoye' => ['user_id' => $u->id, 'mailer' => 'array']]);
})->with(['simulé' => true, 'réel' => false]);

test('journal : une adresse sans compte y laisse une empreinte courte', function () {
    config(['crm.mock_mode' => true, 'crm.mock_mail' => true]);
    $adresse = 'sans-compte@example.test';
    $messages = rgcoJournal();

    app(MagicLinkService::class)->issue($adresse);
    $this->postJson('/api/v1/auth/password/forgot', ['email' => $adresse])->assertOk();

    rgcoVerifierJournal($messages, $adresse, [
        'Lien magique demande pour une adresse inconnue' => ['empreinte' => substr(app(JournalActions::class)->empreinte($adresse), 0, 16)],
        'password_reset.simule' => ['user_id' => null],
    ]);
});

function rgcoInviter(string $adresse): TestResponse
{
    test()->seed(PermissionsAndRolesSeeder::class);
    $admin = rgcoCompte();
    setPermissionsTeamId($admin->current_workspace_id);
    $admin->assignRole('admin');

    return test()->actingAs($admin)->postJson('/api/v1/users', ['email' => $adresse, 'name' => 'Invitée fictive', 'role' => 'operator'])->assertCreated();
}

test('journal : une invitation y laisse l’identifiant du compte, ni lien ni adresse', function (bool $simule) {
    config(['crm.mock_mail' => $simule, 'mail.auth_mailer' => 'array']);
    $adresse = 'rgco-invitee@example.test';
    $messages = rgcoJournal();

    rgcoInviter($adresse)->assertJsonPath('invitation_envoyee', ! $simule);

    $id = (string) User::query()->where('email', $adresse)->value('id');
    rgcoVerifierJournal($messages, $adresse, $simule
        ? ['invitation.simulee' => ['user_id' => $id]]
        : ['invitation.envoyee' => ['user_id' => $id, 'mailer' => 'array']]);
})->with(['simulé' => true, 'réel' => false]);

test('transport « log » : traité comme un courriel simulé, et la réponse le dit', function (array $reglage) {
    config($reglage + ['crm.mock_mode' => false, 'crm.mock_mail' => false]);
    Mail::forgetMailers();
    $u = rgcoCompte();
    $adresse = 'rgco-invitee@example.test';
    $messages = rgcoJournal();

    $this->postJson('/api/v1/auth/magic-link', ['email' => $u->email])->assertOk()->assertJsonPath('courriels_actifs', false);
    $this->postJson('/api/v1/auth/password/forgot', ['email' => $u->email])->assertOk()->assertJsonPath('courriels_actifs', false);
    rgcoInviter($adresse)->assertJsonPath('invitation_envoyee', false);

    $attendus = [
        'magic_link.simule' => ['user_id' => $u->id],
        'password_reset.simule' => ['user_id' => $u->id],
        'invitation.simulee' => ['user_id' => (string) User::query()->where('email', $adresse)->value('id')],
    ];
    rgcoVerifierJournal($messages, $u->email, $attendus);
    rgcoVerifierJournal($messages, $adresse, $attendus);
})->with([
    'direct' => [['mail.auth_mailer' => 'log']],
    'par le mailer par défaut' => [['mail.auth_mailer' => '', 'mail.default' => 'log']],
    'en secours, sans autre transport' => [['mail.auth_mailer' => 'rgco-groupe', 'mail.mailers.rgco-groupe' => ['transport' => 'failover', 'mailers' => ['log']]]],
]);

/** Un groupe de transports qui contient `log`, dont le premier vrai transport est celui donné. @param  array<string, mixed>  $premier */
function rgcoGroupe(string $type, array $premier): void
{
    config([
        'crm.mock_mode' => false, 'crm.mock_mail' => false, 'mail.auth_mailer' => 'rgco-groupe',
        'mail.mailers.rgco-reel' => $premier,
        'mail.mailers.rgco-groupe' => ['transport' => $type, 'mailers' => ['log', 'rgco-reel']],
    ]);
    Mail::forgetMailers();
}

test('groupe de transports avec « log » : l’envoi passe par le premier vrai transport', function (string $type) {
    rgcoGroupe($type, ['transport' => 'array']);
    $u = rgcoCompte();
    $adresse = 'rgco-invitee@example.test';
    $messages = rgcoJournal();

    $this->postJson('/api/v1/auth/magic-link', ['email' => $u->email])->assertOk()->assertJsonPath('courriels_actifs', true);
    $this->postJson('/api/v1/auth/password/forgot', ['email' => $u->email])->assertOk()->assertJsonPath('courriels_actifs', true);
    rgcoInviter($adresse)->assertJsonPath('invitation_envoyee', true);

    expect(Mail::mailer('rgco-reel')->getSymfonyTransport()->messages())->toHaveCount(3);
    $attendus = [
        'password_reset.envoye' => ['user_id' => $u->id, 'mailer' => 'rgco-reel'],
        'invitation.envoyee' => ['user_id' => (string) User::query()->where('email', $adresse)->value('id'), 'mailer' => 'rgco-reel'],
    ];
    rgcoVerifierJournal($messages, $u->email, $attendus);
    rgcoVerifierJournal($messages, $adresse, $attendus);
})->with(['failover', 'roundrobin']);

test('groupe de transports avec « log » : une panne du vrai transport est signalée, sans lien ni adresse', function (string $type) {
    rgcoGroupe($type, ['transport' => 'smtp', 'host' => '127.0.0.1', 'port' => 1, 'timeout' => 1]);
    $u = rgcoCompte();
    $adresse = 'rgco-invitee@example.test';
    $messages = rgcoJournal();

    $this->postJson('/api/v1/auth/magic-link', ['email' => $u->email])->assertOk();
    $this->postJson('/api/v1/auth/password/forgot', ['email' => $u->email])->assertOk();
    rgcoInviter($adresse)->assertJsonPath('invitation_envoyee', false);

    expect(array_column($messages->getArrayCopy(), 0))
        ->toContain('magic_link.envoi_echoue')->toContain('password_reset.envoi_echoue')->toContain('invitation.envoi_echoue');
    rgcoVerifierJournal($messages, $u->email, []);
    rgcoVerifierJournal($messages, $adresse, []);
})->with(['failover', 'roundrobin']);

test('groupe de transports sans « log » : il est employé tel quel', function () {
    config(['mail.auth_mailer' => 'rgco-groupe', 'mail.mailers.rgco-groupe' => ['transport' => 'failover', 'mailers' => ['smtp', 'array']]]);

    expect(CourrielsAuthentification::mailer())->toBe('rgco-groupe');
});
