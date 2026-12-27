<?php

/**
 * R10 : les coûts d'enrichissement se lisent à l'écran. Table commune à tous les espaces : lecture réservée à l'espace business. Fixtures FICTIVES.
 */

use App\Models\User;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->ws = F::espace('zz-depenses');
    config(['crm.ingest.business_workspace' => F::slug($this->ws)]);
});

afterEach(fn () => Carbon::setTestNow());

function dpeCompte(string $ws, string $role = 'viewer'): void
{
    $u = User::create(['id' => (string) Str::uuid(), 'email' => 'dpe-' . Str::random(8) . '@example.test', 'name' => 'ZZ', 'password_hash' => 'x',
        'current_workspace_id' => $ws, 'first_login_completed_at' => now()]);
    DB::table('user_workspaces')->insert(['user_id' => $u->id, 'workspace_id' => $ws, 'role_slug' => $role]);
    setPermissionsTeamId($ws);
    $u->assignRole($role);
    Sanctum::actingAs($u);
}

function dpeLigne(string $jour, string $poste, int $appels, int $reserve, int $reel): void
{
    DB::table('depenses_claude_jour')->insert(['jour' => $jour, 'poste' => $poste, 'appels' => $appels, 'reserve_micro' => $reserve, 'reel_micro' => $reel]);
}

test('sans session : 401', function () {
    $this->getJson('/api/v1/enrichissement/depenses')->assertStatus(401);
});

test('sommes par mois et par poste, tirées de la table, sans rien écrire', function () {
    Carbon::setTestNow('2027-02-10 12:00:00');
    dpeLigne('2027-01-31', 'arbitrage', 1, 30, 20);
    dpeLigne('2027-02-01', 'arbitrage', 2, 100, 70);
    dpeLigne('2027-02-02', 'arbitrage', 3, 200, 130);
    dpeLigne('2027-02-02', 'extraction', 4, 400, 300);
    dpeCompte($this->ws);

    $d = $this->getJson('/api/v1/enrichissement/depenses')->assertOk()->json('data');
    expect($d['unite'])->toBe('micro')
        ->and($d['total'])->toBe(['appels' => 10, 'compte_micro' => 730, 'reel_micro' => 520])
        ->and($d['lignes'])->toBe([
            ['mois' => '2027-02', 'poste' => 'arbitrage', 'appels' => 5, 'compte_micro' => 300, 'reel_micro' => 200],
            ['mois' => '2027-02', 'poste' => 'extraction', 'appels' => 4, 'compte_micro' => 400, 'reel_micro' => 300],
            ['mois' => '2027-01', 'poste' => 'arbitrage', 'appels' => 1, 'compte_micro' => 30, 'reel_micro' => 20],
        ])
        ->and(DB::table('depenses_claude_jour')->count())->toBe(4);
});

test('un autre espace ne lit pas la dépense commune', function () {
    dpeLigne('2027-02-01', 'arbitrage', 2, 100, 70);
    dpeCompte(F::espace('zz-autre'), 'owner');

    $r = $this->getJson('/api/v1/enrichissement/depenses')->assertStatus(403);
    expect($r->json('data'))->toBeNull();
});
