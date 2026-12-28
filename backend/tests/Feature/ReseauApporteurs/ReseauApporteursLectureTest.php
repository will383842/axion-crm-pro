<?php

/**
 * V2-31 — lecture des apporteurs sous contrat : liste et fiche, rien d'autre. Références inventées.
 */

use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\OriginesJeu;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    config(['crm.console_v2' => true]);
    $this->axion = OriginesJeu::espace('axion-ia');
    $compte = OriginesJeu::utilisateur($this->axion->id, 'viewer', 'ra.viewer@example.invalid');
    $this->espace = (string) DB::table('workspaces')->where('slug', 'reseau-apporteurs')->value('id');
    OriginesJeu::rattacher($compte, $this->espace, 'viewer');
    $this->actingAs($compte);
    $this->idA = DB::table('reseau_apporteurs')->insertGetId(['workspace_id' => $this->espace, 'reference_externe' => 'zz-ref-aaaa-0001', 'type' => 'societe', 'statut' => 'actif', 'contrat_signe_le' => '2026-01-10'], 'id');
    DB::table('reseau_apporteurs')->insert(['workspace_id' => $this->espace, 'reference_externe' => 'zz-ref-bbbb-0002', 'type' => 'particulier', 'statut' => 'termine']);
});

test('la liste rend les apporteurs, sans colonne en trop', function () {
    $r = $this->getJson('/api/v1/crm/reseau-apporteurs')->assertOk();
    expect($r->json('meta.total'))->toBe(2);
    expect(array_keys($r->json('data.0')))->toBe(['id', 'reference_externe', 'type', 'statut', 'etape_le', 'contrat_signe_le', 'contrat_fin_le', 'emis_le', 'derniere_synchro_le', 'cree_le', 'etape', 'prenom', 'nom', 'nom_efface']);
});

test('filtre par statut et par référence', function () {
    expect($this->getJson('/api/v1/crm/reseau-apporteurs?statut=actif')->json('meta.total'))->toBe(1);
    expect($this->getJson('/api/v1/crm/reseau-apporteurs?q=bbbb')->json('data.0.reference_externe'))->toBe('zz-ref-bbbb-0002');
    $this->getJson('/api/v1/crm/reseau-apporteurs?statut=inconnu')->assertStatus(422);
});

test('la fiche rend un apporteur, 404 sinon', function () {
    $this->getJson('/api/v1/crm/reseau-apporteurs/' . $this->idA)->assertOk()->assertJsonPath('data.statut', 'actif');
    $this->getJson('/api/v1/crm/reseau-apporteurs/pas-un-id')->assertStatus(404);
    $this->getJson('/api/v1/crm/reseau-apporteurs/00000000-0000-0000-0000-000000000000')->assertStatus(404);
});

test('lecture seule : aucune route d\'écriture', function () {
    $this->postJson('/api/v1/crm/reseau-apporteurs', [])->assertStatus(405);
    $this->deleteJson('/api/v1/crm/reseau-apporteurs/' . $this->idA)->assertStatus(405);
});

test('sans connexion : 401', function () {
    auth()->forgetGuards();
    $this->app['auth']->forgetGuards();
    $this->withHeaders([])->getJson('/api/v1/crm/reseau-apporteurs')->assertStatus(401);
});
