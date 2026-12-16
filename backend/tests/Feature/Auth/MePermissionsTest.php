<?php

use App\Models\User;
use App\Models\Workspace;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * V1-29 — `/auth/me` renvoie `permissions` (lecture seule). La source unique est le semeur :
 * le test compare la réponse à ce que le semeur a posé pour le rôle, il ne recopie aucune liste.
 */
beforeEach(function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->workspace = Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'ws-me', 'name' => 'WS', 'settings' => []]);
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->workspace->id);
});

function moiAvecRole(string $workspaceId, string $role): User
{
    $u = User::create([
        'id' => (string) Str::uuid(),
        'email' => Str::uuid() . '@example.com',
        'name' => 'U',
        'password_hash' => Hash::make('PasswordTest12345!'),
        'current_workspace_id' => $workspaceId,
        'first_login_completed_at' => now(),
    ]);
    $u->assignRole($role);

    return $u;
}

function droitsDuSemeur(string $role): array
{
    $liste = DB::table('role_has_permissions')
        ->join('roles', 'roles.id', '=', 'role_has_permissions.role_id')
        ->join('permissions', 'permissions.id', '=', 'role_has_permissions.permission_id')
        ->where('roles.name', $role)->whereNull('roles.team_id')
        ->pluck('permissions.name')->all();
    sort($liste);

    return $liste;
}

test('/auth/me renvoie les permissions du rôle, telles que le semeur les pose', function (string $role) {
    $this->actingAs(moiAvecRole($this->workspace->id, $role));

    $reponse = $this->getJson('/api/v1/auth/me')->assertOk();

    expect($reponse->json('permissions'))->toBe(droitsDuSemeur($role));
    expect($reponse->json('roles'))->toContain($role);
})->with(['owner', 'admin', 'operator', 'viewer']);

test('un lecteur n’a ni users.manage ni audit.view ni contacts.view_pii ; seul le propriétaire a workspaces.manage', function () {
    $this->actingAs(moiAvecRole($this->workspace->id, 'viewer'));
    $viewer = $this->getJson('/api/v1/auth/me')->json('permissions');
    expect($viewer)->not->toContain('users.manage')->not->toContain('audit.view')->not->toContain('contacts.view_pii');

    $this->actingAs(moiAvecRole($this->workspace->id, 'admin'));
    expect($this->getJson('/api/v1/auth/me')->json('permissions'))->toContain('users.manage')->not->toContain('workspaces.manage');

    $this->actingAs(moiAvecRole($this->workspace->id, 'owner'));
    expect($this->getJson('/api/v1/auth/me')->json('permissions'))->toContain('workspaces.manage');
});
