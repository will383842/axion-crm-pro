<?php

/**
 * Pages ouvertes en lecture (moteurs d'IA, serveurs relais, rotations, registre de l'IA) et gestes sur une sélection d'entreprises :
 * le serveur lit pour tous les rôles, et n'écrit que pour ceux qui en ont le droit. Données FICTIVES.
 */

use App\Jobs\EnrichCompanyJob;
use App\Models\User;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->espace = F::espace('zz-lecture');
    config(['crm.ingest.business_workspace' => F::slug($this->espace), 'crm.console_v2' => true]);
});

function pelgCompte(string $ws, string $role): User
{
    $u = User::create(['id' => (string) Str::uuid(), 'email' => Str::random(8) . '@example.invalid', 'name' => 'ZZ', 'password_hash' => 'x', 'current_workspace_id' => $ws, 'first_login_completed_at' => now()]);
    DB::table('user_workspaces')->insert(['user_id' => $u->id, 'workspace_id' => $ws, 'role_slug' => $role]);
    setPermissionsTeamId($ws);
    $u->assignRole($role);

    return $u;
}

test('les quatre pages se lisent, et aucune ne s’écrit', function (string $role) {
    $relais = (int) DB::table('proxy_providers_config')->insertGetId(['workspace_id' => $this->espace, 'slug' => 'zz-relais', 'type' => 'datacenter', 'enabled' => true, 'weight' => 1]);
    $this->actingAs(pelgCompte($this->espace, $role));

    foreach (['llm/use-cases', 'proxy-providers', 'rotations', 'ai-act/register'] as $page) {
        $this->getJson("/api/v1/{$page}")->assertOk();
    }
    foreach ([['PUT', 'llm/use-cases/1'], ['PUT', 'llm/use-cases/1/prompts/1'], ['PUT', "proxy-providers/{$relais}"], ['POST', "proxy-providers/{$relais}/test"],
        ['PUT', 'rotations/1'], ['POST', 'ai-act/register']] as [$verbe, $route]) {
        expect($this->json($verbe, "/api/v1/{$route}", ['model' => 'zz'])->status())->toBe(403, "{$verbe} {$route}");
    }
})->with(['operator', 'viewer']);

test('gestes de sélection : refusés au lecteur, sans rien lancer ni changer', function () {
    Queue::fake();
    $id = F::fiche($this->espace, 'ZZ A');
    $this->actingAs(pelgCompte($this->espace, 'viewer'));

    $this->postJson('/api/v1/companies/bulk-enrich', ['ids' => [$id]])->assertForbidden();
    $this->postJson('/api/v1/crm/bulk', ['entity' => 'company', 'ids' => [$id], 'action' => 'set_lifecycle', 'params' => ['stage' => 'client']])->assertForbidden();

    Queue::assertNothingPushed();
    expect(DB::table('companies')->where('id', $id)->value('lifecycle_stage'))->not->toBe('client');
});

test('changer l’étape : une fiche d’un autre espace n’est ni changée ni comptée', function () {
    $ici = F::fiche($this->espace, 'ZZ A');
    $ailleurs = F::fiche(F::espace('zz-ailleurs'), 'ZZ B');
    $this->actingAs(pelgCompte($this->espace, 'operator'));

    $this->postJson('/api/v1/crm/bulk', ['entity' => 'company', 'ids' => [$ici, $ailleurs], 'action' => 'set_lifecycle', 'params' => ['stage' => 'client']])
        ->assertOk()->assertJsonPath('matched', 1)->assertJsonPath('updated', 1);
    expect(DB::table('companies')->where('id', $ici)->value('lifecycle_stage'))->toBe('client')
        ->and(DB::table('companies')->where('id', $ailleurs)->value('lifecycle_stage'))->not->toBe('client');
});

test('enrichir : 500 au plus ; une fiche est lancée une seule fois, et seulement si elle est de l’espace', function () {
    Queue::fake();
    $ici = F::fiche($this->espace, 'ZZ A');
    $ailleurs = F::fiche(F::espace('zz-ailleurs'), 'ZZ B');
    $supprimee = F::fiche($this->espace, 'ZZ C');
    DB::table('companies')->where('id', $supprimee)->update(['deleted_at' => now()]);
    $this->actingAs(pelgCompte($this->espace, 'operator'));

    $this->postJson('/api/v1/companies/bulk-enrich', ['ids' => range(1, 501)])->assertUnprocessable();
    Queue::assertNothingPushed();

    $this->postJson('/api/v1/companies/bulk-enrich', ['ids' => [$ici, $ici, $ailleurs, $supprimee]])->assertOk()->assertJsonPath('queued', 1);
    Queue::assertPushed(EnrichCompanyJob::class, 1);
    Queue::assertPushed(EnrichCompanyJob::class, fn (EnrichCompanyJob $j): bool => $j->companyId === $ici);
});

test('enrichir en groupe : une fiche enrichie il y a moins d’une heure n’est pas relancée, et le serveur le dit', function () {
    Queue::fake();
    $recente = F::fiche($this->espace, 'ZZ R');
    $ancienne = F::fiche($this->espace, 'ZZ V');
    DB::table('companies')->where('id', $recente)->update(['enriched_at' => now()->subMinutes(30)]);
    DB::table('companies')->where('id', $ancienne)->update(['enriched_at' => now()->subMinutes(90)]);
    $this->actingAs(pelgCompte($this->espace, 'operator'));

    $this->postJson('/api/v1/companies/bulk-enrich', ['ids' => [$recente, $ancienne]])->assertOk()->assertJsonPath('queued', 1)->assertJsonPath('recentes', 1);
    Queue::assertPushed(EnrichCompanyJob::class, 1);
    Queue::assertPushed(EnrichCompanyJob::class, fn (EnrichCompanyJob $j): bool => $j->companyId === $ancienne);
});
