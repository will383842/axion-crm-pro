<?php

/**
 * Bilan des réserves (t3 bis, lot 2) : site de collecte, événement, fédération — la version LUE part avec l'enregistrement
 * (`If-Match`) ; périmée, il est refusé (409 `version_conflict`) et rien n'est écrit. HTTP réel, données fictives.
 */

use App\Models\User;
use App\Models\Workspace;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->espace = (string) Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'ws-cse', 'name' => 'Espace CSE', 'settings' => []])->id;
    $this->moi = User::create([
        'id' => (string) Str::uuid(), 'email' => 'cse@example.test', 'name' => 'Compte CSE',
        'password_hash' => Hash::make('MotDePasseDeTest12345!'), 'current_workspace_id' => $this->espace, 'first_login_completed_at' => now(),
    ]);
    setPermissionsTeamId($this->espace);
    $this->moi->assignRole('owner');
    DB::table('user_workspaces')->updateOrInsert(['user_id' => $this->moi->id, 'workspace_id' => $this->espace], ['role_slug' => 'owner']);
    $this->actingAs($this->moi);
});

/** Ouvre la fiche, laisse un collègue écrire, puis enregistre avec la version lue à l'ouverture. */
function cseScenario(object $t, string $lire, string $ecrire, string $methode, array $collegue, array $mien): void
{
    $lue = $t->getJson($lire)->assertOk()->json($lire === $t->adresseSite ? 'data.version' : 'version');
    expect($lue)->toBeString()->not->toBe('');

    // Le collègue écrit (sans version : comportement inchangé).
    $t->json($methode, $ecrire, $collegue)->assertOk();

    $t->json($methode, $ecrire, $mien, ['If-Match' => $lue])->assertStatus(409)->assertJsonPath('error', 'version_conflict');
}

test('événement : la note d’un collègue n’est pas écrasée ; avec la version à jour, l’enregistrement passe', function () {
    $this->adresseSite = '';
    $id = (int) DB::table('events')->insertGetId(['workspace_id' => $this->espace, 'external_ref' => 'zz-cse', 'nom' => 'ZZ Salon', 'type' => 'salon', 'created_at' => now(), 'updated_at' => now()]);
    $url = "/api/v1/evenements/{$id}";

    cseScenario($this, $url, "{$url}/demarche", 'PATCH', ['demarche_note' => 'note du collègue'], ['demarche_note' => null, 'prochaine_relance_at' => '2026-12-31']);
    $ligne = DB::table('events')->where('id', $id)->first();
    expect($ligne->demarche_note)->toBe('note du collègue')->and($ligne->prochaine_relance_at)->toBeNull();

    $version = $this->getJson($url)->json('version');
    $apres = $this->patchJson("{$url}/demarche", ['prochaine_relance_at' => '2026-12-31'], ['If-Match' => $version])->assertOk()->json('version');
    expect($apres)->not->toBe($version);
    $this->patchJson("{$url}/demarche", ['demarche_note' => 'suite'], ['If-Match' => $apres])->assertOk();
});

test('fédération : la note de partenariat d’un collègue n’est pas écrasée', function () {
    $this->adresseSite = '';
    $fiche = (int) DB::table('companies')->insertGetId([
        'workspace_id' => $this->espace, 'siren' => '900000822', 'denomination' => 'ZZ FÉDÉRATION', 'discovery_source' => 'site',
        'entity_nature' => 'federation', 'quality_score' => 0, 'signals' => '{}', 'metadata' => '{}', 'field_origins' => '{}', 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('federations')->insert(['company_id' => $fiche, 'workspace_id' => $this->espace, 'famille' => 'ordre', 'niveau' => 'national', 'pertinence' => 'haute', 'contactabilite' => 'aucun_contact']);
    $url = "/api/v1/federations/{$fiche}";

    cseScenario($this, $url, "{$url}/demarche", 'PATCH', ['partenariat_note' => 'note du collègue'], ['partenariat_note' => 'la mienne']);
    expect(DB::table('federations')->where('company_id', $fiche)->value('partenariat_note'))->toBe('note du collègue');

    $version = $this->getJson($url)->json('version');
    $this->patchJson("{$url}/demarche", ['partenariat_note' => 'la mienne'], ['If-Match' => $version])->assertOk();
});

test('site de collecte : les réglages d’un collègue ne sont pas écrasés ; activer ou mettre en pause ne périme pas la version', function () {
    $id = (string) Str::uuid();
    DB::table('collecte_sites')->insert(['id' => $id, 'workspace_id' => $this->espace, 'domaine' => 'cse.exemple.test']);
    $url = "/api/v1/collecte/sites/{$id}";
    $this->adresseSite = $url;

    cseScenario($this, $url, "{$url}/reglages", 'PUT', ['nom' => 'Nom du collègue'], ['nom' => 'Le mien', 'delai_ms' => 5000]);
    $ligne = DB::table('collecte_sites')->where('id', $id)->first();
    expect($ligne->nom)->toBe('Nom du collègue')->and((int) $ligne->delai_ms)->toBe(3000);

    $version = $this->getJson($url)->json('data.version');
    $this->putJson("{$url}/reglages", ['statut' => 'en_pause'])->assertOk();
    $apres = $this->putJson("{$url}/reglages", ['delai_ms' => 5000], ['If-Match' => $version])->assertOk()->json('data.version');
    expect($apres)->not->toBe($version);
});
