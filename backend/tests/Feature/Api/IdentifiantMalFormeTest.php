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

test('un numero trop grand pour la base rend 404, dans chaque famille de routes', function (string $methode, string $chemin) {
    config(['crm.console_v2' => true]);
    $this->actingAs($this->proprietaire)->json($methode, '/api/v1' . str_replace('{n}', '99999999999999999999', $chemin))->assertNotFound();
})->with([
    'evenement' => ['GET', '/evenements/{n}'],
    'evenement, demarche' => ['PATCH', '/evenements/{n}/demarche'],
    'entreprise, historique' => ['GET', '/companies/{n}/historique-apporteurs'],
    'entreprise, taches' => ['GET', '/companies/{n}/taches'],
    'federation' => ['GET', '/federations/{n}'],
    'federation, demarche' => ['PATCH', '/federations/{n}/demarche'],
    'doublon, fusionner' => ['POST', '/doublons/{n}/fusionner'],
    'doublon, ignorer' => ['POST', '/doublons/{n}/ignorer'],
    'cellule de la carte' => ['GET', '/coverage/cells/{n}'],
    'rotation' => ['PUT', '/rotations/{n}'],
    'vue enregistree, lire' => ['GET', '/saved-views/{n}'],
    'vue enregistree, modifier' => ['PUT', '/saved-views/{n}'],
    'vue enregistree, retirer' => ['DELETE', '/saved-views/{n}'],
    'demande RGPD' => ['POST', '/rgpd/requests/{n}/process'],
    'console, affaire' => ['PATCH', '/crm/affaires/{n}'],
    'console, tache' => ['PATCH', '/crm/taches/{n}'],
    'console, personne' => ['GET', '/crm/personnes/{n}'],
    'console, proposition' => ['POST', '/crm/propositions/{n}/refuser'],
    'console, arbitrage' => ['POST', '/crm/arbitrage/{n}/dismiss'],
    'fusion, annuler' => ['POST', '/doublons/fusions/{n}/annuler'],
]);

test('GARDE : aucune route a numero n accepte un nombre que PHP ne peut pas lire', function () {
    $sansBorne = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($route) => str_starts_with($route->uri(), 'api/') && in_array('[0-9]+', $route->wheres, true))
        ->map(fn ($route) => $route->uri())->values()->all();

    expect($sansBorne)->toBe([]);
});

test('Envoi : un numero trop grand rend 404', function (string $methode, string $chemin) {
    DB::table('workspaces')->where('id', $this->proprietaire->current_workspace_id)->update(['settings' => json_encode(['produits' => ['envoi' => 'actif']])]);
    $this->actingAs($this->proprietaire);
    $this->getJson('/api/v1/envoi/domaines')->assertOk(); // temoin : le produit est ouvert

    $this->json($methode, '/api/v1/envoi' . str_replace(['{n}', '{u}'], ['99999999999999999999', (string) Str::uuid()], $chemin))->assertNotFound();
})->with([
    'message, restaurer' => ['POST', '/messages/{u}/versions/{n}/restaurer'],
    'message, valider' => ['POST', '/messages/{u}/versions/{n}/valider'],
    'brouillon, etape' => ['PUT', '/brouillons/{u}/etapes/{n}'],
    'domaine' => ['GET', '/domaines/{n}'],
    'serveur, sante' => ['GET', '/serveurs/{n}/sante'],
]);

test('un caractere nul dans l adresse rend 404', function (string $chemin) {
    $this->actingAs($this->proprietaire)->getJson('/api/v1' . $chemin)->assertNotFound();
})->with(['/companies/%00', '/media/1%00', '/listes-manuelles/%00/membres']);

test('TEMOIN : la meme erreur de base, sans rapport avec l adresse, reste une panne', function () {
    Route::middleware('api')->get('/api/v1/zz-panne/{id}', fn () => DB::select("SELECT 'zz'::uuid"));

    $this->getJson('/api/v1/zz-panne/abc')->assertStatus(500);
});
