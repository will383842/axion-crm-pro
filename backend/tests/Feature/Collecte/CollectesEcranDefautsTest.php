<?php

use App\Crm\Scraping\EtapesCollecte;
use App\Jobs\LaunchCampaignJob;
use App\Jobs\LaunchZoneScrapingJob;
use App\Models\ScraperRun;
use App\Models\ScrapingCampaign;
use App\Models\User;
use App\Models\Workspace;
use Database\Seeders\FrenchRegionsSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * Recette des écrans du 28/12/2026, écrans /collectes : une région est collectée par ses départements, une collecte sans étape
 * est refusée, la liste et ses totaux viennent du serveur. Données FICTIVES (dépôt public), files simulées.
 */
const ARA = ['01', '03', '07', '15', '26', '38', '42', '43', '63', '69', '73', '74'];

beforeEach(function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    DB::table('countries')->insertOrIgnore(['code_iso2' => 'FR', 'code_iso3' => 'FRA', 'name_fr' => 'France', 'name_en' => 'France']);
    $this->seed(FrenchRegionsSeeder::class);
    Queue::fake();

    $this->espace = Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'zz-' . Str::random(6), 'name' => 'ZZ Collectes']);
    $this->compte = User::create([
        'id' => (string) Str::uuid(), 'email' => 'zz-' . Str::random(6) . '@example.test', 'name' => 'ZZ',
        'password_hash' => Hash::make('SomePass!1234'), 'current_workspace_id' => $this->espace->id, 'first_login_completed_at' => now(),
    ]);
    setPermissionsTeamId($this->espace->id);
    $this->compte->assignRole('admin');
    $this->actingAs($this->compte);
});

function cedZone(string $type, string $code): array
{
    return ['type' => $type, 'code' => $code];
}

/** @param  list<array{type: string, code: string}>  $zones */
function cedDemande(array $zones, array $plus = []): array
{
    return $plus + ['name' => 'ZZ collecte', 'sources' => ['insee'], 'zones' => $zones, 'max_companies' => 1200];
}

function cedCollecte(array $plus = []): ScrapingCampaign
{
    return ScrapingCampaign::create($plus + [
        'workspace_id' => test()->espace->id, 'created_by' => test()->compte->id, 'name' => 'ZZ collecte', 'status' => 'draft',
        'sources' => ['insee'], 'zones' => [cedZone('department', '38')],
    ]);
}

test('une region part departement par departement, le budget partage entre eux', function () {
    $id = $this->postJson('/api/v1/collectes', cedDemande([cedZone('region', '84')]))->assertCreated()->json('id');
    $this->postJson("/api/v1/collectes/{$id}/start")->assertOk();
    app()->call([new LaunchCampaignJob($id), 'handle']);

    $parties = Queue::pushed(LaunchZoneScrapingJob::class);
    expect($parties->pluck('department')->sort()->values()->all())->toBe(ARA)
        ->and($parties->pluck('limit')->unique()->all())->toBe([100])
        ->and(ScrapingCampaign::findOrFail($id)->runs_total)->toBe(12);
});

test('un departement choisi avec sa region ne part qu une fois', function () {
    $etapes = EtapesCollecte::prevues(cedCollecte(['zones' => [cedZone('department', '69'), cedZone('region', '84')]]));

    expect($etapes)->toHaveCount(12);
});

test('la fiche nomme les zones, et les departements d une region', function () {
    DB::table('cities')->insert(['code_insee' => '57463', 'department' => '57', 'name' => 'Metz', 'slug' => 'metz']);
    $c = cedCollecte(['zones' => [cedZone('department', '38'), cedZone('region', '84'), cedZone('city', '57463')]]);

    $zones = $this->getJson("/api/v1/collectes/{$c->id}")->assertOk()->json('zones');
    expect(array_column($zones, 'label'))->toBe(['Isère', 'Auvergne-Rhône-Alpes', 'Metz'])
        ->and($zones[1]['departements'])->toBe(ARA);
});

test('une collecte sans aucune etape est refusee a la creation, avec une phrase claire', function (array $zones, array $sources, string $champ, string $message) {
    $this->postJson('/api/v1/collectes', cedDemande($zones, ['sources' => $sources]))
        ->assertUnprocessable()->assertJsonPath("errors.{$champ}.0", $message);
    expect(ScrapingCampaign::count())->toBe(0);
})->with([
    'ville seule' => [[['type' => 'city', 'code' => '33063']], ['insee'], 'zones', EtapesCollecte::REFUS_VILLE],
    'ville a cote d un departement' => [[['type' => 'department', 'code' => '33'], ['type' => 'city', 'code' => '33063']], ['insee'], 'zones', EtapesCollecte::REFUS_VILLE],
    'region inconnue' => [[['type' => 'region', 'code' => '999']], ['insee'], 'zones', EtapesCollecte::REFUS_REGION],
    'aucune source de decouverte' => [[['type' => 'department', 'code' => '33']], ['bodacc'], 'sources', EtapesCollecte::REFUS_SOURCES],
]);

test('un brouillon modifie ne peut pas non plus perdre toutes ses etapes', function () {
    $c = cedCollecte();
    $this->putJson("/api/v1/collectes/{$c->id}", ['zones' => [cedZone('city', '33063')]])->assertUnprocessable()->assertJsonValidationErrors(['zones']);
    $this->putJson("/api/v1/collectes/{$c->id}", ['name' => 'ZZ renommée'])->assertOk();
});

test('un ancien brouillon sans etape ne se lance pas : il reste un brouillon', function () {
    $c = cedCollecte(['zones' => [cedZone('city', '33063')]]);

    $this->postJson("/api/v1/collectes/{$c->id}/start")->assertUnprocessable()->assertJsonPath('message', EtapesCollecte::REFUS_VILLE);
    expect($c->refresh()->status)->toBe('draft');
    Queue::assertNothingPushed();
});

test('une ancienne collecte planifiee sans etape finit en echec, jamais en cours', function () {
    $c = cedCollecte(['zones' => [cedZone('city', '33063')], 'status' => 'scheduled', 'scheduled_at' => now()->subMinute()]);

    $this->artisan('campaigns:start-scheduled');
    expect($c->refresh()->status)->toBe('failed')->and($c->finished_at)->not->toBeNull();
    Queue::assertNothingPushed();
});

test('la liste donne ses totaux, page par page, par etat et avec les archivees', function () {
    foreach (range(1, 4) as $i) {
        cedCollecte(['name' => "ZZ terminée {$i}", 'status' => 'completed', 'companies_created' => 10]);
    }
    cedCollecte(['name' => 'ZZ échec', 'status' => 'failed', 'companies_created' => 5]);
    $rangee = cedCollecte(['name' => 'ZZ rangée', 'status' => 'cancelled', 'companies_created' => 7]);
    DB::table('scraping_campaigns')->where('id', $rangee->id)->update(['archived_at' => now()]);

    $r = $this->getJson('/api/v1/collectes?per_page=2&page=2')->assertOk();
    expect($r->json('data'))->toHaveCount(2)
        ->and($r->json('meta.total'))->toBe(5)->and($r->json('meta.last_page'))->toBe(3)
        ->and($r->json('meta.par_statut'))->toEqual(['completed' => 4, 'failed' => 1])
        // Toutes les collectes de l'espace, archivées comprises : ni la page, ni la recherche, ni l'onglet n'y changent rien.
        ->and($r->json('meta.entreprises_creees'))->toBe(52);

    $r = $this->getJson('/api/v1/collectes?status=failed&search=chec')->assertOk();
    expect($r->json('meta.total'))->toBe(1)
        ->and($r->json('meta.par_statut'))->toEqual(['failed' => 1])
        ->and($r->json('meta.totaux'))->toEqual(['completed' => 4, 'failed' => 1])
        ->and($r->json('meta.entreprises_creees'))->toBe(52);

    expect($this->getJson('/api/v1/collectes?archivees=tous')->json('meta.totaux'))->toEqual(['completed' => 4, 'failed' => 1, 'cancelled' => 1]);
});

test('les totaux ne comptent que les collectes de mon espace', function () {
    $autre = Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'zz-' . Str::random(6), 'name' => 'ZZ Autre']);
    cedCollecte(['workspace_id' => $autre->id, 'status' => 'completed', 'companies_created' => 99]);

    $meta = $this->getJson('/api/v1/collectes')->assertOk()->json('meta');
    expect($meta['totaux'])->toBe([])->and($meta['entreprises_creees'])->toBe(0);
});

test('une date de demarrage passee est refusee en francais', function () {
    $message = $this->postJson('/api/v1/collectes', cedDemande([cedZone('department', '38')], ['scheduled_at' => now()->subHour()->toIso8601String()]))
        ->assertUnprocessable()->json('errors.scheduled_at.0');

    expect($message)->toBe('La date de démarrage est déjà passée : choisissez une date à venir.')
        ->and(__('validation.after'))->not->toBe('validation.after');
});

test('le detail d un passage recoit sa demande lisible, pas un texte brut', function () {
    $c = cedCollecte();
    ScraperRun::create(['workspace_id' => $this->espace->id, 'campaign_id' => $c->id, 'source' => 'insee', 'status' => 'partial', 'request_payload' => ['department' => '69', 'limit' => 100]]);

    $this->getJson("/api/v1/collectes/{$c->id}/stats")->assertOk()
        ->assertJsonPath('last_events.0.request_payload.department', '69')->assertJsonPath('last_events.0.request_payload.limit', 100);
});

test('une collecte deja enregistree, departement et ville : le departement part', function (string $statut) {
    $c = cedCollecte(['zones' => [cedZone('city', '33063'), cedZone('department', '38')], 'status' => $statut, 'scheduled_at' => $statut === 'scheduled' ? now()->subMinute() : null]);

    $statut === 'scheduled' ? $this->artisan('campaigns:start-scheduled') : $this->postJson("/api/v1/collectes/{$c->id}/start")->assertOk();
    expect($c->refresh()->status)->toBe('running');
    app()->call([new LaunchCampaignJob($c->id), 'handle']);
    expect(Queue::pushed(LaunchZoneScrapingJob::class)->pluck('department')->all())->toBe(['38']);
})->with(['scheduled', 'draft']);

test('reprendre une collecte sans aucune etape est refuse, comme la lancer', function () {
    $c = cedCollecte(['zones' => [cedZone('city', '33063')], 'status' => 'paused', 'paused_at' => now(), 'started_at' => now()->subHour(), 'paused_reason' => 'manual']);

    $this->postJson("/api/v1/collectes/{$c->id}/resume")->assertUnprocessable()->assertJsonPath('message', EtapesCollecte::REFUS_VILLE);
    expect($c->refresh()->status)->toBe('paused');
    Queue::assertNothingPushed();
});

test('la fiche dit pourquoi une collecte sans etape ne part pas', function () {
    $sans = cedCollecte(['zones' => [cedZone('city', '33063')], 'status' => 'failed']);
    $avec = cedCollecte(['zones' => [cedZone('city', '33063'), cedZone('department', '38')], 'status' => 'failed']);

    $this->getJson("/api/v1/collectes/{$sans->id}")->assertOk()->assertJsonPath('sans_etape', EtapesCollecte::REFUS_VILLE);
    $this->getJson("/api/v1/collectes/{$avec->id}")->assertOk()->assertJsonPath('sans_etape', null);
});

test('partie avant que les regions comptent : la reprise continue apres les departements deja lances', function () {
    // L'ancien plan ignorait la région : [38, 57]. Curseur à 1 : le 38 est parti, le 57 est le suivant, la région vient après.
    $c = cedCollecte(['zones' => [cedZone('region', '84'), cedZone('department', '38'), cedZone('department', '57')], 'status' => 'paused',
        'paused_at' => now(), 'paused_reason' => 'manual', 'started_at' => now()->subHour(), 'runs_total' => 1, 'runs_completed' => 1]);

    $this->postJson("/api/v1/collectes/{$c->id}/resume")->assertOk();
    app()->call([new LaunchCampaignJob($c->id), 'handle']);
    expect(Queue::pushed(LaunchZoneScrapingJob::class)->pluck('department')->all())->toBe(['57', ...array_values(array_diff(ARA, ['38']))]);
});

test('la Corse et l outre-mer se deplient avec leurs vrais codes', function (string $region, array $departements) {
    $etapes = EtapesCollecte::prevues(cedCollecte(['zones' => [cedZone('region', $region)]]));

    expect(array_map(static fn (array $e): string => $e['zone']['code'], $etapes))->toBe($departements);
})->with(['Corse' => ['94', ['2A', '2B']], 'Guadeloupe' => ['01', ['971']], 'La Réunion' => ['04', ['974']], 'Mayotte' => ['06', ['976']]]);
