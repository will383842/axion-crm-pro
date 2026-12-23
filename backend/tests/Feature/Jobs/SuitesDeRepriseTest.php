<?php

use App\Contracts\InseeClient;
use App\Crm\Scraping\EtapesCollecte;
use App\Data\Sources\InseeCompanyData;
use App\Jobs\EnrichCompanyJob;
use App\Jobs\LaunchCampaignJob;
use App\Jobs\LaunchZoneScrapingJob;
use App\Jobs\MonitorCampaignProgressJob;
use App\Models\ScraperRun;
use App\Models\ScrapingCampaign;
use App\Models\User;
use App\Models\Workspace;
use App\Services\FranceTravail\FranceTravailDiscoveryClient;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
 * Après une reprise : le rythme, la durée maximale et le suivi unique tiennent. La file est tenue par le test et respecte l'heure
 * de chaque tâche : `sdrAvancer()` déroule le temps, seconde par seconde. Données fictives, aucun appel externe.
 */
uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->travelTo(now()->startOfSecond());
    $this->debut = now()->getTimestamp();
    $this->file = [];      // [heure, numéro d'ordre, tâche sérialisée]
    $this->departs = [];   // [seconde depuis le début, zone]
    $this->fileEnPanne = false;
    $numero = 0;
    $bus = Mockery::mock(Dispatcher::class);
    $bus->shouldReceive('dispatch')->andReturnUsing(function (object $job) use (&$numero): void {
        throw_if($this->fileEnPanne, RuntimeException::class, 'file injoignable');
        $heure = $job->delay instanceof DateTimeInterface ? (float) $job->delay->format('U.u') : now()->getTimestamp() + (int) $job->delay;
        $this->file[] = [max($heure, (float) now()->format('U.u')), ++$numero, serialize($job)];
    });
    app()->instance(Dispatcher::class, $bus);
    $this->insee = Mockery::mock(InseeClient::class);
    $this->insee->shouldReceive('searchByCriteria')->andReturnUsing(function (array $criteres): array {
        $this->departs[] = [now()->getTimestamp() - $this->debut, $criteres['department']];

        return [];
    })->byDefault();

    $espace = Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'sdr-' . Str::random(6), 'name' => 'Suites']);
    $this->compte = User::create(['id' => (string) Str::uuid(), 'email' => 'sdr-' . Str::random(6) . '@crm.example', 'name' => 'Compte Exemple',
        'password_hash' => 'x', 'current_workspace_id' => $espace->id, 'first_login_completed_at' => now()]);
    setPermissionsTeamId($espace->id);
    $this->compte->assignRole('admin');
    $this->actingAs($this->compte);
});

/** @param  array<string, mixed>  $plus */
function sdrDemarrer(int $zones, int $parMinute, array $plus = []): void
{
    test()->collecte = ScrapingCampaign::create($plus + [
        'workspace_id' => test()->compte->current_workspace_id, 'created_by' => test()->compte->id, 'name' => 'Collecte Exemple', 'status' => 'draft',
        'sources' => ['insee'], 'max_requests_per_minute' => $parMinute, 'zones' => array_map(static fn (string $z): array => ['type' => 'department', 'code' => $z], sdrZones($zones)),
    ])->refresh();
    sdrGeste('start');
}

/** @return list<string> */
function sdrZones(int $n): array
{
    return array_map(static fn (int $i): string => sprintf('%03d', $i), range(1, $n));
}

function sdrGeste(string $geste): void
{
    test()->postJson('/api/v1/campaigns/' . test()->collecte->id . '/' . $geste)->assertOk();
}

function sdrEtat(): ScrapingCampaign
{
    return test()->collecte->fresh();
}

/** Exécute, dans l'ordre et à leur heure, les tâches dues jusqu'à `$seconde` (depuis le début). */
function sdrAvancer(int $seconde): void
{
    $fin = test()->debut + $seconde;
    while (true) {
        $file = test()->file;
        usort($file, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
        if (($file[0][0] ?? INF) > $fin) {
            break;
        }
        [$heure, , $charge] = array_shift($file);
        test()->file = $file;
        test()->travelTo(now()->setTimestamp((int) $heure));
        $job = unserialize($charge);
        match ($job::class) {
            LaunchZoneScrapingJob::class => $job->handle(test()->insee, Mockery::mock(FranceTravailDiscoveryClient::class)),
            LaunchCampaignJob::class, MonitorCampaignProgressJob::class => $job->handle(),
            EnrichCompanyJob::class => null,   // hors sujet
        };
    }
    test()->travelTo(now()->setTimestamp($fin));
}

function sdrPauseEntre(int $pause, int $reprise): void
{
    sdrAvancer($pause);
    sdrGeste('pause');
    sdrAvancer($reprise);
    sdrGeste('resume');
}

/** @return list<MonitorCampaignProgressJob> */
function sdrSuivis(): array
{
    return array_values(array_filter(array_map(static fn (array $t): object => unserialize($t[2]), test()->file), static fn (object $j): bool => $j instanceof MonitorCampaignProgressJob));
}

/** Le plus grand nombre de départs dans une minute glissante. */
function sdrPointe(): int
{
    $heures = array_column(test()->departs, 0);

    return max(array_map(static fn (int $h): int => count(array_filter($heures, static fn (int $a): bool => $a >= $h && $a < $h + 60)), $heures));
}

// ── 1. Le rythme ────────────────────────────────────────────────────────────

test('rythme : après une ou plusieurs reprises, jamais plus de départs par minute glissante que permis ; aucune zone perdue ni doublée', function (int $zones, int $parMinute, array $pauses) {
    sdrDemarrer($zones, $parMinute);
    foreach ($pauses as [$pause, $reprise]) {
        sdrPauseEntre($pause, $reprise);
    }
    sdrAvancer(1200);

    expect(sdrPointe())->toBeLessThanOrEqual($parMinute)
        ->and(array_column($this->departs, 1))->toEqualCanonicalizing(sdrZones($zones))
        ->and(sdrEtat()->status)->toBe('completed');
})->with([
    'l\'exemple : 100 zones à 30 par minute, pause à 20 s, reprise à 100 s' => [100, 30, [[20, 100]]],
    'deux pauses, la seconde pendant que les zones reportées attendent' => [100, 30, [[20, 100], [230, 250]]],
    'trois pauses courtes' => [40, 30, [[11, 31], [33, 36], [41, 70]]],
    'reprise quand plus rien n\'attend en file' => [40, 30, [[20, 300]]],
]);

test('rythme : une collecte lancée avant ce lot, sans heure de départ notée, le respecte aussi', function () {
    sdrDemarrer(60, 30);
    sdrAvancer(20);
    sdrGeste('pause');
    sdrEtat()->update(['per_source_limits' => null]);
    sdrAvancer(60);
    sdrGeste('resume');
    sdrAvancer(600);

    expect(sdrPointe())->toBeLessThanOrEqual(30)->and(array_column($this->departs, 1))->toEqualCanonicalizing(sdrZones(60));
});

test('rythme : une zone interrompue en plein travail repart elle aussi après celles en file', function () {
    $fiches = array_map(static fn (int $i): InseeCompanyData => new InseeCompanyData(siren: (string) (900000000 + $i), denomination: "Société Exemple {$i}"), range(1, 2));
    $this->insee->shouldReceive('searchByCriteria')->andReturnUsing(function (array $criteres) use ($fiches): array {
        $this->departs[] = [now()->getTimestamp() - $this->debut, $criteres['department']];
        if (count($this->departs) === 1) {
            sdrGeste('pause');       // la pause tombe pendant la première zone ; « Reprendre » suit avant que son relevé soit écrit
            ScraperRun::updated(static function (ScraperRun $r): void {
                if (sdrEtat()->status === 'paused') {
                    sdrGeste('resume');
                }
            });
        }

        return $fiches;
    });
    sdrDemarrer(4, 6);
    try {
        sdrAvancer(300);
    } finally {
        ScraperRun::flushEventListeners();
    }

    expect($this->departs)->toBe([[0, '001'], [10, '002'], [20, '003'], [30, '004'], [40, '001']]);
});

// ── 2. La durée maximale ────────────────────────────────────────────────────

test('durée : le temps passé en pause ne compte pas, même en deux fois', function () {
    sdrDemarrer(100, 1, ['max_duration_minutes' => 60]);
    sdrAvancer(600);
    sdrGeste('pause');
    sdrAvancer(90_000);
    expect(sdrEtat()->elapsed_minutes)->toBe(10);      // figée pendant la pause
    sdrGeste('resume');
    sdrAvancer(90_000 + 1200);
    expect(sdrEtat()->only(['status', 'elapsed_minutes', 'remaining_minutes']))->toBe(['status' => 'running', 'elapsed_minutes' => 30, 'remaining_minutes' => 30]);

    sdrGeste('pause');
    sdrAvancer(200_000);
    sdrGeste('resume');
    sdrAvancer(200_000 + 1700);
    expect(sdrEtat()->status)->toBe('running');
    sdrAvancer(200_000 + 1900);                        // 60 minutes de travail : le plafond tient toujours
    expect(sdrEtat()->only(['status', 'paused_reason']))->toBe(['status' => 'paused', 'paused_reason' => 'quota_duration']);
});

test('durée : « Reprendre » refusé par la file ne compte pas la pause deux fois', function () {
    sdrDemarrer(100, 1, ['max_duration_minutes' => 60]);
    sdrAvancer(600);
    sdrGeste('pause');
    sdrAvancer(3600);
    $this->fileEnPanne = true;
    $this->postJson("/api/v1/campaigns/{$this->collecte->id}/resume")->assertStatus(503);
    $this->fileEnPanne = false;
    sdrAvancer(7200);
    sdrGeste('resume');
    sdrAvancer(7200 + 600);

    expect(sdrEtat()->elapsed_minutes)->toBe(20);
});

test('durée dépassée mais toutes les zones finies : « Terminée », pas en pause', function () {
    sdrDemarrer(1, 30, ['max_duration_minutes' => 5]);
    sdrAvancer(20);
    $this->travelTo(now()->addMinutes(10));            // le suivi passe en retard
    $suivi = sdrSuivis()[0];
    $suivi->handle();

    expect(sdrEtat()->only(['status', 'paused_reason']))->toBe(['status' => 'completed', 'paused_reason' => null]);
});

test('données de suivi : absentes de l\'API, et les limites par source restent intactes', function () {
    $limites = ['insee' => ['rpm' => 12, 'daily' => 300]];
    sdrDemarrer(3, 30, ['per_source_limits' => $limites]);
    sdrPauseEntre(3, 200);
    sdrAvancer(203);

    $this->getJson("/api/v1/campaigns/{$this->collecte->id}")->assertOk()->assertJsonPath('per_source_limits', $limites);
    expect(array_intersect_key(sdrEtat()->per_source_limits, $limites))->toBe($limites);
});

// ── 3. Les zones reportées ──────────────────────────────────────────────────

test('reportées : un relevé suivi d\'un plus récent pour la même zone et la même source est ignoré', function () {
    $this->collecte = ScrapingCampaign::create(['workspace_id' => $this->compte->current_workspace_id, 'created_by' => $this->compte->id, 'name' => 'Collecte Exemple',
        'status' => 'paused', 'started_at' => now(), 'sources' => ['insee', 'france_travail'], 'zones' => [['type' => 'department', 'code' => '38']], 'runs_total' => 2])->refresh();
    $releve = fn (string $source, string $zone, ?string $motif): ScraperRun => ScraperRun::create(['workspace_id' => $this->collecte->workspace_id, 'campaign_id' => $this->collecte->id,
        'source' => $source, 'status' => $motif === null ? 'success' : 'cancelled', 'started_at' => now(), 'finished_at' => now(),
        'request_payload' => ['department' => $zone, 'limit' => 10], 'response_payload' => ['motif_arret' => $motif]]);

    $depasse = $releve('insee', '38', EtapesCollecte::MOTIF_PAUSE);
    $releve('insee', '38', null);
    $autreSource = $releve('france_travail', '38', EtapesCollecte::MOTIF_PAUSE);
    $autreZone = $releve('insee', '69', EtapesCollecte::MOTIF_PAUSE);
    $releve('insee', '75', EtapesCollecte::MOTIF_PAUSE);
    $dernier = $releve('insee', '75', EtapesCollecte::MOTIF_PAUSE);

    expect(EtapesCollecte::reportees($this->collecte->id)->orderBy('id')->pluck('id')->all())->toBe([$autreSource->id, $autreZone->id, $dernier->id]);
    $this->collecte->update(['status' => 'running']);
    expect(EtapesCollecte::reprendre($this->collecte, $depasse))->toBeFalse();
});

// ── 4. Le suivi unique ──────────────────────────────────────────────────────

test('suivi : un seul actif, même si pause et reprise tiennent en moins de 60 s', function (array $pauses) {
    sdrDemarrer(10, 1);
    foreach ($pauses as [$pause, $reprise]) {
        sdrPauseEntre($pause, $reprise);
    }
    sdrAvancer(300);
    expect(sdrSuivis())->toHaveCount(1)->and(sdrEtat()->status)->toBe('running');

    sdrAvancer(1200);
    expect(sdrSuivis())->toBe([])->and(sdrEtat()->status)->toBe('completed')->and($this->departs)->toHaveCount(10);
})->with([
    'rien n\'a été reporté' => [[[40, 50]]],
    'une zone a été reportée' => [[[55, 65]]],
    'trois fois de suite' => [[[32, 34], [36, 38], [40, 42]]],
]);

test('suivi : après une erreur, le suivi actif garde sa place ; un suivi remplacé ne la reprend pas', function () {
    sdrDemarrer(10, 1);
    sdrAvancer(40);
    [$remplace] = sdrSuivis();
    sdrPauseEntre(41, 42);
    sdrAvancer(43);
    $this->file = array_values(array_filter($this->file, static fn (array $t): bool => ! unserialize($t[2]) instanceof MonitorCampaignProgressJob));
    $remplace->failed(new RuntimeException('x'));
    sdrAvancer(200);
    expect(sdrSuivis())->toBe([]);

    sdrPauseEntre(201, 202);
    sdrAvancer(203);
    [$actif] = sdrSuivis();
    $this->file = array_values(array_filter($this->file, static fn (array $t): bool => ! unserialize($t[2]) instanceof MonitorCampaignProgressJob));
    $actif->failed(new RuntimeException('x'));
    sdrAvancer(400);
    expect(sdrSuivis())->toHaveCount(1);
});
