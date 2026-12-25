<?php

/**
 * D6 (recette V1-V2) — les réglages d'IA communs à tous les espaces (`llm_use_cases` sans espace) : lus par tous, modifiés par le seul
 * propriétaire de l'espace principal. Les réglages propres à un espace ne changent pas de règle.
 */

use App\Models\User;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->principal = F::espace('zz-principal');
    $this->autre = F::espace('zz-autre');
    config(['crm.ingest.business_workspace' => F::slug($this->principal)]);
    $this->commun = riaReglage(null, 'zz-commun');
    $modele = DB::table('prompt_templates')->insertGetId(['use_case_id' => $this->commun, 'slug' => 'zz']);
    foreach ([1, 2] as $v) {
        DB::table('prompt_template_versions')->insert(['prompt_template_id' => $modele, 'version' => $v, 'content' => 'zz']);
    }
    $this->ecrire = fn (int $id) => $this->putJson("/api/v1/llm/use-cases/{$id}", ['model' => 'zz-change']);
    $this->modele = fn (int $id): string => (string) DB::table('llm_use_cases')->where('id', $id)->value('model');
});

function riaReglage(?string $ws, string $slug): int
{
    return (int) DB::table('llm_use_cases')->insertGetId(['workspace_id' => $ws, 'slug' => $slug, 'primary_provider' => 'mistral', 'model' => 'zz-avant']);
}

/** @param  array<string, string>  $roles  espace → rôle ; le premier est l'espace courant */
function riaCompte(array $roles): User
{
    $user = User::create([
        'id' => (string) Str::uuid(), 'email' => Str::random(8) . '@example.invalid', 'name' => 'ZZ', 'password_hash' => Hash::make('PasswordTest12345!'),
        'current_workspace_id' => array_key_first($roles), 'first_login_completed_at' => now(),
    ]);
    foreach ($roles as $ws => $role) {
        DB::table('user_workspaces')->insert(['user_id' => $user->id, 'workspace_id' => $ws, 'role_slug' => $role]);
        setPermissionsTeamId($ws);
        $user->unsetRelation('roles')->assignRole($role);
    }
    $user->unsetRelation('roles');

    return $user;
}

test('modifier un réglage commun : le seul propriétaire de l’espace principal', function (string $espace, string $role, bool $permis) {
    $this->actingAs(riaCompte([$this->{$espace} => $role]));

    ($this->ecrire)($this->commun)->assertStatus($permis ? 200 : 403);
    $this->putJson("/api/v1/llm/use-cases/{$this->commun}/prompts/2")->assertStatus($permis ? 200 : 403);

    expect(($this->modele)($this->commun))->toBe($permis ? 'zz-change' : 'zz-avant')
        ->and((int) DB::table('llm_use_cases')->where('id', $this->commun)->value('prompt_version'))->toBe($permis ? 2 : 1);
    $liste = $this->getJson('/api/v1/llm/use-cases')->assertOk()->assertJsonPath('meta.communs_modifiables', $permis);
    expect(collect($liste->json('data'))->firstWhere('slug', 'zz-commun')['commun'])->toBeTrue();
})->with([
    'propriétaire de l’espace principal' => ['principal', 'owner', true],
    'administrateur de l’espace principal' => ['principal', 'admin', false],
    'opérateur de l’espace principal' => ['principal', 'operator', false],
    'lecteur de l’espace principal' => ['principal', 'viewer', false],
    'propriétaire d’un autre espace' => ['autre', 'owner', false],
    'administrateur d’un autre espace' => ['autre', 'admin', false],
    'opérateur d’un autre espace' => ['autre', 'operator', false],
    'lecteur d’un autre espace' => ['autre', 'viewer', false],
]);

test('le refus dit pourquoi, en français', function () {
    $this->actingAs(riaCompte([$this->autre => 'owner']));

    ($this->ecrire)($this->commun)->assertForbidden()
        ->assertJsonPath('error', 'reglage_commun')
        ->assertJsonPath('message', 'Ce réglage est commun à tous les espaces : seul le propriétaire de l’espace principal peut le modifier.');
});

test('propriétaire de l’espace principal travaillant dans un autre espace où il l’est aussi : permis ; appartenance révoquée ou espace principal absent : refusé', function () {
    $user = riaCompte([$this->autre => 'owner', $this->principal => 'owner']);
    $this->actingAs($user);
    ($this->ecrire)($this->commun)->assertOk();

    config(['crm.ingest.business_workspace' => 'zz-inconnu']);
    ($this->ecrire)($this->commun)->assertForbidden();

    config(['crm.ingest.business_workspace' => F::slug($this->principal)]);
    DB::table('user_workspaces')->where('user_id', $user->id)->where('workspace_id', $this->principal)->update(['revoked_at' => now()]);
    ($this->ecrire)($this->commun)->assertForbidden();
});

test('TÉMOIN : le réglage propre à un espace garde sa règle, et celui d’un autre espace reste introuvable', function () {
    $mien = riaReglage($this->autre, 'zz-mien');
    $sien = riaReglage($this->principal, 'zz-sien');
    $this->actingAs(riaCompte([$this->autre => 'admin']));

    ($this->ecrire)($mien)->assertOk();
    ($this->ecrire)($sien)->assertNotFound();

    expect(collect($this->getJson('/api/v1/llm/use-cases')->json('data'))->pluck('commun', 'slug')->filter(fn (bool $c, string $slug): bool => str_starts_with($slug, 'zz-'))->all())
        ->toBe(['zz-commun' => true, 'zz-mien' => false]);
});
