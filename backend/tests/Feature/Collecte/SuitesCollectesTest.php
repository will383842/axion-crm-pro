<?php

/** Collectes et passages : relance réellement traitée, comptes d'entreprises, rythme, raison « rien à collecter ». Données fictives. */

use App\Console\Commands\CrmEntreprisesRechaufferCache;
use App\Http\Controllers\Api\ScraperRunsController;
use App\Jobs\LaunchZoneScrapingJob;
use App\Jobs\MonitorCampaignProgressJob;
use App\Models\ScraperRun;
use App\Models\ScrapingCampaign;
use App\Models\User;
use App\Models\Workspace;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    Cache::flush();
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->ws = (string) Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'sc-' . Str::random(8), 'name' => 'Sc'])->id;
    $this->u = User::create(['id' => (string) Str::uuid(), 'email' => 'u-' . Str::random(8) . '@exemple.test', 'name' => 'Compte test',
        'password_hash' => 'x', 'current_workspace_id' => $this->ws, 'first_login_completed_at' => now()]);
    setPermissionsTeamId($this->ws);
    $this->u->assignRole('admin');
    $this->actingAs($this->u);
    $this->collecte = fn (array $plus = []): ScrapingCampaign => ScrapingCampaign::create($plus + [
        'workspace_id' => $this->ws, 'created_by' => $this->u->id, 'name' => 'Collecte ZZ', 'status' => 'running', 'started_at' => now()->subMinutes(30),
        'sources' => ['insee'], 'zones' => [['type' => 'department', 'code' => '69']], 'max_companies' => 500, 'max_duration_minutes' => 180, 'max_requests_per_minute' => 30, 'runs_total' => 1, 'runs_completed' => 1,
    ]);
    $this->passage = fn (array $plus = []): ScraperRun => ScraperRun::create($plus + [
        'workspace_id' => $this->ws, 'source' => 'insee', 'status' => 'failed', 'started_at' => now()->subMinutes(5), 'finished_at' => now()->subMinutes(4),
        'request_payload' => ['type' => 'coverage_launch', 'department' => '69', 'naf' => null, 'limit' => 20],
    ]);
    $this->relancer = fn (ScraperRun $r) => $this->postJson("/api/v1/scraper-runs/{$r->id}/retry");
});

afterEach(fn () => Carbon::setTestNow());

test('relancer un passage de la carte lance la tâche, sur la ligne créée, sans enrichissement', function () {
    Queue::fake();
    $id = ($this->relancer)(($this->passage)())->assertCreated()->json('id');
    Queue::assertPushed(LaunchZoneScrapingJob::class, fn ($j) => $j->passageId === $id && $j->department === '69' && $j->limit === 20 && $j->source === 'insee' && $j->enrich === false && $j->campaignId === null);
});

test('la tâche remplit la ligne « En attente » : aucune ligne fantôme', function () {
    config(['queue.default' => 'sync']);
    $id = ($this->relancer)(($this->passage)())->assertCreated()->json('id');
    expect(ScraperRun::query()->count())->toBe(2)->and(ScraperRun::findOrFail($id)->status)->toBe('success');
});

test('relancer une zone d’une collecte en cours : même collecte, même départ, sans compter deux fois', function () {
    $c = ($this->collecte)();
    $r = ($this->passage)(['campaign_id' => $c->id, 'request_payload' => ['type' => 'campaign', 'campaign_id' => $c->id, 'department' => '69', 'limit' => 20]]);
    Queue::fake();
    $id = ($this->relancer)($r)->assertCreated()->json('id');
    expect((int) ScraperRun::findOrFail($id)->campaign_id)->toBe($c->id);
    $job = null;
    Queue::assertPushed(LaunchZoneScrapingJob::class, function ($j) use (&$job) {
        $job = $j;

        return true;
    });
    expect($job->campaignId)->toBe($c->id)->and($job->depart)->toBe($c->refresh()->jetonDepart())->and($job->passageId)->toBe($id);
    app()->call([$job, 'handle']);
    expect(ScraperRun::findOrFail($id)->status)->toBe('success')->and($c->refresh()->runs_completed)->toBe(1);
});

test('deux demandes de relance du même passage : une seule tâche, la même ligne ; une fois finie, il se relance de nouveau', function () {
    Queue::fake();
    $r = ($this->passage)();
    $id = ($this->relancer)($r)->assertCreated()->json('id');
    expect(($this->relancer)($r)->assertCreated()->json('id'))->toBe($id)->and(ScraperRun::query()->count())->toBe(2);
    Queue::assertPushed(LaunchZoneScrapingJob::class, 1);

    ScraperRun::findOrFail($id)->update(['status' => 'failed', 'finished_at' => now()]);
    $autre = ($this->relancer)($r)->assertCreated()->json('id');
    expect($autre)->not->toBe($id)->and(ScraperRun::findOrFail($autre)->request_payload)->not->toHaveKey('relance_vers');
    Queue::assertPushed(LaunchZoneScrapingJob::class, 2);
});

test('la zone tourne déjà sous une autre ligne de la même collecte : rien n’est lancé en double', function () {
    Queue::fake();
    $c = ($this->collecte)();
    $demande = ['type' => 'campaign', 'campaign_id' => $c->id, 'department' => '69', 'limit' => 20];
    $r = ($this->passage)(['campaign_id' => $c->id, 'request_payload' => $demande]);
    $enCours = ($this->passage)(['campaign_id' => $c->id, 'status' => 'running', 'finished_at' => null, 'request_payload' => ['relance' => true] + $demande]);
    expect(($this->relancer)($r)->assertCreated()->json('id'))->toBe($enCours->id);
    Queue::assertNothingPushed();

    // TÉMOIN : une autre zone en cours n'empêche rien.
    $enCours->update(['request_payload' => ['department' => '38'] + $demande]);
    $autre = ScraperRun::findOrFail(($this->relancer)($r)->assertCreated()->json('id'));
    Queue::assertPushed(LaunchZoneScrapingJob::class, 1);

    // « En cours » depuis deux heures : la tâche a été tuée, la zone se relance.
    $autre->update(['status' => 'running', 'started_at' => now()->subHours(2)]);
    expect(($this->relancer)($r)->assertCreated()->json('id'))->not->toBe($autre->id);
    Queue::assertPushed(LaunchZoneScrapingJob::class, 2);
});

test('le suivi d’une collecte ne compte pas deux fois une zone relancée', function () {
    Queue::fake();
    $c = ($this->collecte)(['runs_total' => 3, 'runs_completed' => 1]);
    $demande = ['type' => 'campaign', 'campaign_id' => $c->id, 'department' => '69', 'limit' => 20];
    ($this->passage)(['campaign_id' => $c->id, 'request_payload' => $demande]);
    ($this->passage)(['campaign_id' => $c->id, 'status' => 'success', 'request_payload' => ['relance' => true] + $demande]);
    // TÉMOIN : une autre zone, non relancée, compte.
    ($this->passage)(['campaign_id' => $c->id, 'status' => 'success', 'request_payload' => ['department' => '38'] + $demande]);

    (new MonitorCampaignProgressJob($c->id))->handle();

    expect($c->refresh()->runs_completed)->toBe(2);
});

test('annulée avant de partir : la tâche ne la réveille pas', function () {
    Queue::fake();
    $id = ($this->relancer)(($this->passage)())->json('id');
    $this->postJson("/api/v1/scraper-runs/{$id}/cancel")->assertOk();
    app()->call([Queue::pushed(LaunchZoneScrapingJob::class)->first(), 'handle']);
    expect(ScraperRun::query()->count())->toBe(2)->and(ScraperRun::findOrFail($id)->status)->toBe('cancelled');
});

test('ce que rien ne traiterait est refusé avec sa raison, sans créer de ligne', function (Closure $passage, string $mot) {
    Queue::fake();
    $r = $passage->call($this);
    ($this->relancer)($r)->assertStatus(422)->assertJsonPath('error', 'non_relancable')->assertJsonPath('message', fn ($m) => str_contains($m, $mot));
    expect(ScraperRun::query()->count())->toBe(1);
    Queue::assertNothingPushed();
})->with([
    'enrichissement d’une fiche' => [fn () => ($this->passage)(['source' => 'website', 'request_payload' => ['siren' => '000000000']]), 'fiche'],
    'collecte terminée' => [fn () => ($this->passage)(['campaign_id' => ($this->collecte)(['status' => 'completed'])->id, 'request_payload' => ['type' => 'campaign', 'department' => '69', 'limit' => 20]]), 'plus en cours'],
    'zone reportée par une pause' => [fn () => ($this->passage)(['status' => 'cancelled', 'campaign_id' => ($this->collecte)()->id, 'request_payload' => ['type' => 'campaign', 'department' => '69', 'limit' => 20], 'response_payload' => ['motif_arret' => 'campagne_paused']]), 'Reprendre'],
    'source éteinte' => [fn () => ($this->passage)(['source' => 'google_maps', 'request_payload' => ['type' => 'campaign', 'zone' => ['code' => '69'], 'limit' => 20]]), 'source'],
]);

test('la liste dit quels passages se relancent', function () {
    ($this->passage)();
    ($this->passage)(['source' => 'website', 'request_payload' => []]);
    expect(collect($this->getJson('/api/v1/scraper-runs')->assertOk()->json('data'))->pluck('relancable', 'source')->all())->toBe(['website' => false, 'insee' => true]);
});

test('entreprises par source et rythme : les compteurs des passages, pas le nombre de passages', function () {
    Carbon::setTestNow('2026-12-28 10:00:00');
    $c = ($this->collecte)(['started_at' => now()->subMinutes(30)]);
    $fini = fn (int $n, int $ilYa, string $statut = 'success') => ($this->passage)(['campaign_id' => $c->id, 'status' => $statut, 'finished_at' => now()->subMinutes($ilYa),
        'request_payload' => ['type' => 'campaign'], 'response_payload' => ['companies_processed' => $n]]);
    $fini(40, 2);
    $fini(10, 8, 'partial');
    $fini(500, 25);
    ($this->passage)(['campaign_id' => $c->id, 'response_payload' => ['companies_processed' => 'illisible']]);
    $r = $this->getJson("/api/v1/collectes/{$c->id}/stats")->assertOk();
    expect($r->json('per_source.0'))->toMatchArray(['source' => 'insee', 'total' => 4, 'success' => 2, 'partial' => 1, 'failed' => 1, 'companies' => 550])
        ->and($r->json('companies_per_minute'))->toEqual(5); // 50 en 10 minutes
});

test('« rien à collecter » est dit dans la liste aussi, seulement avant ou entre deux départs', function () {
    ($this->collecte)(['name' => 'ville', 'status' => 'paused', 'zones' => [['type' => 'city', 'code' => '69123']]]);
    ($this->collecte)(['name' => 'bonne', 'status' => 'draft']);
    ($this->collecte)(['name' => 'finie', 'status' => 'completed', 'zones' => [['type' => 'city', 'code' => '69123']]]);
    $lues = collect($this->getJson('/api/v1/collectes')->assertOk()->json('data'))->keyBy('name');
    expect($lues['ville']['sans_etape'])->toContain('ville')->and($lues['bonne']['sans_etape'])->toBeNull()->and($lues['finie']['sans_etape'] ?? null)->toBeNull();
});

test('les comptes par état des passages sont préparés avec le reste du cache', function () {
    ($this->passage)();
    $this->artisan(CrmEntreprisesRechaufferCache::class, ['--workspace' => $this->ws])->assertSuccessful();
    ScraperRun::query()->update(['status' => 'success']); // si la liste recomptait, elle dirait « terminé »
    expect($this->getJson('/api/v1/scraper-runs')->json('meta.par_statut.failed'))->toBe(1)
        ->and(method_exists(ScraperRunsController::class, 'rechaufferComptes'))->toBeTrue();
});
