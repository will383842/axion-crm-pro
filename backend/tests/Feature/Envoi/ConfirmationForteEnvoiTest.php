<?php

use App\Envoi\Droits\DroitsEnvoi;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Auth\CodeCourriel\CodesConnexionCourriel;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

/*
 * ENV-L4B — droits fins et confirmation forte (double authentification existante) des gestes qui font partir ou repartir des envois.
 * Données fictives (example.test). Aucun envoi : `envoi.reel_actif` reste faux.
 */
uses(TestCase::class, RefreshDatabase::class)->group('envoi');

/** Geste gardé => droit exigé. */
const CFE_GESTES = [
    'envoi/campagnes/{id}/lancer' => 'envoi.lancer',
    'envoi/campagnes/{id}/reprise' => 'envoi.lancer',
    'envoi/sequences/{id}/reprise' => 'envoi.lancer',
    'envoi/boites/{id}/reactiver' => 'envoi.forcer',
];
const CFE_SECOURS = 'SecoursTest1';

beforeEach(fn () => $this->seed(PermissionsAndRolesSeeder::class));

function cfeCompte(string $role = 'owner', bool $totp = true): User
{
    $ws = Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'cfe-' . Str::random(8), 'name' => 'Espace L4B', 'settings' => ['produits' => ['envoi' => 'actif']]])->id;
    $u = User::create([
        'id' => (string) Str::uuid(), 'email' => $role . '-' . Str::random(6) . '@societe.example.test', 'name' => 'Compte Test',
        'password_hash' => Hash::make('MotDePasseDeTest2026!'), 'current_workspace_id' => $ws, 'first_login_completed_at' => now(),
    ] + ($totp ? ['totp_secret' => (new Google2FA)->generateSecretKey(), 'totp_enabled_at' => now(), 'totp_recovery_codes' => [Hash::make(CFE_SECOURS)]] : []));
    setPermissionsTeamId($ws);
    $u->assignRole($role);

    return $u;
}

/** Joue le geste, session 2FA déjà franchie (elle ne suffit pas). Cible inconnue : 404 = la confirmation est passée. */
function cfeGeste($test, User $u, ?string $code, string $geste = 'envoi/campagnes/{id}/lancer')
{
    // En-tête d'origine : la requête est traitée comme celle de l'écran (avec session), comme en production.
    return $test->actingAs($u)->withSession(['2fa_passed_at' => now()->toIso8601String()])
        ->postJson('/api/v1/' . str_replace('{id}', (string) Str::uuid(), $geste), [], ['Origin' => 'http://localhost'] + ($code === null ? [] : ['X-Code-Confirmation' => $code]));
}

function cfeCode(User $u): string
{
    return (new Google2FA)->getCurrentOtp((string) $u->totp_secret);
}

test('ENV-L4B droits : chacun est réservé au propriétaire ; un droit inconnu est refusé', function () {
    expect(array_keys(DroitsEnvoi::DROITS))->toBe(['envoi.lancer', 'envoi.forcer', 'envoi.relever_plafond']);
    foreach (['owner' => true, 'admin' => false, 'operator' => false, 'viewer' => false] as $role => $attendu) {
        $u = cfeCompte($role);
        foreach (array_keys(DroitsEnvoi::DROITS) as $droit) {
            expect($u->can($droit))->toBe($attendu, "{$role} {$droit}");
        }
        expect($u->can('envoi.inconnu'))->toBeFalse();
    }
});

test('ENV-L4B routes : chaque geste porte sa garde ; les gestes prudents (pause, arrêter, suspendre) n\'en portent aucune', function () {
    $gardees = [];
    foreach (Route::getRoutes() as $r) {
        foreach ($r->gatherMiddleware() as $m) {
            if (is_string($m) && str_starts_with($m, 'confirmation-forte:')) {
                $gardees[Str::after($r->uri(), 'api/v1/')] = Str::after($m, ':');
            }
        }
    }
    ksort($gardees);
    $attendues = CFE_GESTES;
    ksort($attendues);
    expect($gardees)->toBe($attendues);
});

test('ENV-L4B sans code : 403 confirmation_requise même si la session a franchi la 2FA ; code faux : confirmation_refusee', function (string $geste) {
    $u = cfeCompte();
    cfeGeste($this, $u, null, $geste)->assertForbidden()->assertJsonPath('error', 'confirmation_requise')->assertJsonPath('methode', 'totp');
    cfeGeste($this, $u, 'pas-un-code', $geste)->assertForbidden()->assertJsonPath('error', 'confirmation_refusee');
    cfeGeste($this, $u, cfeCode($u), $geste)->assertNotFound();
    expect(DB::table('business_events')->where('action', 'envoi.confirmation.refusee')->count())->toBe(1)
        ->and(DB::table('business_events')->where('action', 'envoi.confirmation.accordee')->count())->toBe(1);
})->with(array_keys(CFE_GESTES));

test('ENV-L4B un code ne sert qu\'une fois ; le suivant passe ; un code de secours aussi, une seule fois', function () {
    Carbon::setTestNow(Carbon::now('UTC'));
    $u = cfeCompte();
    $code = cfeCode($u);
    cfeGeste($this, $u, $code)->assertNotFound();
    cfeGeste($this, $u, $code)->assertForbidden()->assertJsonPath('error', 'confirmation_refusee');
    cfeGeste($this, $u, CFE_SECOURS)->assertNotFound();
    cfeGeste($this, $u->fresh(), CFE_SECOURS)->assertForbidden();
    Carbon::setTestNow();
});

test('ENV-L4B compte sans double authentification : 403 double_auth_requise, avec ou sans code', function () {
    $u = cfeCompte('owner', false);
    cfeGeste($this, $u, null)->assertForbidden()->assertJsonPath('error', 'double_auth_requise');
    cfeGeste($this, $u, '123456')->assertForbidden()->assertJsonPath('error', 'double_auth_requise');
});

test('ENV-L4B sans le droit : 403 interdit, et le code n\'est pas consommé', function () {
    $u = cfeCompte('admin');
    cfeGeste($this, $u, CFE_SECOURS)->assertForbidden()->assertJsonPath('error', 'interdit');
    expect($u->fresh()->totp_recovery_codes)->toHaveCount(1);
});

test('ENV-L4B cinq codes faux : 429, puis même un bon code est refusé jusqu\'à la fin du délai', function () {
    $u = cfeCompte();
    foreach (range(1, 5) as $_) {
        cfeGeste($this, $u, 'faux')->assertForbidden();
    }
    cfeGeste($this, $u, cfeCode($u))->assertStatus(429)->assertJsonPath('error', 'trop_d_essais');
    $this->travel(11)->minutes();
    cfeGeste($this, $u, CFE_SECOURS)->assertNotFound();
});

test('ENV-L4B méthode courriel : le code « geste » existant est accepté une seule fois, celui de connexion jamais', function () {
    config(['double_auth.actif' => true]);
    $u = cfeCompte('owner', false);
    $u->forceFill(['double_auth_methode' => 'email'])->save();
    foreach (['connexion' => '111111', 'geste' => '222222'] as $objet => $code) {
        DB::table('codes_connexion_courriel')->insert(['user_id' => $u->id, 'objet' => $objet, 'code_hash' => hash_hmac('sha256', $code, (string) config('app.key')), 'expire_le' => now()->addMinutes(5)->toIso8601String(), 'cree_le' => now()->toIso8601String()]);
    }
    expect(CodesConnexionCourriel::methode($u))->toBe('email');
    cfeGeste($this, $u, null)->assertForbidden()->assertJsonPath('methode', 'email');
    cfeGeste($this, $u, '111111')->assertForbidden();
    cfeGeste($this, $u, '222222')->assertNotFound();
    cfeGeste($this, $u, '222222')->assertForbidden();
});

test('ENV-L4B relever un plafond reste fermé : même avec le droit et un bon code, l\'API refuse et n\'écrit rien', function () {
    $u = cfeCompte();
    $this->actingAs($u)->withSession(['2fa_passed_at' => now()->toIso8601String()]);
    $origine = ['Origin' => 'http://localhost'];
    $corps = $this->getJson('/api/v1/envoi/reglages', $origine)->assertOk()->json();
    $corps['plafond_jour']++;
    $this->putJson('/api/v1/envoi/reglages', $corps, $origine + ['X-Code-Confirmation' => cfeCode($u)])->assertStatus(422)->assertJsonPath('error', 'assouplissement_refuse');
    expect(DB::table('envoi_reglages')->where('workspace_id', $u->current_workspace_id)->count())->toBe(0);
});
