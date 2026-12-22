<?php

/**
 * L8-09 — `crm:droits:verifier` : lecture seule, échoue et NOMME (identifiant) tout compte incohérent.
 */

use App\Models\User;
use App\Models\Workspace;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->espace = Workspace::create([
        'id' => (string) Str::uuid(), 'slug' => 'ws-droits', 'name' => 'WS', 'settings' => [],
    ]);
    setPermissionsTeamId($this->espace->id);
});

function compteDroits(string $espaceId, string $role): User
{
    $u = User::create([
        'id' => (string) Str::uuid(),
        'email' => Str::uuid() . '@example.test',
        'name' => 'Personne factice',
        'password_hash' => Hash::make('MotDePasseDeTest12345!'),
        'current_workspace_id' => $espaceId,
        'first_login_completed_at' => now(),
    ]);
    DB::table('user_workspaces')->insert(['user_id' => $u->id, 'workspace_id' => $espaceId, 'role_slug' => $role, 'joined_at' => now()]);
    setPermissionsTeamId($espaceId);
    $u->assignRole($role);

    return $u;
}

test('des comptes cohérents : la commande réussit', function () {
    compteDroits($this->espace->id, 'admin');
    compteDroits($this->espace->id, 'viewer');

    expect(Artisan::call('crm:droits:verifier'))->toBe(0);
});

test('un role_slug falsifié fait échouer la commande et nomme le compte, pas son adresse', function () {
    $sain = compteDroits($this->espace->id, 'viewer');
    $falsifie = compteDroits($this->espace->id, 'viewer');
    DB::table('user_workspaces')->where('user_id', $falsifie->id)->update(['role_slug' => 'owner']);

    $code = Artisan::call('crm:droits:verifier');
    $sortie = Artisan::output();

    expect($code)->toBe(1)
        ->and($sortie)->toContain((string) $falsifie->id)
        ->and($sortie)->not->toContain((string) $sain->id)
        ->and($sortie)->not->toContain('@example.test');
});

test('un compte sans aucun rôle Spatie est signalé', function () {
    $u = compteDroits($this->espace->id, 'operator');
    DB::table('model_has_roles')->where('model_id', $u->id)->delete();

    expect(Artisan::call('crm:droits:verifier'))->toBe(1)
        ->and(Artisan::output())->toContain((string) $u->id);
});

test('la commande n’écrit rien', function () {
    $u = compteDroits($this->espace->id, 'viewer');
    DB::table('user_workspaces')->where('user_id', $u->id)->update(['role_slug' => 'admin']);
    $compter = fn () => [
        DB::table('users')->count(), DB::table('user_workspaces')->count(),
        DB::table('model_has_roles')->count(), DB::table('role_has_permissions')->count(),
        DB::table('user_workspaces')->where('user_id', $u->id)->value('role_slug'),
    ];
    $avant = $compter();

    Artisan::call('crm:droits:verifier');

    expect($compter())->toBe($avant);
});

test('un rôle abaissé donne 403 à la requête suivante', function () {
    $u = compteDroits($this->espace->id, 'admin');
    $this->actingAs($u);
    $this->getJson('/api/v1/users')->assertOk();

    DB::table('user_workspaces')->where('user_id', $u->id)->update(['role_slug' => 'viewer']);
    setPermissionsTeamId($this->espace->id);
    $u->syncRoles(['viewer']);

    $this->getJson('/api/v1/users')->assertForbidden();
});
