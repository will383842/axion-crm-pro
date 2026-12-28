<?php

/**
 * Écran « Passages » : ordre sur la vraie date, pages, onglets, recherche et export faits par le SERVEUR.
 * Données FICTIVES. Aucune collecte lancée.
 */

use App\Models\User;
use App\Models\Workspace;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function plsCompte(string $role = 'admin', ?string $espace = null): User
{
    $espace ??= (string) Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'pls-' . Str::random(8), 'name' => 'Pls'])->id;
    $u = User::create(['id' => (string) Str::uuid(), 'email' => 'u-' . Str::random(8) . '@exemple.test', 'name' => 'Compte test',
        'password_hash' => 'x', 'current_workspace_id' => $espace, 'first_login_completed_at' => now()]);
    setPermissionsTeamId($espace);
    $u->assignRole($role);

    return $u;
}

/** @param array<string, mixed> $plus */
function plsPassage(string $espace, array $plus = []): int
{
    return (int) DB::table('scraper_runs')->insertGetId($plus + [
        'workspace_id' => $espace, 'source' => 'insee', 'status' => 'success', 'started_at' => null, 'created_at' => now(),
    ]);
}

beforeEach(function () {
    Cache::flush();
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->u = plsCompte();
    $this->ws = (string) $this->u->current_workspace_id;
    $this->actingAs($this->u);
    $this->ids = fn (string $q = ''): array => array_column($this->getJson('/api/v1/scraper-runs?' . $q)->assertOk()->json('data'), 'id');
});

test('le plus récent d’abord, avec ou sans heure de départ, d’une page à l’autre', function () {
    $ancien = plsPassage($this->ws, ['created_at' => now()->subDays(16)]);
    $milieu = plsPassage($this->ws, ['started_at' => now()->subDays(3), 'created_at' => now()->subDays(20)]);
    $attente = plsPassage($this->ws, ['status' => 'pending', 'created_at' => now()->subDay()]);
    $relance = plsPassage($this->ws, ['status' => 'running', 'started_at' => now(), 'created_at' => now()]);
    $attendu = [$relance, $attente, $milieu, $ancien];

    expect(($this->ids)())->toBe($attendu)
        ->and([...($this->ids)('per_page=2'), ...($this->ids)('per_page=2&page=2')])->toBe($attendu)
        ->and(($this->ids)('per_page=2&page=3'))->toBe([]);
});

test('onglet par état, « partiel » compris ; les comptes portent sur tous les passages', function () {
    foreach (['success', 'success', 'failed', 'partial', 'cancelled'] as $etat) {
        plsPassage($this->ws, ['status' => $etat]);
    }
    $r = $this->getJson('/api/v1/scraper-runs?statut=partial&per_page=1')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.status', 'partial')->assertJsonPath('meta.total', 1);
    expect($r->json('meta.par_statut'))->toBe(['running' => 0, 'pending' => 0, 'success' => 2, 'partial' => 1, 'failed' => 1, 'cancelled' => 1]);
    $this->getJson('/api/v1/scraper-runs?statut=nimporte')->assertUnprocessable();
});

test('recherche : numéro, département, code ou nom français de la source ; les jokers sont du texte', function () {
    $carte = plsPassage($this->ws, ['source' => 'google-maps']);
    $evt = plsPassage($this->ws, ['source' => 'evenements-pro']);
    $rhone = plsPassage($this->ws, ['source' => 'insee', 'request_payload' => json_encode(['department' => '69'])]);

    expect(($this->ids)('q=google'))->toBe([$carte])
        ->and(($this->ids)('q=' . urlencode('Événements')))->toBe([$evt])
        ->and(($this->ids)('q=69'))->toContain($rhone)
        ->and(($this->ids)('q=' . $evt))->toContain($evt)
        ->and(($this->ids)('q=' . urlencode('%')))->toBe([])
        ->and(($this->ids)('q=' . str_repeat('9', 30)))->toBe([]);
    $this->getJson('/api/v1/scraper-runs?q=google')->assertJsonPath('data.0.source_libelle', 'Google Maps')->assertJsonPath('meta.total', 1);
});

test('un passage annulé ou relancé change aussitôt les comptes', function () {
    $id = plsPassage($this->ws, ['status' => 'running', 'started_at' => now()]);
    $this->getJson('/api/v1/scraper-runs')->assertJsonPath('meta.par_statut.running', 1);
    $this->postJson("/api/v1/scraper-runs/{$id}/cancel")->assertOk();
    $this->getJson('/api/v1/scraper-runs')->assertJsonPath('meta.par_statut.running', 0)->assertJsonPath('meta.par_statut.cancelled', 1);
});

test('rien d’un autre espace, ni dans la liste, ni dans les comptes, ni dans l’export', function () {
    $autre = (string) plsCompte()->current_workspace_id;
    plsPassage($autre, ['source' => 'zz-ailleurs']);
    plsPassage($this->ws);

    $this->getJson('/api/v1/scraper-runs')->assertJsonCount(1, 'data')->assertJsonPath('meta.par_statut.success', 1);
    expect($this->get('/api/v1/scraper-runs/export')->assertOk()->streamedContent())->not->toContain('zz-ailleurs');
});

test('export : tous les passages filtrés, du plus récent au plus ancien, titres et états en français', function () {
    foreach (range(1, 60) as $i) {
        plsPassage($this->ws, ['source' => 'google-maps', 'created_at' => now()->subMinutes($i)]);
    }
    plsPassage($this->ws, ['source' => 'pages-jaunes', 'status' => 'partial', 'error' => '=1+1']);

    $r = $this->get('/api/v1/scraper-runs/export')->assertOk();
    $lignes = array_values(array_filter(explode("\n", trim($r->streamedContent()))));
    expect($r->headers->get('content-disposition'))->toContain('passages-')
        ->and($lignes)->toHaveCount(62)
        ->and($lignes[0])->toContain('Source')->toContain('Département')->toContain('Démarré le')
        ->and($lignes[1])->toContain('Pages Jaunes')->toContain('Partiel')->not->toContain(',=1+1');
    expect(array_filter(explode("\n", trim($this->get('/api/v1/scraper-runs/export?statut=partial')->streamedContent()))))->toHaveCount(2);
});

test('export : réservé au droit d’exporter, comme les autres', function () {
    $this->actingAs(plsCompte('viewer', $this->ws))->getJson('/api/v1/scraper-runs/export')->assertForbidden();
});
