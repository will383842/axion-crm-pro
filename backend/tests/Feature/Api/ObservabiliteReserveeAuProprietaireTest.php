<?php

/**
 * « ÉTAT DES SERVEURS » : le menu réserve la page à `workspaces.manage`
 * (propriétaire). La route de son contenu demande le même droit.
 *
 * Fixtures FICTIVES (dépôt public).
 */

use App\Models\User;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('le résumé de l’état des serveurs n’est servi qu’au propriétaire', function (string $role, int $attendu) {
    Cache::flush();
    $this->seed(PermissionsAndRolesSeeder::class);
    $ws = F::espace('zz-obs-' . $role);
    $compte = User::create([
        'id' => (string) Str::uuid(), 'email' => 'obs-' . $role . '@example.invalid', 'name' => 'ZZ ' . $role,
        'password_hash' => Hash::make('PasswordTest12345!'), 'current_workspace_id' => $ws, 'first_login_completed_at' => now(),
    ]);
    setPermissionsTeamId($ws);
    $compte->assignRole($role);

    $this->actingAs($compte)->getJson('/api/v1/observability/summary')->assertStatus($attendu);
})->with([
    'propriétaire' => ['owner', 200],
    'administrateur' => ['admin', 403],
    'opérateur' => ['operator', 403],
    'lecteur' => ['viewer', 403],
]);
