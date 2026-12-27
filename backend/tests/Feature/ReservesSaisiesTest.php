<?php

/**
 * Réserve t3 bis (bilan du 27/12) : réglages de l'espace, listes, segments et secteurs donnent leur version à la lecture,
 * et un enregistrement fait sur une version périmée est refusé (409) sans rien écraser. HTTP réel, données fictives.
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
    $espace = (string) Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'ws-resa', 'name' => 'Espace', 'settings' => []])->id;
    $compte = User::create([
        'id' => (string) Str::uuid(), 'email' => Str::uuid() . '@example.test', 'name' => 'Compte', 'password_hash' => Hash::make('MotDePasseDeTest12345!'),
        'current_workspace_id' => $espace, 'first_login_completed_at' => now(),
    ]);
    setPermissionsTeamId($espace);
    $compte->assignRole('owner');
    $this->actingAs($compte);
});

/** La version lue est stable, passe une fois, puis est refusée ; la saisie du premier survit. */
function resaVerifier(TestCase $t, Closure $lire, string $url, string $champ, string $premier, string $second): void
{
    $lue = $lire();
    expect($lue)->toBeString()->not->toBe('')->and($lire())->toBe($lue);
    $t->putJson($url, [$champ => $premier], ['If-Match' => $lue])->assertOk();
    $t->putJson($url, [$champ => $second], ['If-Match' => $lue])->assertStatus(409)->assertJsonPath('error', 'version_conflict');
    expect($lire())->not->toBe($lue);
}

test('réglages de l’espace : la version lue protège la première saisie', function () {
    // Le compte simulé garde sa relation d'une requête à l'autre ; en vrai, chaque requête la relit.
    $lire = function () {
        auth()->user()->unsetRelation('currentWorkspace');

        return $this->getJson('/api/v1/workspace')->assertOk()->json('version');
    };
    resaVerifier($this, $lire, '/api/v1/workspace', 'name', 'Premier', 'Second');
    expect(DB::table('workspaces')->whereNull('deleted_at')->where('slug', 'ws-resa')->value('name'))->toBe('Premier');
});

test('liste manuelle : la version lue protège la première saisie', function () {
    $id = (int) $this->postJson('/api/v1/listes-manuelles', ['nom' => 'Liste'])->assertCreated()->json('data.id');
    $url = "/api/v1/listes-manuelles/{$id}";
    resaVerifier($this, fn () => $this->getJson($url)->assertOk()->json('data.version'), $url, 'nom', 'Premier', 'Second');
    $this->getJson($url)->assertJsonPath('data.nom', 'Premier');
});

test('segment : la version lue protège la première saisie', function () {
    $id = (int) $this->postJson('/api/v1/audiences', ['name' => 'Segment', 'criteria' => ['all' => []]])->assertCreated()->json('data.id');
    $url = "/api/v1/audiences/{$id}";
    resaVerifier($this, fn () => $this->getJson($url)->assertOk()->json('data.version'), $url, 'name', 'Premier', 'Second');
    $this->getJson($url)->assertJsonPath('data.name', 'Premier');
});

test('segment : un comptage écrit par le système ne périme pas la version lue', function () {
    $id = (int) $this->postJson('/api/v1/audiences', ['name' => 'Segment', 'criteria' => ['all' => []]])->assertCreated()->json('data.id');
    $url = "/api/v1/audiences/{$id}";
    $lue = $this->getJson($url)->assertOk()->json('data.version');
    // Ce qu'écrivent l'enrichissement et le recalcul, plus tard.
    DB::table('email_audiences')->where('id', $id)->update(['member_count' => 12, 'refreshed_at' => now()->addMinute(), 'updated_at' => now()->addMinute()]);
    $this->putJson($url, ['name' => 'Renommé'], ['If-Match' => $lue])->assertOk();
});

test('liste manuelle : un ajout de fiches ne périme pas la version lue', function () {
    $id = (int) $this->postJson('/api/v1/listes-manuelles', ['nom' => 'Liste'])->assertCreated()->json('data.id');
    $url = "/api/v1/listes-manuelles/{$id}";
    $lue = $this->getJson($url)->assertOk()->json('data.version');
    // La marque que laisse un ajout, un import ou un retrait (`touch()`), plus tard.
    DB::table('listes_manuelles')->whereNull('deleted_at')->where('id', $id)->update(['updated_at' => now()->addMinute()]);
    $this->putJson($url, ['nom' => 'Renommée'], ['If-Match' => $lue])->assertOk();
});

test('secteur : chaque ligne porte sa version, et un renommage périmé est refusé', function () {
    $code = (string) $this->postJson('/api/v1/reglages/secteurs', ['libelle' => 'Secteur inventé'])->assertCreated()->json('code');
    $lire = fn () => collect($this->getJson('/api/v1/reglages/secteurs')->assertOk()->json())->firstWhere('code', $code)['version'] ?? null;
    resaVerifier($this, $lire, "/api/v1/reglages/secteurs/{$code}", 'libelle', 'Premier', 'Second');
    expect(DB::table('referentiel_secteurs')->where('code', $code)->value('libelle'))->toBe('Premier');
});
