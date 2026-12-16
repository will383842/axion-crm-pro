<?php

use App\Models\User;
use App\Models\Workspace;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
 * V1-43b — route d'analyse automatique d'un site. Données inventées (exemple.test), réseau simulé.
 */
uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    Carbon::setTestNow('2026-12-16 10:00:00');
    Http::preventStrayRequests();
});

afterEach(fn () => Carbon::setTestNow());

/** @return array{0: string, 1: User, 2: string} */
function anEspaceEtSite(string $role, string $statut = 'brouillon'): array
{
    $e = (string) Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'an-' . Str::random(8), 'name' => 'An'])->id;
    $u = User::create([
        'id' => (string) Str::uuid(), 'email' => 'u-' . Str::random(8) . '@exemple.test', 'name' => 'Compte test',
        'password_hash' => password_hash('MotDePasseDeTest2026!', PASSWORD_BCRYPT, ['cost' => 4]),
        'current_workspace_id' => $e, 'first_login_completed_at' => now(),
    ]);
    DB::table('user_workspaces')->insert(['user_id' => $u->id, 'workspace_id' => $e, 'role_slug' => $role]);
    setPermissionsTeamId($e);
    $u->assignRole($role);
    $s = (string) Str::uuid();
    // Rythme le plus court permis (1 s) ; l'attente réelle est évitée en test par des pages peu nombreuses.
    DB::table('collecte_sites')->insert(['id' => $s, 'workspace_id' => $e, 'domaine' => 'exemple.test', 'statut' => $statut, 'delai_ms' => 1000]);

    return [$e, $u, $s];
}

test('analyse : sans session 401 ; viewer 403 ; opérateur 200 avec un rapport en nombres', function () {
    Http::fake(['https://exemple.test/robots.txt' => Http::response('', 404), '*' => Http::response('', 404)]);
    [, $viewer, $s] = anEspaceEtSite('viewer');
    $this->postJson("/api/v1/collecte/sites/{$s}/analyse")->assertStatus(401);
    $this->actingAs($viewer)->postJson("/api/v1/collecte/sites/{$s}/analyse")->assertForbidden();

    [, $op, $s2] = anEspaceEtSite('operator');
    $this->actingAs($op)->postJson("/api/v1/collecte/sites/{$s2}/analyse")
        ->assertOk()->assertJsonPath('data.robots.statut', 'absent')->assertJsonPath('data.brouillon', null);
});

test('analyse : un site d\'un autre espace est introuvable (404), un site archivé donne 409', function () {
    Http::fake();
    [, $op] = anEspaceEtSite('operator');
    [, , $autre] = anEspaceEtSite('operator');
    $this->actingAs($op)->postJson("/api/v1/collecte/sites/{$autre}/analyse")->assertNotFound();

    [, $op2, $archive] = anEspaceEtSite('operator', 'archive');
    $this->actingAs($op2)->postJson("/api/v1/collecte/sites/{$archive}/analyse")->assertStatus(409);
    Http::assertNothingSent();
});
