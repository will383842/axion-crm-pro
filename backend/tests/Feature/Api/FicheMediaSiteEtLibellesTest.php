<?php

/** Fiche média : l'état du site part avec elle ; export des médias en mots français. Données fictives. */

use App\Crm\Presse\SiteMedia;
use App\Models\User;
use App\Models\Workspace;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->ws = (string) Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'fm-' . Str::random(8), 'name' => 'Fm'])->id;
    $u = User::create(['id' => (string) Str::uuid(), 'email' => 'u-' . Str::random(8) . '@exemple.test', 'name' => 'Compte test',
        'password_hash' => 'x', 'current_workspace_id' => $this->ws, 'first_login_completed_at' => now()]);
    setPermissionsTeamId($this->ws);
    $u->assignRole('admin');
    $this->actingAs($u);
});

test('la fiche dit si le site est vérifié, comme la liste', function () {
    $marqueur = ['statut' => 'a-confirmer', 'url' => 'https://gazette.exemple.test'];
    $entreprise = (int) DB::table('companies')->insertGetId(['workspace_id' => $this->ws, 'siren' => '900000001', 'denomination' => 'ZZ Gazette',
        'metadata' => json_encode([SiteMedia::CLE => $marqueur]), 'created_at' => now(), 'updated_at' => now()]);
    $id = (int) DB::table('media')->insertGetId(['workspace_id' => $this->ws, 'name' => 'ZZ Gazette', 'media_type' => 'presse_hebdo', 'company_id' => $entreprise,
        'website' => 'https://gazette.exemple.test', 'created_at' => now(), 'updated_at' => now()]);

    $liste = $this->getJson('/api/v1/media')->assertOk()->json('data.0');
    $fiche = $this->getJson("/api/v1/media/{$id}")->assertOk()->json('data');
    expect($fiche)->toHaveKeys(['site_verifie', 'site_statut'])
        ->and([$fiche['site_verifie'], $fiche['site_statut']])->toBe([$liste['site_verifie'], $liste['site_statut']])->toBe([null, 'a-confirmer']);
});

test('l’export écrit des mots, pas des codes', function () {
    DB::table('media')->insert(['workspace_id' => $this->ws, 'name' => 'ZZ Hebdo', 'media_type' => 'presse_hebdo', 'periodicity' => 'mensuel',
        'diffusion_zone' => 'departemental', 'region_code' => '84', 'department_code' => '69', 'created_at' => now(), 'updated_at' => now()]);
    $csv = $this->get('/api/v1/media/export')->assertOk()->streamedContent();
    expect($csv)->toContain('Presse hebdomadaire')->toContain('Départementale')->toContain('Auvergne-Rhône-Alpes')->toContain('Mensuel')->not->toContain('presse_hebdo');
});
