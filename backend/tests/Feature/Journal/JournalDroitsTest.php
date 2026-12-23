<?php

use App\Crm\Journal\JournalActions;
use App\Models\User;
use App\Models\Workspace;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/* CRM v2 · L8-03 — droits et comptes journalisés, écriture stricte. Données fictives. */
uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->espace = Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'ws-j83', 'name' => 'WS', 'settings' => []]);
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->espace->id);
});

function j83Compte(string $espaceId, string $role): User
{
    $u = User::create([
        'id' => (string) Str::uuid(), 'email' => Str::uuid() . '@example.test', 'name' => 'Personne factice',
        'password_hash' => Hash::make('MotDePasseDeTest12345!'), 'current_workspace_id' => $espaceId,
        'first_login_completed_at' => now(),
    ]);
    $u->assignRole($role);

    return $u;
}

/** @return list<object> */
function j83Lignes(string $action): array
{
    return DB::table('business_events')->where('action', $action)->get()->all();
}

test('changement de rôle : une ligne role.change avec avant et apres', function () {
    $admin = j83Compte($this->espace->id, 'owner');
    $cible = j83Compte($this->espace->id, 'viewer');
    $this->actingAs($admin);

    $this->putJson('/api/v1/users/' . $cible->id, ['role' => 'operator'])->assertOk();

    $l = j83Lignes('role.change');
    expect($l)->toHaveCount(1)
        ->and($l[0]->resource_type)->toBe('user')->and($l[0]->resource_id)->toBe((string) $cible->id)
        ->and($l[0]->actor_user_id)->toBe((string) $admin->id);
    $ctx = json_decode($l[0]->context, true);
    expect($ctx['avant'])->toBe('viewer')->and($ctx['apres'])->toBe('operator');
});

test('modifier seulement le nom n’écrit pas de role.change', function () {
    $this->actingAs(j83Compte($this->espace->id, 'owner'));
    $cible = j83Compte($this->espace->id, 'viewer');

    $this->putJson('/api/v1/users/' . $cible->id, ['name' => 'Autre nom'])->assertOk();

    expect(j83Lignes('role.change'))->toBeEmpty();
});

test('invitation : compte.invite, adresse non stockée en clair (empreinte)', function () {
    $this->actingAs(j83Compte($this->espace->id, 'owner'));

    $this->postJson('/api/v1/users', ['email' => 'Invite.Fictif@example.test', 'name' => 'Invité', 'role' => 'operator'])->assertCreated();

    $l = j83Lignes('compte.invite');
    expect($l)->toHaveCount(1);
    $brut = (string) $l[0]->context;
    expect(strtolower($brut))->not->toContain('invite.fictif')->not->toContain('@example.test');
    $ctx = json_decode($brut, true);
    expect($ctx['empreinte_adresse'])->toMatch('/^[0-9a-f]{64}$/')->and($ctx['role'])->toBe('operator');
});

test('fermeture : compte.ferme', function () {
    $this->actingAs(j83Compte($this->espace->id, 'owner'));
    $cible = j83Compte($this->espace->id, 'viewer');

    $this->deleteJson('/api/v1/users/' . $cible->id)->assertOk();

    $l = j83Lignes('compte.ferme');
    expect($l)->toHaveCount(1)->and($l[0]->resource_id)->toBe((string) $cible->id);
});

test('journal en échec : geste annulé, rôle inchangé, 503', function () {
    $this->actingAs(j83Compte($this->espace->id, 'owner'));
    $cible = j83Compte($this->espace->id, 'viewer');
    DB::unprepared(<<<'SQL'
        CREATE FUNCTION zz_j83_echec() RETURNS trigger AS $f$ BEGIN RAISE EXCEPTION 'journal simulé en échec'; END $f$ LANGUAGE plpgsql;
        CREATE TRIGGER zz_j83 BEFORE INSERT ON business_events FOR EACH ROW EXECUTE FUNCTION zz_j83_echec();
    SQL);

    $this->putJson('/api/v1/users/' . $cible->id, ['role' => 'admin'])->assertStatus(503);

    setPermissionsTeamId($this->espace->id);
    expect(DB::table('user_workspaces')->where('user_id', $cible->id)->value('role_slug'))->not->toBe('admin')
        ->and($cible->fresh()->hasRole('viewer'))->toBeTrue();
});

test('aucun champ password ou token ne survit dans context', function () {
    $this->actingAs(j83Compte($this->espace->id, 'owner'));
    app(JournalActions::class)->ecrire('zz.test', 'user', 'x', [
        'password' => 'a', 'Mot_de_passe_token' => 'b', 'sous' => ['api_token' => 'c', 'ok' => 1], 'ok' => 2,
    ]);

    $ctx = json_decode((string) j83Lignes('zz.test')[0]->context, true);
    expect($ctx)->toEqual(['sous' => ['ok' => 1], 'ok' => 2]);
});
