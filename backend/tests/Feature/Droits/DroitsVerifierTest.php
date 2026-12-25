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

test('une permission directe donnée à un compte fait échouer la commande', function () {
    $u = compteDroits($this->espace->id, 'viewer');
    $permission = DB::table('permissions')->where('name', 'users.manage')->first();
    DB::table('model_has_permissions')->insert([
        'permission_id' => $permission->id, 'model_type' => $u->getMorphClass(),
        'model_id' => $u->id, 'team_id' => $this->espace->id,
    ]);

    expect(Artisan::call('crm:droits:verifier'))->toBe(1)
        ->and(Artisan::output())->toContain((string) $u->id)->not->toContain('@example.test');
});

test('un rôle Spatie sur un lien révoqué ou absent fait échouer la commande', function () {
    $revoque = compteDroits($this->espace->id, 'owner');
    DB::table('user_workspaces')->where('user_id', $revoque->id)->update(['revoked_at' => now()]);
    $sansLien = compteDroits($this->espace->id, 'admin');
    DB::table('user_workspaces')->where('user_id', $sansLien->id)->delete();
    $sain = compteDroits($this->espace->id, 'viewer');

    expect(Artisan::call('crm:droits:verifier'))->toBe(1);
    $sortie = Artisan::output();
    expect($sortie)->toContain((string) $revoque->id)->toContain((string) $sansLien->id)
        ->and($sortie)->not->toContain((string) $sain->id);
});

test('un rôle d’équipe nommé viewer ne passe pas pour le rôle global', function () {
    $u = compteDroits($this->espace->id, 'viewer');
    $perm = DB::table('permissions')->where('name', 'users.manage')->first();
    $roleEquipe = DB::table('roles')->insertGetId([
        'name' => 'viewer', 'guard_name' => 'web', 'team_id' => $this->espace->id,
        'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('role_has_permissions')->insert(['permission_id' => $perm->id, 'role_id' => $roleEquipe]);
    DB::table('model_has_roles')->where('model_id', $u->id)->update(['role_id' => $roleEquipe]);

    expect(Artisan::call('crm:droits:verifier'))->toBe(1)
        ->and(Artisan::output())->toContain((string) $u->id);
});

test('une matrice de production qui s’écarte de l’instantané fait échouer la commande', function () {
    compteDroits($this->espace->id, 'viewer');
    expect(Artisan::call('crm:droits:verifier'))->toBe(0);

    $viewer = DB::table('roles')->whereNull('team_id')->where('name', 'viewer')->value('id');
    $export = DB::table('permissions')->where('name', 'data.export')->value('id');
    DB::table('role_has_permissions')->insert(['permission_id' => $export, 'role_id' => $viewer]);

    expect(Artisan::call('crm:droits:verifier'))->toBe(1)
        ->and(Artisan::output())->toContain('viewer')->toContain('data.export');
});

test('la règle de lecture des espaces désignés par leur nom est annoncée, avec le nombre de propriétaires principaux', function () {
    config(['crm.ingest.business_workspace' => 'ws-droits']);
    compteDroits($this->espace->id, 'owner');
    compteDroits($this->espace->id, 'admin');
    $revoque = compteDroits($this->espace->id, 'owner');
    DB::table('user_workspaces')->where('user_id', $revoque->id)->update(['revoked_at' => now()]);

    Artisan::call('crm:droits:verifier');
    expect(Artisan::output())->toContain('companies.view')->toContain('propriétaire de l’espace principal')->toContain('1 propriétaire(s)');

    config(['crm.ingest.business_workspace' => 'zz-inconnu']);
    Artisan::call('crm:droits:verifier');
    expect(Artisan::output())->toContain('Espace principal absent');
});

test('l’espace principal sans propriétaire ACTIF fait échouer la commande, avec le remède ; un propriétaire qui peut entrer suffit', function (string $cas) {
    config(['crm.ingest.business_workspace' => 'ws-droits']);
    compteDroits($this->espace->id, 'admin');
    $u = $cas === 'aucun' ? null : compteDroits($this->espace->id, 'owner');
    if ($cas === 'compte fermé') {
        DB::table('users')->where('id', $u->id)->update(['deleted_at' => now()]);
    } elseif ($cas === 'invité sans mot de passe') {
        DB::table('users')->where('id', $u->id)->update(['password_hash' => null]);
    }
    $attendu = $cas === 'actif' ? 0 : 1;
    foreach (['axion', 'axion_app'] as $role) { // en production, le rôle applicatif lit ces tables sans contexte d'espace
        DB::statement("SET LOCAL ROLE {$role}");
        $code = Artisan::call('crm:droits:verifier');
        $sortie = Artisan::output();
        expect($code)->toBe($attendu)->and(str_contains($sortie, 'n’a aucun propriétaire actif'))->toBe($attendu === 1)->and($sortie)->not->toContain('@example.test');
    }
})->with(['aucun', 'compte fermé', 'invité sans mot de passe', 'actif']);
