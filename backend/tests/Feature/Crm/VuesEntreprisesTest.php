<?php

/**
 * V1-31 — vues enregistrées de l'écran Entreprises, créées PAR L'UTILISATEUR :
 * créer, renommer, supprimer, mettre par défaut. Aucune vue n'est livrée dans le code.
 *
 * Gardes : la vue d'un autre utilisateur est invisible ; un nom en double rend 409
 * (ni 422, ni 500) ; supprimer une vue ne touche aucune entreprise ; base vide →
 * aucune vue.
 *
 * Fixtures FICTIVES (dépôt public).
 */

use App\Models\User;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function vuesUtilisateur(string $espace): User
{
    $user = User::create([
        'id' => (string) Str::uuid(), 'email' => Str::uuid() . '@example.test', 'name' => 'Vues',
        'password_hash' => Hash::make('PasswordTest12345!'), 'current_workspace_id' => $espace, 'first_login_completed_at' => now(),
    ]);
    app(PermissionRegistrar::class)->setPermissionsTeamId($espace);
    $user->assignRole('owner');

    return $user;
}

beforeEach(function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->espace = (string) Str::uuid();
    DB::table('workspaces')->insert([
        'id' => $this->espace, 'slug' => 'zz-vues-' . substr(str_replace('-', '', $this->espace), 0, 8), 'name' => 'ZZ vues',
        'settings' => '{}', 'cost_cap_eur' => 100, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $this->moi = vuesUtilisateur($this->espace);
    $this->collegue = vuesUtilisateur($this->espace);
});

function vuesCreer($test, User $qui, string $nom, array $extra = [])
{
    return $test->actingAs($qui)->postJson('/api/v1/saved-views', array_merge([
        'entity' => 'companies', 'name' => $nom, 'filters' => ['country_code' => 'BE'],
    ], $extra));
}

test('base vide : aucune vue', function () {
    $this->actingAs($this->moi)->getJson('/api/v1/saved-views?entity=companies')
        ->assertOk()->assertJsonPath('data', []);
});

test('créer puis renommer une vue', function () {
    $id = (int) vuesCreer($this, $this->moi, 'Belges')->assertCreated()->json('data.id');

    $this->actingAs($this->moi)->putJson("/api/v1/saved-views/{$id}", ['name' => 'Belgique'])->assertOk();

    expect(DB::table('saved_views')->where('id', $id)->value('name'))->toBe('Belgique');
});

test('la vue d\'un autre utilisateur est invisible, même dans le même espace', function () {
    $id = (int) vuesCreer($this, $this->collegue, 'Privée')->assertCreated()->json('data.id');

    $this->actingAs($this->moi)->getJson('/api/v1/saved-views?entity=companies')->assertOk()->assertJsonPath('data', []);
    $this->actingAs($this->moi)->getJson("/api/v1/saved-views/{$id}")->assertNotFound();
    $this->actingAs($this->moi)->putJson("/api/v1/saved-views/{$id}", ['name' => 'Volée'])->assertNotFound();
    $this->actingAs($this->moi)->deleteJson("/api/v1/saved-views/{$id}")->assertNotFound();
    expect(DB::table('saved_views')->where('id', $id)->value('name'))->toBe('Privée');
});

test('nom en double : 409, à la création comme au renommage', function () {
    vuesCreer($this, $this->moi, 'Doublon')->assertCreated();
    vuesCreer($this, $this->moi, 'Doublon')->assertStatus(409);

    $autre = (int) vuesCreer($this, $this->moi, 'Autre')->assertCreated()->json('data.id');
    $this->actingAs($this->moi)->putJson("/api/v1/saved-views/{$autre}", ['name' => 'Doublon'])->assertStatus(409);

    expect(DB::table('saved_views')->where('user_id', $this->moi->id)->count())->toBe(2);
});

test('le message du 409 est en français, sans le code technique de l\'entité', function () {
    vuesCreer($this, $this->moi, 'Doublon')->assertCreated();
    $message = (string) vuesCreer($this, $this->moi, 'Doublon')->assertStatus(409)->json('message');

    expect($message)->toContain('les entreprises')->and($message)->not->toContain('companies');
});

test('le même nom chez deux utilisateurs n\'est pas un doublon', function () {
    vuesCreer($this, $this->moi, 'Commun')->assertCreated();
    vuesCreer($this, $this->collegue, 'Commun')->assertCreated();
});

test('supprimer une vue ne touche aucune entreprise', function () {
    DB::table('companies')->insert([
        'workspace_id' => $this->espace, 'siren' => '9' . str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT),
        'denomination' => 'ZZ VUES ' . Str::random(6), 'created_at' => now(), 'updated_at' => now(),
    ]);
    $avant = DB::table('companies')->where('workspace_id', $this->espace)->count();
    $id = (int) vuesCreer($this, $this->moi, 'Jetable')->assertCreated()->json('data.id');

    $this->actingAs($this->moi)->deleteJson("/api/v1/saved-views/{$id}")->assertOk();

    expect(DB::table('saved_views')->where('id', $id)->exists())->toBeFalse()
        ->and(DB::table('companies')->where('workspace_id', $this->espace)->count())->toBe($avant);
});

test('mettre par défaut : une seule vue par défaut, et on peut la retirer', function () {
    $a = (int) vuesCreer($this, $this->moi, 'A')->assertCreated()->json('data.id');
    $b = (int) vuesCreer($this, $this->moi, 'B')->assertCreated()->json('data.id');

    $this->actingAs($this->moi)->putJson("/api/v1/saved-views/{$a}", ['is_default' => true])->assertOk();
    $this->actingAs($this->moi)->putJson("/api/v1/saved-views/{$b}", ['is_default' => true])->assertOk();

    expect((bool) DB::table('saved_views')->where('id', $a)->value('is_default'))->toBeFalse()
        ->and((bool) DB::table('saved_views')->where('id', $b)->value('is_default'))->toBeTrue();

    $this->actingAs($this->moi)->putJson("/api/v1/saved-views/{$b}", ['is_default' => false])->assertOk();
    expect(DB::table('saved_views')->where('user_id', $this->moi->id)->where('is_default', true)->count())->toBe(0);
});

test('aucune vue n\'est livrée par une migration ou un semeur', function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    expect(DB::table('saved_views')->count())->toBe(0);
});
