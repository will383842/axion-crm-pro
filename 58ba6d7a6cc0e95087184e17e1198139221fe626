<?php

/** Saisie à la main d'un contact presse : un doublon refusé par la base répond 409 en clair, pas 500. Données fictives. */

use App\Models\User;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $espace = (string) Str::uuid();
    DB::table('workspaces')->insert([
        'id' => $espace, 'slug' => 'ws-saisie-presse', 'name' => 'WS', 'settings' => '{}',
        'cost_cap_eur' => 100, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $moi = User::create([
        'id' => (string) Str::uuid(), 'email' => Str::uuid() . '@example.test', 'name' => 'Console',
        'password_hash' => Hash::make('PasswordTest12345!'), 'current_workspace_id' => $espace, 'first_login_completed_at' => now(),
    ]);
    $this->seed(PermissionsAndRolesSeeder::class);
    app(PermissionRegistrar::class)->setPermissionsTeamId($espace);
    $moi->assignRole('owner');
    $this->actingAs($moi);
});

test('un profil LinkedIn déjà pris : 409 lisible, à la création forcée comme à la modification', function () {
    $profil = 'https://www.linkedin.com/in/zz-personne-factice';
    $this->postJson('/api/v1/journalists', ['last_name' => 'ZZPREMIER', 'linkedin_url' => $profil])->assertCreated();

    $this->postJson('/api/v1/journalists?force=1', ['last_name' => 'ZZSECOND', 'linkedin_url' => $profil])
        ->assertStatus(409)->assertJsonPath('error', 'meme_profil_linkedin')
        ->assertJsonPath('message', 'Ce profil LinkedIn est déjà sur une autre fiche.');

    $autre = $this->postJson('/api/v1/journalists', ['last_name' => 'ZZTROISIEME'])->assertCreated()->json('data.id');
    $this->patchJson("/api/v1/journalists/{$autre}", ['linkedin_url' => $profil])
        ->assertStatus(409)->assertJsonPath('error', 'meme_profil_linkedin');

    expect(DB::table('journalists')->where('linkedin_slug', 'zz-personne-factice')->count())->toBe(1);
});
