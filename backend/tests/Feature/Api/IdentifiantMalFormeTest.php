<?php

use App\Models\User;
use App\Models\Workspace;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * RECETTE V1-V2 (24/12/2026) — une adresse mal recopiée (`/companies/abc`) rendait 500 : l'écran disait « le
 * serveur est en panne » d'une fiche qui n'existe pas. Un identifiant impossible est une ressource introuvable.
 */
beforeEach(function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    $espace = Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'id-' . Str::random(6), 'name' => 'Identifiants']);
    $this->proprietaire = User::create([
        'id' => (string) Str::uuid(), 'email' => 'id-' . Str::random(6) . '@example.test', 'name' => 'Identifiants',
        'password_hash' => Hash::make('SomePass!1234'), 'current_workspace_id' => $espace->id, 'first_login_completed_at' => now(),
    ]);
    setPermissionsTeamId($espace->id);
    $this->proprietaire->assignRole('owner');
});

test('un identifiant impossible dans l adresse rend 404, pas 500', function (string $methode, string $chemin) {
    $this->actingAs($this->proprietaire)->json($methode, '/api/v1' . $chemin)
        ->assertNotFound()->assertJsonPath('error', 'introuvable');
})->with([
    'texte pour un nombre' => ['GET', '/companies/abc'],
    'nombre trop grand' => ['GET', '/media/99999999999999999999'],
    'nombre pour un uuid' => ['PUT', '/users/1'],
    'liste' => ['GET', '/listes-manuelles/abc'],
    'segment' => ['GET', '/audiences/abc'],
]);

test('les routes a numero refusent un texte : 404', function (string $methode, string $chemin) {
    $this->actingAs($this->proprietaire)->json($methode, '/api/v1' . $chemin)->assertNotFound();
})->with([
    'rotation' => ['PUT', '/rotations/abc'],
    'cellule de la carte' => ['GET', '/coverage/cells/abc'],
    'vue enregistree, lire' => ['GET', '/saved-views/abc'],
    'vue enregistree, modifier' => ['PUT', '/saved-views/abc'],
    'vue enregistree, retirer' => ['DELETE', '/saved-views/abc'],
]);

test('TEMOIN : la meme erreur de base, sans rapport avec l adresse, reste une panne', function () {
    Route::middleware('api')->get('/api/v1/zz-panne/{id}', fn () => DB::select("SELECT 'zz'::uuid"));

    $this->getJson('/api/v1/zz-panne/abc')->assertStatus(500);
});
