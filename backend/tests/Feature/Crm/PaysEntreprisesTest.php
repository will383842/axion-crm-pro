<?php

/**
 * V1-31 — le filtre « Pays » de l'écran Entreprises n'a plus de liste codée :
 * `GET /companies/pays` rend les codes qui EXISTENT dans l'espace, avec leur nombre.
 *
 * Gardes : une base fictive FR + RO + BE propose BE sans changer une ligne de code ;
 * jamais un pays d'un autre espace ; une base vide ne propose rien.
 *
 * Fixtures FICTIVES (dépôt public).
 */

use App\Models\User;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function paysEspaceAvecUtilisateur(string $slug): array
{
    $espace = (string) Str::uuid();
    DB::table('workspaces')->insert([
        'id' => $espace, 'slug' => $slug . '-' . substr(str_replace('-', '', $espace), 0, 8), 'name' => $slug,
        'settings' => '{}', 'cost_cap_eur' => 100, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $user = User::create([
        'id' => (string) Str::uuid(), 'email' => Str::uuid() . '@example.test', 'name' => 'Pays',
        'password_hash' => Hash::make('PasswordTest12345!'), 'current_workspace_id' => $espace, 'first_login_completed_at' => now(),
    ]);
    app(PermissionRegistrar::class)->setPermissionsTeamId($espace);
    $user->assignRole('owner');

    return [$espace, $user];
}

function paysEntreprise(string $espace, string $pays, ?string $supprimeeLe = null): void
{
    $fr = $pays === 'FR';
    DB::table('companies')->insert([
        'workspace_id' => $espace,
        'siren' => $fr ? '9' . str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT) : null,
        'country_code' => $pays,
        'foreign_id' => $fr ? null : 'ZZ' . Str::random(8),
        'denomination' => 'ZZ PAYS ' . Str::random(6),
        'deleted_at' => $supprimeeLe,
        'created_at' => now(), 'updated_at' => now(),
    ]);
}

beforeEach(function () {
    Cache::flush();
    $this->seed(PermissionsAndRolesSeeder::class);
});

test('base fictive FR, RO et BE : BE est proposé sans changer le code', function () {
    [$espace, $user] = paysEspaceAvecUtilisateur('zz-pays');
    foreach (['FR', 'FR', 'FR', 'RO', 'RO', 'BE'] as $p) {
        paysEntreprise($espace, $p);
    }
    $this->actingAs($user);

    $reponse = $this->getJson('/api/v1/companies/pays')->assertOk();

    expect(collect($reponse->json('data'))->pluck('count', 'code')->all())
        ->toBe(['FR' => 3, 'RO' => 2, 'BE' => 1]);
});

test('jamais un pays d\'un autre espace', function () {
    [$espaceA, $userA] = paysEspaceAvecUtilisateur('zz-pays-a');
    [$espaceB] = paysEspaceAvecUtilisateur('zz-pays-b');
    paysEntreprise($espaceA, 'FR');
    paysEntreprise($espaceB, 'BE');
    paysEntreprise($espaceB, 'RO');
    $this->actingAs($userA);

    $codes = collect($this->getJson('/api/v1/companies/pays')->assertOk()->json('data'))->pluck('code')->all();

    expect($codes)->toBe(['FR']);
});

test('base vide : aucun pays proposé', function () {
    [, $user] = paysEspaceAvecUtilisateur('zz-pays-vide');
    $this->actingAs($user);

    expect($this->getJson('/api/v1/companies/pays')->assertOk()->json('data'))->toBe([]);
});

test('une fiche à la corbeille ne compte pas', function () {
    [$espace, $user] = paysEspaceAvecUtilisateur('zz-pays-corbeille');
    paysEntreprise($espace, 'FR');
    paysEntreprise($espace, 'BE', now()->toDateTimeString());
    $this->actingAs($user);

    $codes = collect($this->getJson('/api/v1/companies/pays')->assertOk()->json('data'))->pluck('code')->all();

    expect($codes)->toBe(['FR']);
});

test('sans authentification : 401', function () {
    $this->getJson('/api/v1/companies/pays')->assertUnauthorized();
});
