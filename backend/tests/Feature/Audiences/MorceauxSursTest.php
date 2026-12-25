<?php

use App\Jobs\RefreshAudienceChunkJob;
use App\Models\AudienceMember;
use App\Models\EmailAudience;
use App\Models\User;
use App\Services\Audiences\AudienceBuilderService;
use App\Services\Audiences\SuiviCalcul;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Bus\Batch;
use Illuminate\Bus\BatchRepository;
use Illuminate\Bus\DatabaseBatchRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

/*
 * Un segment daté comme complet contient TOUTES ses fiches, une fois chacune. Un morceau par fiche ; le test joue les tâches une à une,
 * comme un worker : la tâche, puis son enregistrement par Laravel, qui appelle la fin du lot au dernier. Données fictives.
 */
uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    config(['crm.audiences.seuil_lot' => 1, 'crm.audiences.taille_lot' => 1]);
    Queue::fake();
    $this->ws = F::espace('zz-ms');
    $this->fiches = array_map(fn (): int => msFiche(), range(1, 4));
    $this->segment = EmailAudience::create(['workspace_id' => $this->ws, 'name' => 'ZZ morceaux', 'criteria' => msRegion('84')]);
});

function msFiche(string $region = '84'): int
{
    return (int) DB::table('companies')->insertGetId(['workspace_id' => test()->ws, 'siren' => F::siren(), 'denomination' => 'Société fictive', 'region_code' => $region, 'discovery_source' => 'insee']);
}

/** @return array<string, mixed> */
function msRegion(string $region): array
{
    return ['all' => [['field' => 'region_code', 'op' => 'eq', 'value' => $region]]];
}

/** @return list<RefreshAudienceChunkJob> les tâches du dernier calcul lancé */
function msCalculer(): array
{
    app(AudienceBuilderService::class)->refresh(test()->segment->fresh());

    return msDernieres();
}

/** @return list<RefreshAudienceChunkJob> */
function msDernieres(): array
{
    $toutes = Queue::pushed(RefreshAudienceChunkJob::class);

    return $toutes->where('batchId', $toutes->last()->batchId)->values()->all();
}

function msJouer(RefreshAudienceChunkJob ...$taches): void
{
    foreach ($taches as $tache) {
        $tache->handle(app(AudienceBuilderService::class));
        $tache->batch()?->recordSuccessfulJob((string) Str::uuid());
    }
}

/** @return list<int> les fiches membres, doublons compris */
function msMembres(): array
{
    return AudienceMember::where('audience_id', test()->segment->id)->orderBy('company_id')->pluck('company_id')->map(intval(...))->all();
}

/** Daté, et le compte affiché est le vrai. @param  list<int>  $fiches */
function msComplet(array $fiches): void
{
    $segment = test()->segment->fresh();
    expect(msMembres())->toBe($fiches)->and($segment->refreshed_at)->not->toBeNull()->and($segment->member_count)->toBe(count($fiches));
}

test('une fiche qui sort pendant le calcul n\'en fait sauter aucune autre', function () {
    [$a, $b, $c, $d] = msCalculer();
    msJouer($a);
    DB::table('companies')->where('id', $this->fiches[0])->update(['region_code' => '11']);
    msJouer($b, $c);
    $d->handle(app(AudienceBuilderService::class));

    // Avant la fin du lot : le découpage seul, sans le contrôle final.
    expect(msMembres())->toBe($this->fiches);
    msJouer($d);
    msComplet($this->fiches);
});

test('les fiches entrées pendant le calcul, dans une plage déjà lue ou après la dernière, sont dans le segment daté', function () {
    $dehors = $this->fiches[1];
    DB::table('companies')->where('id', $dehors)->update(['region_code' => '11']);
    $taches = msCalculer();
    msJouer(...array_slice($taches, 0, 2));
    DB::table('companies')->where('id', $dehors)->update(['region_code' => '84']);
    $nouvelle = msFiche();
    msJouer($taches[2]);

    msComplet([...$this->fiches, $nouvelle]);
});

test('morceau rejoué après un worker tué : ni double, ni segment daté sans le morceau qui restait', function () {
    [$a, $b, $c, $d] = msCalculer();
    $a->handle(app(AudienceBuilderService::class));   // tué après l'écriture, avant l'enregistrement
    msJouer($a, $b, $c);
    msJouer($c);                                      // tué après l'enregistrement : Laravel compte ce morceau deux fois et clôt le lot
    msComplet($this->fiches);

    msJouer($d);                                      // le vrai dernier morceau arrive après la date
    msComplet($this->fiches);
});

test('critères changés pendant le calcul : il est refait avec les nouveaux, jamais daté avec les anciens', function (int $jouees) {
    $autres = [msFiche('11'), msFiche('11')];
    $anciennes = msCalculer();
    msJouer(...array_slice($anciennes, 0, $jouees));
    if ($jouees === 3) {
        $anciennes[3]->handle(app(AudienceBuilderService::class));   // tout est lu, seule la fin du lot manque
    }
    $this->segment->fresh()->update(['criteria' => msRegion('11')]);
    $jouees === 3 ? $anciennes[3]->batch()->recordSuccessfulJob((string) Str::uuid()) : msJouer(...array_slice($anciennes, $jouees));

    expect($this->segment->fresh()->refreshed_at)->toBeNull()->and(msMembres())->toBe([])
        ->and(DB::table('job_batches')->count())->toBe(2);   // refait UNE fois, quel que soit le nombre de morceaux qui le voient
    msJouer(...msDernieres());
    msComplet($autres);
})->with(['vu par un morceau' => [1], 'vu à la fin du lot' => [3]]);

test('critères changés puis remis pendant le calcul : aucune fiche des critères de passage ; deux morceaux qui le voient ensemble refont une fois', function () {
    array_map(msFiche(...), ['11', '11']);   // dans la plage du dernier morceau
    $taches = msCalculer();
    $segment = $this->segment->fresh();
    $segment->update(['criteria' => msRegion('11')]);
    msJouer($taches[3]);
    expect(DB::table('job_batches')->count())->toBe(2);   // refait dès qu'un morceau le voit
    app(AudienceBuilderService::class)->refaire($segment, (string) $taches[3]->batchId);
    expect(DB::table('job_batches')->count())->toBe(2);

    $segment->update(['criteria' => msRegion('84')]);
    msJouer(...array_slice($taches, 0, 3), ...msDernieres());
    msJouer(...msDernieres());
    msComplet($this->fiches);
});

test('tâche d\'un lot retiré, la file ayant lâché en cours de route : elle n\'écrit rien', function () {
    [$orpheline] = msCalculer();
    DB::table('job_batches')->delete();
    $orpheline->handle(app(AudienceBuilderService::class));

    expect(msMembres())->toBe([]);
});

test('petit segment aux critères changés avant le vidage : calculé avec les nouveaux', function () {
    config(['crm.audiences.seuil_lot' => 100]);
    $charge = $this->segment->fresh();   // la commande de nuit charge tous les segments d'un coup
    $autre = msFiche('11');
    $this->segment->fresh()->update(['criteria' => msRegion('11')]);
    app(AudienceBuilderService::class)->refresh($charge);

    msComplet([$autre]);
});

test('lot lancé par l\'ancien code, dont la fin datait sans rien vérifier : neutralisé par « Mettre à jour », refait par sa première tâche', function (bool $clic) {
    $id = (int) $this->segment->id;
    $vieux = Bus::batch([new RefreshAudienceChunkJob($id)])->name("audience-refresh-{$id}")->allowFailures()
        ->finally(static function (Batch $lot) use ($id): void {
            DB::table('email_audiences')->where('id', $id)->update(['refreshed_at' => now()]);
        })->dispatch();
    $clic ? msCalculer() : msDernieres()[0]->handle(app(AudienceBuilderService::class));
    app(BatchRepository::class)->find($vieux->id)->recordSuccessfulJob((string) Str::uuid());

    expect($this->segment->fresh()->refreshed_at)->toBeNull()->and(msDernieres())->toHaveCount(4);
    msJouer(...msDernieres());
    msComplet($this->fiches);
})->with(['clic' => [true], 'sans clic' => [false]]);

test('file injoignable juste après le vidage : dit à la personne, segment sans date, aucun lot fantôme', function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    $u = User::create(['id' => (string) Str::uuid(), 'email' => 'zz-ms@example.invalid', 'name' => 'ZZ op', 'password_hash' => 'x', 'current_workspace_id' => $this->ws, 'first_login_completed_at' => now()]);
    setPermissionsTeamId($this->ws);
    $u->assignRole('operator');
    msJouer(...msCalculer());
    Queue::shouldReceive('connection')->andThrow(new RuntimeException('Connection refused'));
    app()->forgetInstance(BatchRepository::class);
    app()->forgetInstance(DatabaseBatchRepository::class);

    $this->actingAs($u)->postJson("/api/v1/audiences/{$this->segment->id}/refresh")->assertStatus(503)
        ->assertJsonPath('message', 'Le calcul n’a pas pu démarrer : la file des calculs ne répond pas. Le segment est vide pour l’instant, et aucune campagne ne l’utilisera tant qu’il n’est pas recalculé. Réessayez dans quelques minutes avec « Mettre à jour ».');
    expect($this->segment->fresh()->refreshed_at)->toBeNull()->and(msMembres())->toBe([])
        ->and(SuiviCalcul::incomplets($this->ws, [(int) $this->segment->id]))->toBe([(int) $this->segment->id => SuiviCalcul::COUPE]);
});
