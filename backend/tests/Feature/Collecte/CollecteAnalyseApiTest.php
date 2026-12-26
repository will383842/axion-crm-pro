<?php

use App\Jobs\EssaiRecetteJob;
use App\Models\User;
use App\Models\Workspace;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
 * V1-43b — route d'analyse automatique d'un site. Données inventées (exemple.test), réseau simulé.
 */
uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    Carbon::setTestNow('2026-12-16 10:00:00');
    Sleep::fake(); // attente entre deux requêtes notée au lieu d'être dormie ; vraie attente : TransportRythmeTest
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

/*
 * V1-43c — création assistée : Claude SIMULÉ, plafond de dépense = 409, cloisonnement, essai automatique demandé.
 */
function anClaude(): void
{
    config(['collecte.recettes_claude_enabled' => true, 'crm.enrichissement.payant_actif' => true, 'services.anthropic.modele' => 'claude-haiku-5-5', 'services.anthropic.version_api' => '2023-06-01',
        'services.anthropic.cles' => ['compte_a' => 'sk-test-AAAA-secret'], 'services.anthropic.cles_enrichissement' => ['compte_a'], 'services.anthropic.plafond_recettes_mois_usd' => null]);
    $recette = ['format' => 'recette.v2', 'site' => 'exemple.test', 'moteur' => 'http',
        'decouverte' => ['mode' => 'sitemap', 'depart' => 'https://exemple.test/sitemap.xml'],
        'fiche' => ['champs' => ['nom' => [['css' => 'h1']], 'telephone' => [['attr' => 'a[href^="tel:"]@href']]]],
        'controle' => ['champs_attendus' => ['nom', 'telephone'], 'seuil_casse_pct' => 50]];
    Http::fake([
        'https://exemple.test/robots.txt' => Http::response('', 404),
        'https://exemple.test/agence/1' => Http::response('<html><body><h1>Cabinet</h1><a href="tel:0400000002">t</a></body></html>', 200, ['Content-Type' => 'text/html']),
        'https://api.anthropic.com/v1/messages' => Http::response(['content' => [['type' => 'text', 'text' => json_encode(['recette' => json_encode($recette)])]], 'usage' => ['input_tokens' => 2000, 'output_tokens' => 300]], 200),
    ]);
}

test('recette assistée : propriétaire 201, version ajoutée (origine claude, coût), essai demandé ; opérateur 403', function () {
    anClaude();
    Queue::fake();
    [$e, $proprio, $s] = anEspaceEtSite('owner');
    $url = ['url' => 'https://exemple.test/agence/1'];

    $this->actingAs($proprio)->postJson("/api/v1/collecte/sites/{$s}/recette-assistee", $url)
        ->assertCreated()->assertJsonPath('data.version', 1)->assertJsonPath('data.essai', 'demande');

    $l = DB::table('collecte_recettes')->where('site_id', $s)->first();
    expect($l->origine)->toBe('claude')->and((int) $l->cout_claude_micro)->toBeGreaterThan(0)->and($l->workspace_id)->toBe($e);
    Queue::assertPushed(EssaiRecetteJob::class, fn ($j) => $j->siteId === $s && $j->version === 1 && $j->espaceCible === $e);
    Http::assertSent(fn ($q) => $q->url() !== 'https://api.anthropic.com/v1/messages' || (! str_contains($q->body(), '0400000002') && str_contains($q->body(), 'tel:')));

    Sleep::assertSequence(array_fill(0, 1, Sleep::for(1000)->milliseconds())); // politesse : robots.txt, puis la page

    [, $op, $s2] = anEspaceEtSite('operator');
    $this->actingAs($op)->postJson("/api/v1/collecte/sites/{$s2}/recette-assistee", $url)->assertForbidden();
});

test('recette assistée : plafond de dépense atteint = 409 sans appel à Claude ; autre espace 404 ; url hors site 422', function () {
    anClaude();
    Queue::fake();
    [, $proprio, $s] = anEspaceEtSite('owner');
    $url = ['url' => 'https://exemple.test/agence/1'];

    config(['services.anthropic.plafond_recettes_mois_usd' => 0.0]);
    $this->actingAs($proprio)->postJson("/api/v1/collecte/sites/{$s}/recette-assistee", $url)
        ->assertStatus(409)->assertJsonPath('motif', 'plafond de dépense Claude atteint');
    Http::assertNotSent(fn ($q) => $q->url() === 'https://api.anthropic.com/v1/messages');
    expect(DB::table('collecte_recettes')->count())->toBe(0);

    config(['services.anthropic.plafond_recettes_mois_usd' => null]);
    $this->actingAs($proprio)->postJson("/api/v1/collecte/sites/{$s}/recette-assistee", ['url' => 'https://autre.test/x'])->assertStatus(422);
    [, , $autre] = anEspaceEtSite('owner');
    $this->actingAs($proprio)->postJson("/api/v1/collecte/sites/{$autre}/recette-assistee", $url)->assertNotFound();
    Queue::assertNothingPushed();
});
