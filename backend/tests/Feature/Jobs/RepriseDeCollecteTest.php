<?php

use App\Contracts\InseeClient;
use App\Data\Sources\InseeCompanyData;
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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
 * Une pause ou une erreur pendant le lancement ne perd aucune zone et n'en double aucune. Les gestes passent par l'API ; la file
 * est tenue par le test, qui choisit quand chaque tâche s'exécute. Données fictives, aucun appel externe.
 */
uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->file = [];        // tâches en attente, telles que la file les garde (sérialisées)
    $this->collectees = [];  // départements réellement collectés
    $this->avantEnvoi = null;
    $bus = Mockery::mock(Dispatcher::class);
    $bus->shouldReceive('dispatch')->andReturnUsing(function (object $job): void {
        ($this->avantEnvoi)?->__invoke($job);
        $this->file[] = serialize($job);
    });
    app()->instance(Dispatcher::class, $bus);
    $this->insee = Mockery::mock(InseeClient::class);
    $this->insee->shouldReceive('searchByCriteria')->andReturnUsing(function (array $criteres): array {
        $this->collectees[] = $criteres['department'];

        return [];
    })->byDefault();

    $espace = Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'rdc-' . Str::random(6), 'name' => 'Reprise']);
    $compte = User::create(['id' => (string) Str::uuid(), 'email' => 'rdc-' . Str::random(6) . '@crm.example', 'name' => 'Compte Exemple',
        'password_hash' => 'x', 'current_workspace_id' => $espace->id, 'first_login_completed_at' => now()]);
    setPermissionsTeamId($espace->id);
    $compte->assignRole('admin');
    $this->actingAs($compte);
    $this->collecte = ScrapingCampaign::create([
        'workspace_id' => $espace->id, 'created_by' => $compte->id, 'name' => 'Collecte Exemple', 'status' => 'draft', 'sources' => ['insee'],
        'zones' => array_map(static fn (string $d): array => ['type' => 'department', 'code' => $d], ['38', '69', '75']),
    ])->refresh();
});

function rdcGeste(string $geste): void
{
    test()->postJson('/api/v1/campaigns/' . test()->collecte->id . '/' . $geste)->assertOk();
}

function rdcEtat(): ScrapingCampaign
{
    return test()->collecte->fresh();
}

/** Exécute les tâches de ce type en attente au moment de l'appel ; une tâche qui échoue passe par `failed()`, comme dans la file. */
function rdcExecuter(string $classe): void
{
    $lot = array_filter(test()->file, static fn (string $j): bool => unserialize($j) instanceof $classe);
    test()->file = array_diff_key(test()->file, $lot);
    foreach ($lot as $charge) {
        try {
            $job = unserialize($charge);
            $job instanceof LaunchZoneScrapingJob ? $job->handle(test()->insee, Mockery::mock(FranceTravailDiscoveryClient::class)) : $job->handle();
        } catch (Throwable $e) {
            unserialize($charge)->failed($e);
        }
    }
}

function rdcEnAttente(string $classe): int
{
    return count(array_filter(test()->file, static fn (string $j): bool => unserialize($j) instanceof $classe));
}

/** Tout se vide : lancement, zones, suivi. La collecte doit finir, chaque zone collectée une fois. */
function rdcFinirEtVerifier(string $jeton): void
{
    rdcExecuter(LaunchCampaignJob::class);
    rdcExecuter(LaunchZoneScrapingJob::class);
    expect(rdcEnAttente(MonitorCampaignProgressJob::class))->toBeGreaterThanOrEqual(1);
    rdcExecuter(MonitorCampaignProgressJob::class);
    expect(test()->collectees)->toEqualCanonicalizing(['38', '69', '75'])
        ->and(rdcEtat()->only(['status', 'runs_total', 'runs_completed']))->toBe(['status' => 'completed', 'runs_total' => 3, 'runs_completed' => 3])
        ->and(rdcEtat()->jetonDepart())->toBe($jeton);
}

/** Fait `$action` juste avant la mise en file de la n-ième zone. */
function rdcAvantLaZone(int $n, Closure $action): void
{
    $vues = 0;
    test()->avantEnvoi = static function (object $job) use ($n, $action, &$vues): void {
        if ($job instanceof LaunchZoneScrapingJob && ++$vues === $n) {
            $action();
        }
    };
}

test('pause avant, pendant ou juste après le lancement : « Reprendre » fait partir la suite, sans perte ni doublon', function (?int $avantZone, int $parties) {
    $this->travelTo(now()->startOfSecond());
    rdcGeste('start');
    $jeton = rdcEtat()->jetonDepart();
    if ($avantZone === null) {
        rdcGeste('pause');
    } else {
        rdcAvantLaZone($avantZone, static fn () => rdcGeste('pause'));
    }
    rdcExecuter(LaunchCampaignJob::class);
    $this->avantEnvoi = null;
    expect(rdcEtat()->status)->toBe('paused')->and(rdcEtat()->runs_total)->toBe($parties);

    $this->travel(5)->minutes();
    rdcGeste('resume');
    expect(rdcEtat()->runs_total)->toBe($parties);   // le curseur n'est pas remis à zéro
    rdcFinirEtVerifier($jeton);
})->with(['avant' => [null, 0], 'à la première zone' => [1, 1], 'au milieu' => [2, 2], 'à la dernière' => [3, 3]]);

test('pause puis reprise avant que la tâche de lancement passe : deux tâches en file, un seul lancement', function () {
    rdcGeste('start');
    $jeton = rdcEtat()->jetonDepart();
    rdcGeste('pause');
    rdcGeste('resume');
    expect(rdcEnAttente(LaunchCampaignJob::class))->toBe(2);
    rdcFinirEtVerifier($jeton);
});

test('zones différées dont l\'heure tombe pendant la pause : elles repartent à la reprise, même après deux pauses', function () {
    rdcGeste('start');
    $jeton = rdcEtat()->jetonDepart();
    rdcExecuter(LaunchCampaignJob::class);
    foreach ([1, 2] as $_) {
        rdcGeste('pause');
        rdcExecuter(LaunchZoneScrapingJob::class);
        rdcExecuter(MonitorCampaignProgressJob::class);
        expect($this->collectees)->toBe([])->and(rdcEtat()->status)->toBe('paused');

        rdcGeste('resume');
        rdcExecuter(MonitorCampaignProgressJob::class);
        expect(rdcEtat()->status)->toBe('running');       // reportées : pas « Terminée »
        rdcExecuter(LaunchCampaignJob::class);
        expect(rdcEnAttente(LaunchZoneScrapingJob::class))->toBe(3);
    }
    rdcFinirEtVerifier($jeton);
});

test('zone interrompue en plein travail par la pause : reprise là où elle s\'est arrêtée', function () {
    $fiches = array_map(static fn (int $i): InseeCompanyData => new InseeCompanyData(siren: (string) (900000000 + $i), denomination: "Société Exemple {$i}"), range(1, 15));
    $this->collecte->update(['zones' => [['type' => 'department', 'code' => '38']]]);
    $this->insee->shouldReceive('searchByCriteria')->andReturn($fiches);
    rdcGeste('start');
    rdcExecuter(LaunchCampaignJob::class);
    $this->avantEnvoi = static fn (object $job) => ScrapingCampaign::query()->whereKey(test()->collecte->id)->update(['status' => 'paused', 'paused_reason' => 'manual']);
    rdcExecuter(LaunchZoneScrapingJob::class);           // la pause tombe à la 1re fiche, elle est lue à la 11e
    $this->avantEnvoi = null;
    expect(rdcEtat()->only(['companies_created', 'runs_completed']))->toBe(['companies_created' => 10, 'runs_completed' => 0]);

    rdcGeste('resume');
    rdcExecuter(LaunchCampaignJob::class);
    rdcExecuter(LaunchZoneScrapingJob::class);
    rdcExecuter(MonitorCampaignProgressJob::class);
    expect(rdcEtat()->only(['status', 'companies_created', 'runs_completed']))->toBe(['status' => 'completed', 'companies_created' => 15, 'runs_completed' => 1]);
});

test('reprise passée pendant que la zone notait la pause : elle repart d\'elle-même, une seule fois', function () {
    rdcGeste('start');
    $jeton = rdcEtat()->jetonDepart();
    rdcExecuter(LaunchCampaignJob::class);
    rdcGeste('pause');
    ScraperRun::creating(static function (ScraperRun $r): void {
        if (rdcEtat()->status === 'paused') {
            rdcGeste('resume');
        }
    });
    try {
        rdcExecuter(LaunchZoneScrapingJob::class);
    } finally {
        ScraperRun::flushEventListeners();
    }
    rdcFinirEtVerifier($jeton);
});

test('erreur sur la première, au milieu ou sur la dernière zone : en pause avec son motif, puis « Reprendre » finit', function (int $n) {
    Log::spy();
    rdcGeste('start');
    $jeton = rdcEtat()->jetonDepart();
    rdcAvantLaZone($n, static fn () => throw new RuntimeException('file injoignable secret-exemple'));
    rdcExecuter(LaunchCampaignJob::class);
    $this->avantEnvoi = null;

    expect(rdcEtat()->only(['status', 'paused_reason', 'runs_total']))->toBe(['status' => 'paused', 'paused_reason' => 'lancement_interrompu', 'runs_total' => $n - 1]);
    Log::shouldHaveReceived('error')->once()->withArgs(static fn (string $m, array $c): bool => ! str_contains($m . json_encode($c), 'secret-exemple')
        && $c === ['campaign_id' => test()->collecte->id, 'exception' => RuntimeException::class, 'en_pause' => true]);

    rdcGeste('resume');
    rdcFinirEtVerifier($jeton);
})->with([1, 2, 3]);

test('erreur pendant la reprise des zones reportées : en pause, et la reprise suivante les fait toutes repartir', function () {
    rdcGeste('start');
    $jeton = rdcEtat()->jetonDepart();
    rdcExecuter(LaunchCampaignJob::class);
    rdcGeste('pause');
    rdcExecuter(LaunchZoneScrapingJob::class);
    rdcGeste('resume');
    rdcAvantLaZone(2, static fn () => throw new RuntimeException('file injoignable'));
    rdcExecuter(LaunchCampaignJob::class);
    $this->avantEnvoi = null;
    expect(rdcEtat()->paused_reason)->toBe(ScrapingCampaign::PAUSE_LANCEMENT_INTERROMPU);

    rdcGeste('resume');
    rdcFinirEtVerifier($jeton);
});

test('tâche morte : une collecte annulée, relancée ou entièrement lancée n\'est pas mise en pause', function (Closure $changement, string $attendu) {
    rdcGeste('start');
    $morte = (new LaunchCampaignJob($this->collecte->id))->pourEspace($this->collecte->workspace_id)->auDepart(rdcEtat()->jetonDepart());
    $changement();
    $morte->failed(new RuntimeException('x'));
    expect(rdcEtat()->status)->toBe($attendu);
})->with([
    'annulée' => [static fn () => rdcGeste('cancel'), 'cancelled'],
    'relancée' => [static fn () => rdcEtat()->update(['started_at' => now()->addMinutes(3)]), 'running'],
    'entièrement lancée' => [static fn () => rdcExecuter(LaunchCampaignJob::class), 'running'],
]);

test('annulation pendant le lancement : plus rien ne part, ni ne se reprend', function () {
    rdcGeste('start');
    rdcAvantLaZone(2, static fn () => rdcGeste('cancel'));
    rdcExecuter(LaunchCampaignJob::class);
    $this->avantEnvoi = null;
    rdcExecuter(LaunchZoneScrapingJob::class);

    expect($this->collectees)->toBe([])->and(rdcEtat()->status)->toBe('cancelled')->and(ScraperRun::count())->toBe(0);
    $this->postJson("/api/v1/campaigns/{$this->collecte->id}/resume")->assertStatus(422);
});

test('suivi : pas « Terminée » tant qu\'une zone prévue n\'est pas partie, même si toutes les parties sont finies', function () {
    rdcGeste('start');
    rdcAvantLaZone(2, static fn () => throw new RuntimeException('x'));
    rdcExecuter(LaunchCampaignJob::class);
    $this->avantEnvoi = null;
    rdcEtat()->update(['status' => 'running']);
    rdcExecuter(LaunchZoneScrapingJob::class);
    (new MonitorCampaignProgressJob($this->collecte->id))->handle();

    expect(rdcEtat()->only(['status', 'runs_total', 'runs_completed']))->toBe(['status' => 'running', 'runs_total' => 1, 'runs_completed' => 1]);
});

test('jeton : le même à l\'écriture et à la relecture, quel que soit le fuseau de la session PostgreSQL', function (string $ecriture, string $relecture, bool $programmee) {
    DB::statement("SET TIME ZONE '{$ecriture}'");
    if ($programmee) {
        $this->collecte->update(['status' => 'scheduled', 'scheduled_at' => now()->subMinute()]);
        $this->artisan('campaigns:start-scheduled')->assertSuccessful();
    } else {
        rdcGeste('start');
    }
    $jeton = unserialize(end($this->file))->depart;
    DB::statement("SET TIME ZONE '{$relecture}'");

    expect($jeton)->toBe(rdcEtat()->jetonDepart());
    rdcExecuter(LaunchCampaignJob::class);
    rdcExecuter(LaunchZoneScrapingJob::class);
    expect($this->collectees)->toBe(['38', '69', '75']);
})->with([
    'Paris' => ['Europe/Paris', 'Europe/Paris'], 'absent ou vide (UTC)' => ['UTC', 'UTC'], 'autre' => ['America/New_York', 'America/New_York'],
    'changé entre les deux' => ['UTC', 'Europe/Paris'],
])->with(['à la main' => [false], 'programmée' => [true]]);

test('ancien jeton (heure écrite) déjà en file : accepté ; celui d\'un autre départ, refusé', function (string $fuseau) {
    DB::statement("SET TIME ZONE '{$fuseau}'");
    $this->travelTo(now()->startOfSecond());
    $ancien = $this->collecte->fromDateTime(now());
    $this->collecte->update(['status' => 'running', 'started_at' => now()]);
    $tache = static fn (string $jeton) => (new LaunchCampaignJob(test()->collecte->id))->pourEspace(test()->collecte->workspace_id)->auDepart($jeton);

    $tache($this->collecte->fromDateTime(now()->subMinutes(7)))->handle();
    expect(rdcEnAttente(LaunchZoneScrapingJob::class))->toBe(0);
    $tache($ancien)->handle();
    expect(rdcEnAttente(LaunchZoneScrapingJob::class))->toBe(3);

    $zone = (new LaunchZoneScrapingJob($this->collecte->workspace_id, '38', null, null, 10, $this->collecte->id))->auDepart($ancien);
    $zone->handle($this->insee, Mockery::mock(FranceTravailDiscoveryClient::class));
    expect($this->collectees)->toBe(['38']);
})->with(['Europe/Paris', 'UTC', 'America/New_York']);
