<?php

/**
 * Réinviter une adresse dont le compte a été FERMÉ dans cet espace le rouvre, sans rien rendre de l'ancien accès :
 * rôle de la nouvelle invitation, ni ancien mot de passe, ni session, ni jeton, ni double authentification.
 * Compte d'un autre espace, ou fermé par une demande d'effacement : même refus que pour toute adresse prise. Données fictives.
 */

use App\Models\User;
use App\Models\Workspace;
use App\Services\Dedup\DeduplicationService;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const RCF_ADRESSE = 'personne-fermee@example.test';
const RCF_PRISE = 'Cette adresse est déjà utilisée par un compte.';

beforeEach(function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->ws = rcfEspace();
    $this->proprietaire = rcfCompte($this->ws, 'owner');
    $this->actingAs($this->proprietaire);
});

function rcfEspace(): string
{
    return (string) Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'rcf-' . Str::lower(Str::random(8)), 'name' => 'WS', 'settings' => []])->id;
}

function rcfCompte(string $ws, string $role, ?string $adresse = null): User
{
    $u = User::create([
        'id' => (string) Str::uuid(), 'email' => $adresse ?? Str::uuid() . '@example.test', 'name' => 'Ancien Nom',
        'password_hash' => Hash::make('AncienMotDePasse2026!'), 'current_workspace_id' => $ws, 'first_login_completed_at' => now(),
    ]);
    DB::table('user_workspaces')->insert(['user_id' => $u->id, 'workspace_id' => $ws, 'role_slug' => $role, 'joined_at' => now()]);
    setPermissionsTeamId($ws);
    $u->assignRole($role);

    return $u;
}

function rcfInviter(string $role = 'viewer', string $adresse = RCF_ADRESSE): TestResponse
{
    return test()->postJson('/api/v1/users', ['email' => $adresse, 'name' => 'Nouveau Nom', 'role' => $role]);
}

function rcfFermer(User $u): void
{
    test()->deleteJson('/api/v1/users/' . $u->id)->assertOk();
}

test('le compte fermé rouvre, avec le seul rôle de la nouvelle invitation, et revient dans la liste', function () {
    $u = rcfCompte($this->ws, 'admin', RCF_ADRESSE);
    setPermissionsTeamId($this->ws);
    $u->givePermissionTo('data.export');
    rcfFermer($u);

    rcfInviter('viewer', 'Personne-Fermee@example.test')->assertCreated()
        ->assertJsonPath('rouvert', true)->assertJsonPath('data.id', (string) $u->id)
        ->assertJsonPath('data.name', 'Nouveau Nom')->assertJsonPath('data.roles', ['viewer']);

    setPermissionsTeamId($this->ws);
    $relu = User::findOrFail($u->id);
    expect($relu->getRoleNames()->all())->toBe(['viewer'])->and($relu->getDirectPermissions())->toBeEmpty();
    $lien = DB::table('user_workspaces')->where('user_id', $u->id)->where('workspace_id', $this->ws)->sole();
    expect($lien->role_slug)->toBe('viewer')->and($lien->revoked_at)->toBeNull()->and($lien->joined_at)->toBeNull();
    expect(array_column($this->getJson('/api/v1/users')->json('data'), 'email'))->toContain(RCF_ADRESSE);
});

test('rien de l’ancien accès ne survit', function () {
    $u = rcfCompte($this->ws, 'operator', RCF_ADRESSE);
    $u->forceFill(['totp_secret' => 'ABCDEFGHIJKLMNOP', 'totp_enabled_at' => now(), 'totp_recovery_codes' => ['x'], 'failed_login_count' => 4, 'locked_until' => now()->addHour()])->save();
    DB::table('users')->where('id', $u->id)->update(['double_auth_methode' => 'email', 'remember_token' => 'ancien-souvenir']);
    rcfFermer($u);
    // Traces restées, ou arrivées, après la fermeture.
    DB::table('personal_access_tokens')->insert(['tokenable_type' => User::class, 'tokenable_id' => $u->id, 'name' => 'ancien', 'token' => hash('sha256', 'ancien'), 'abilities' => '["*"]', 'created_at' => now()]);
    $ancienLien = Str::random(64);
    DB::table('magic_links')->insert(['id' => (string) Str::uuid(), 'user_id' => $u->id, 'email' => RCF_ADRESSE, 'token_hash' => hash('sha256', $ancienLien), 'expires_at' => now()->addMinutes(10), 'created_at' => now()]);
    DB::table('password_reset_tokens')->updateOrInsert(['email' => RCF_ADRESSE], ['token' => hash('sha256', 'ancien'), 'created_at' => now()]);
    DB::table('appareils_confiance')->insert(['user_id' => $u->id, 'jeton_hash' => 'ancien', 'nom' => 'Appareil', 'expire_le' => now()->addDays(20)]);
    DB::table('codes_connexion_courriel')->insert(['user_id' => $u->id, 'objet' => 'connexion', 'code_hash' => 'ancien', 'expire_le' => now()->addMinutes(10)]);
    DB::table('users')->where('id', $u->id)->update(['sessions_valides_depuis' => null]);

    rcfInviter()->assertCreated();

    $l = DB::table('users')->where('id', $u->id)->sole();
    expect($l->deleted_at)->toBeNull()->and($l->password_hash)->toBeNull()
        ->and($l->totp_secret)->toBeNull()->and($l->totp_enabled_at)->toBeNull()->and($l->totp_recovery_codes)->toBeNull()
        ->and($l->double_auth_methode)->toBeNull()->and($l->first_login_completed_at)->toBeNull()
        ->and($l->sessions_valides_depuis)->not->toBeNull()->and($l->remember_token)->not->toBe('ancien-souvenir')
        ->and((int) $l->failed_login_count)->toBe(0)->and($l->locked_until)->toBeNull();
    expect(DB::table('personal_access_tokens')->where('tokenable_id', $u->id)->count())->toBe(0)
        ->and(DB::table('magic_links')->where('user_id', $u->id)->whereNull('consumed_at')->count())->toBe(0)
        ->and(DB::table('appareils_confiance')->where('user_id', $u->id)->whereNull('retire_le')->count())->toBe(0)
        ->and(DB::table('codes_connexion_courriel')->where('user_id', $u->id)->whereNull('remplace_le')->count())->toBe(0)
        ->and(DB::table('password_reset_tokens')->where('email', RCF_ADRESSE)->value('token'))->not->toBe(hash('sha256', 'ancien'));

    app('auth')->forgetGuards();
    $this->withHeader('Origin', 'http://localhost')->postJson('/api/v1/auth/login', ['email' => RCF_ADRESSE, 'password' => 'AncienMotDePasse2026!'])->assertStatus(422);
    $this->withHeader('Origin', 'http://localhost')->postJson('/api/v1/auth/magic-link/verify', ['token' => $ancienLien])->assertStatus(401);
});

test('la réouverture laisse une trace au journal, sans l’adresse', function () {
    $u = rcfCompte($this->ws, 'viewer', RCF_ADRESSE);
    rcfFermer($u);
    rcfInviter('operator')->assertCreated();

    $trace = DB::table('business_events')->where('action', 'compte.invite')->sole();
    expect($trace->resource_id)->toBe((string) $u->id)->and((string) $trace->context)->not->toContain('personne-fermee');
    expect(json_decode((string) $trace->context, true))->toMatchArray(['role' => 'operator', 'reouverture' => true]);
});

test('mêmes droits que pour inviter : un administrateur ne rouvre pas un compte en propriétaire', function () {
    $u = rcfCompte($this->ws, 'viewer', RCF_ADRESSE);
    rcfFermer($u);
    $this->actingAs(rcfCompte($this->ws, 'admin'));
    rcfInviter('owner')->assertForbidden();
    expect(User::withTrashed()->findOrFail($u->id)->trashed())->toBeTrue();

    $this->actingAs(rcfCompte($this->ws, 'operator'));
    rcfInviter()->assertForbidden();
});

test('un compte fermé d’un autre espace reste fermé : le refus est celui de toute adresse prise', function () {
    $autre = rcfEspace();
    $u = rcfCompte($autre, 'viewer', RCF_ADRESSE);
    $this->actingAs(rcfCompte($autre, 'owner'));
    rcfFermer($u);

    $this->actingAs($this->proprietaire);
    $ferme = rcfInviter()->assertStatus(422)->assertJsonPath('errors.email.0', RCF_PRISE)->json();
    rcfCompte($autre, 'viewer', 'personne-ouverte@example.test');
    expect(rcfInviter(adresse: 'personne-ouverte@example.test')->assertStatus(422)->json())->toBe($ferme)
        ->and(User::withTrashed()->findOrFail($u->id)->trashed())->toBeTrue();
});

test('un compte qui garde un accès dans un autre espace ne rouvre pas : cet accès reviendrait avec lui', function (string $reste) {
    $autre = rcfEspace();
    $u = rcfCompte($this->ws, 'viewer', RCF_ADRESSE);
    if ($reste === 'appartenance') {
        DB::table('user_workspaces')->insert(['user_id' => $u->id, 'workspace_id' => $autre, 'role_slug' => 'admin']);
    } else {
        setPermissionsTeamId($autre);
        $u->unsetRelation('roles')->assignRole('admin');
    }
    rcfFermer($u);

    rcfInviter()->assertStatus(422)->assertJsonPath('errors.email.0', RCF_PRISE);
    expect(User::withTrashed()->findOrFail($u->id)->trashed())->toBeTrue();
})->with(['appartenance', 'rôle']);

test('un compte ouvert, ou fermé par une demande d’effacement, n’est pas touché', function () {
    $u = rcfCompte($this->ws, 'viewer', RCF_ADRESSE);
    rcfInviter('admin')->assertStatus(422);
    expect(DB::table('users')->where('id', $u->id)->value('password_hash'))->not->toBeNull();

    // `GdprErasureService` pose `deleted_at` sans révoquer l'appartenance : ce n'est pas le geste « Fermer ».
    DB::table('users')->where('id', $u->id)->update(['deleted_at' => now()]);
    rcfInviter('admin')->assertStatus(422)->assertJsonPath('errors.email.0', RCF_PRISE);
});

test('un compte fermé puis visé par un effacement ne rouvre plus', function (bool $dejaOpposee, string $ou) {
    $u = rcfCompte($this->ws, 'viewer', RCF_ADRESSE);
    if ($dejaOpposee) {
        app(DeduplicationService::class)->addOptOut(RCF_ADRESSE, null, 'gdpr_art21_console', 'gdpr_art21');
    }
    rcfFermer($u);
    $appartenance = DB::table('user_workspaces')->where('user_id', $u->id)->sole();
    $espace = $ou === 'ici' ? $this->ws : rcfEspace();
    if ($ou === 'ailleurs') {
        $this->actingAs(rcfCompte($espace, 'owner'));
    }
    $demande = DB::table('rgpd_requests')->insertGetId(['workspace_id' => $espace, 'type' => 'erasure', 'status' => 'pending', 'subject_email' => 'Personne-Fermee@Example.test', 'requested_at' => now()]);
    $this->postJson("/api/v1/rgpd/requests/{$demande}/process")->assertOk();

    $this->actingAs($this->proprietaire);
    rcfInviter()->assertStatus(422)->assertJsonPath('errors.email.0', RCF_PRISE);
    expect(User::withTrashed()->findOrFail($u->id)->trashed())->toBeTrue()
        ->and(DB::table('user_workspaces')->where('user_id', $u->id)->sole())->toEqual($appartenance); // la date de fermeture reste
})->with([[false, 'ici'], [true, 'ici'], [false, 'ailleurs'], [true, 'ailleurs']]);

test('chaque preuve d’effacement suffit seule ; une demande rejetée ou une autre opposition ne bloque pas', function (Closure $trace, int $attendu) {
    $u = rcfCompte($this->ws, 'viewer', RCF_ADRESSE);
    rcfFermer($u);
    $trace($this->ws, $u);
    rcfInviter()->assertStatus($attendu);
})->with([
    'demande en attente' => [fn (string $ws) => rcfDemande($ws, 'erasure', 'pending'), 422],
    'demande rejetée' => [fn (string $ws) => rcfDemande($ws, 'erasure', 'rejected'), 201],
    'demande d’accès' => [fn (string $ws) => rcfDemande($ws, 'access', 'done'), 201],
    'opposition née d’un effacement' => [fn () => app(DeduplicationService::class)->addOptOut(RCF_ADRESSE, null, 'gdpr_erasure_bisystem', 'gdpr_art17'), 422],
    'opposition du site, sous une source d’effacement' => [fn () => app(DeduplicationService::class)->addOptOut(RCF_ADRESSE, null, 'gdpr_erasure_demande_site', 'gdpr_art21'), 201],
    'opposition simple' => [fn () => app(DeduplicationService::class)->addOptOut(RCF_ADRESSE, null, 'registre_manuel'), 201],
    'marque du compte' => [fn (string $ws, User $u) => DB::table('users')->where('id', $u->id)->update(['deleted_at' => now()->addMinutes(2)]), 422],
]);

function rcfDemande(string $ws, string $type, string $statut): void
{
    DB::table('rgpd_requests')->insert(['workspace_id' => $ws, 'type' => $type, 'status' => $statut, 'subject_email' => RCF_ADRESSE, 'requested_at' => now()]);
}

test('un ancien propriétaire ne revient que par un propriétaire, même avec un rôle plus bas', function () {
    $u = rcfCompte($this->ws, 'owner', RCF_ADRESSE);
    rcfFermer($u);
    $this->actingAs(rcfCompte($this->ws, 'admin'));
    rcfInviter('viewer')->assertForbidden();
    expect(User::withTrashed()->findOrFail($u->id)->trashed())->toBeTrue();
    $this->actingAs($this->proprietaire);
    rcfInviter('viewer')->assertCreated();
});

test('journal en échec : le compte reste fermé', function () {
    $u = rcfCompte($this->ws, 'viewer', RCF_ADRESSE);
    rcfFermer($u);
    DB::unprepared("CREATE FUNCTION zz_rcf() RETURNS trigger AS \$f\$ BEGIN RAISE EXCEPTION 'journal simulé en échec'; END \$f\$ LANGUAGE plpgsql;
        CREATE TRIGGER zz_rcf BEFORE INSERT ON business_events FOR EACH ROW EXECUTE FUNCTION zz_rcf();");
    rcfInviter()->assertStatus(503);
    expect(User::withTrashed()->findOrFail($u->id)->trashed())->toBeTrue();
});
