<?php

use App\Contracts\InseeClient;
use App\Jobs\LaunchCampaignJob;
use App\Jobs\LaunchZoneScrapingJob;
use App\Jobs\MonitorCampaignProgressJob;
use App\Models\ScraperRun;
use App\Models\ScrapingCampaign;
use App\Services\FranceTravail\FranceTravailDiscoveryClient;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
 * Jamais deux lancements pour un même départ de collecte. La tâche porte le `started_at` de son départ (jeton) ; chaque mise en
 * file de zone est prise par un UPDATE conditionné sur `runs_total`. Données fictives, aucun appel externe.
 */
uses(TestCase::class, RefreshDatabase::class);

function ducCollecte(array $plus = []): ScrapingCampaign
{
    [$ws, $auteur] = [(string) Str::uuid(), (string) Str::uuid()];
    DB::table('workspaces')->insert(['id' => $ws, 'name' => 'Duc', 'slug' => 'duc-' . substr($ws, 0, 8), 'created_at' => now(), 'updated_at' => now()]);
    DB::table('users')->insert(['id' => $auteur, 'email' => 'duc-' . substr($auteur, 0, 8) . '@crm.example', 'name' => 'Compte Exemple', 'password_hash' => 'x', 'created_at' => now(), 'updated_at' => now()]);

    return ScrapingCampaign::create($plus + [
        'workspace_id' => $ws, 'created_by' => $auteur, 'name' => 'Collecte Exemple', 'status' => 'running', 'started_at' => now(),
        'sources' => ['insee'], 'zones' => array_map(static fn (string $d): array => ['type' => 'department', 'code' => $d], ['38', '69', '75']),
    ])->refresh();
}

function ducTache(ScrapingCampaign $c, ?string $depart = null): LaunchCampaignJob
{
    return (new LaunchCampaignJob($c->id))->pourEspace($c->workspace_id)->auDepart($depart ?? $c->jetonDepart());
}

function ducZone(ScrapingCampaign $c, ?string $depart, ?InseeClient $insee = null): void
{
    $job = (new LaunchZoneScrapingJob($c->workspace_id, '38', null, null, 10, $c->id, 'insee', false))->auDepart($depart);
    $insee ??= Mockery::mock(InseeClient::class, static fn ($m) => $m->shouldReceive('searchByCriteria')->andReturn([]));
    $job->handle($insee, Mockery::mock(FranceTravailDiscoveryClient::class));
}

/** Charge sérialisée avant la mise en ligne : la propriété du jeton n'y figure pas. */
function ducAncienneCharge(object $job): object
{
    $job = (clone $job)->auDepart('2026-01-05 10:00:00');   // écrit dans la charge, puis retiré
    $charge = preg_replace('/s:6:"depart";s:\d+:"[^"]*";/', '', serialize($job), -1, $n);
    expect($n)->toBe(1);
    $charge = preg_replace_callback('/^(O:\d+:"[^"]+":)(\d+)/', static fn (array $m): string => $m[1] . ((int) $m[2] - 1), $charge);

    return unserialize($charge);
}

/** @return list<string> départements mis en file, dans l'ordre */
function ducZonesEnFile(): array
{
    return Queue::pushed(LaunchZoneScrapingJob::class)->map(static fn (LaunchZoneScrapingJob $j): string => $j->department)->values()->all();
}

test('la même tâche deux fois en file : un seul lancement, un seul suivi', function () {
    Queue::fake();
    $c = ducCollecte();

    ducTache($c)->handle();
    ducTache($c)->handle();

    expect(ducZonesEnFile())->toBe(['38', '69', '75'])->and($c->fresh()->runs_total)->toBe(3);
    Queue::assertPushed(MonitorCampaignProgressJob::class, 1);
    Queue::assertPushed(LaunchZoneScrapingJob::class, static fn (LaunchZoneScrapingJob $j): bool => $j->depart === $c->jetonDepart());
});

test('deux tâches entrelacées : chaque zone part une seule fois', function () {
    $c = ducCollecte();
    $zones = [];
    $seconde = false;
    $file = Mockery::mock(Dispatcher::class);
    $file->shouldReceive('dispatch')->andReturnUsing(static function (object $job) use ($c, &$zones, &$seconde): void {
        if (! $job instanceof LaunchZoneScrapingJob) {
            return;
        }
        $zones[] = $job->department;
        if (! $seconde) {
            $seconde = true;
            ducTache($c)->handle();   // l'autre exemplaire passe pendant la première mise en file
        }
    });
    app()->instance(Dispatcher::class, $file);

    ducTache($c)->handle();

    expect($zones)->toEqualCanonicalizing(['38', '69', '75'])->and($c->fresh()->runs_total)->toBe(3);
});

test('collecte arrêtée ou relancée depuis : la tâche de l\'ancien départ ne lance rien', function (array $changement) {
    Queue::fake();
    $c = ducCollecte(['started_at' => now()->subMinutes(5)]);
    $ancienne = ducTache($c);
    $c->update($changement);

    $ancienne->handle();

    Queue::assertNothingPushed();
    expect($c->fresh()->runs_total)->toBe(0);
})->with([
    'annulée' => [['status' => 'cancelled']],
    'en pause' => [['status' => 'paused']],
    'rendue au brouillon' => [['status' => 'draft', 'started_at' => null]],
    'relancée' => fn () => ['started_at' => now()],
]);

test('collecte arrêtée pendant le lancement : les zones suivantes ne partent pas', function (array $changement) {
    $c = ducCollecte(['started_at' => now()->subMinutes(5)]);
    $zones = [];
    $file = Mockery::mock(Dispatcher::class);
    $file->shouldReceive('dispatch')->andReturnUsing(static function (object $job) use ($c, $changement, &$zones): void {
        $zones[] = $job::class;
        $c->update($changement);
    });
    app()->instance(Dispatcher::class, $file);

    ducTache($c)->handle();

    expect($zones)->toBe([LaunchZoneScrapingJob::class]);
})->with(['annulée' => [['status' => 'cancelled']], 'relancée' => fn () => ['started_at' => now()]]);

test('erreur en cours de lancement : la nouvelle tentative reprend à la zone manquante, sans rejouer les autres', function (string $enPanne) {
    $c = ducCollecte();
    $faites = [];
    $panne = true;
    $file = Mockery::mock(Dispatcher::class);
    $file->shouldReceive('dispatch')->andReturnUsing(static function (object $job) use ($enPanne, &$faites, &$panne): void {
        $nom = $job instanceof LaunchZoneScrapingJob ? $job->department : 'suivi';
        if ($panne && $nom === $enPanne) {
            throw new RuntimeException('file injoignable');
        }
        $faites[] = $nom;
    });
    app()->instance(Dispatcher::class, $file);
    $tache = ducTache($c);

    expect(fn () => $tache->handle())->toThrow(RuntimeException::class, 'file injoignable');
    $panne = false;
    unserialize(serialize($tache))->handle();

    expect(array_values(array_diff($faites, ['suivi'])))->toBe(['38', '69', '75'])
        ->and($faites)->toContain('suivi')->and($c->fresh()->runs_total)->toBe(3);
})->with(['38', '69', '75', 'suivi']);

test('sources simulées : deux passages, un seul relevé par zone', function () {
    Queue::fake();
    $c = ducCollecte(['sources' => ['google_maps']]);

    ducTache($c)->handle();
    ducTache($c)->handle();

    expect(ScraperRun::where('campaign_id', $c->id)->count())->toBe(3)->and($c->fresh()->runs_completed)->toBe(3);
});

test('zone différée d\'un départ annulé puis relancé : elle ne collecte rien ; celle du départ en cours, si', function () {
    $c = ducCollecte(['started_at' => now()->subMinutes(5)]);
    $ancien = $c->jetonDepart();
    $c->update(['started_at' => now()]);

    ducZone($c, $ancien, Mockery::mock(InseeClient::class, static fn ($m) => $m->shouldNotReceive('searchByCriteria')));
    expect(ScraperRun::where('campaign_id', $c->id)->count())->toBe(0);

    ducZone($c, $c->jetonDepart());
    expect(ScraperRun::where('campaign_id', $c->id)->where('status', 'success')->count())->toBe(1);
});

test('tâches en file avant la mise en ligne, sans jeton : lisibles, elles suivent le départ en cours, une seule fois', function () {
    Queue::fake();
    $c = ducCollecte();
    $ancienne = (new LaunchCampaignJob($c->id))->pourEspace($c->workspace_id);

    ducAncienneCharge($ancienne)->handle();
    ducAncienneCharge($ancienne)->handle();
    expect(ducZonesEnFile())->toBe(['38', '69', '75']);

    $zone = ducAncienneCharge(new LaunchZoneScrapingJob($c->workspace_id, '38', null, null, 10, $c->id, 'insee', false));
    expect($zone->depart)->toBeNull();
    ducZone($c, $zone->depart);
    expect(ScraperRun::where('campaign_id', $c->id)->count())->toBe(1);
});
