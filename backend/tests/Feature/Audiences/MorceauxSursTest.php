<?php

use App\Jobs\RefreshAudienceChunkJob;
use App\Models\AudienceMember;
use App\Models\EmailAudience;
use App\Models\User;
use App\Services\Audiences\AudienceBuilderService;
use App\Services\Audiences\CalculNonLance;
use App\Services\Audiences\SuiviCalcul;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Bus\Batch;
use Illuminate\Bus\BatchRepository;
use Illuminate\Bus\DatabaseBatchRepository;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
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

/** Les lignes lues ou écartées par ce plan, boucles comprises. @param  array<string, mixed>  $noeud */
function msLues(array $noeud): float
{
    return ($noeud['Actual Rows'] + ($noeud['Rows Removed by Filter'] ?? 0) + ($noeud['Rows Removed by Join Filter'] ?? 0)) * $noeud['Actual Loops']
        + array_sum(array_map(msLues(...), $noeud['Plans'] ?? []));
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

test('dix tâches à la fois : aucune lecture d\'un morceau ne se découpe en processus, et le réglage est rendu', function () {
    [$a] = msCalculer();
    $avant = DB::scalar('SHOW max_parallel_workers_per_gather');
    $vus = [];
    $ecoute = true;
    DB::listen(function (QueryExecuted $r) use (&$vus, &$ecoute): void {
        if ($ecoute && preg_match('/^select .* from "(companies|contacts)"/s', $r->sql, $table) === 1) {
            $vus[$table[1]][] = DB::scalar('SHOW max_parallel_workers_per_gather');
        }
    });
    msJouer($a);
    $ecoute = false;

    expect($avant)->not->toBe('0')
        ->and(array_map(array_unique(...), $vus))->toEqual(['companies' => ['0'], 'contacts' => ['0']])
        ->and(DB::scalar('SHOW max_parallel_workers_per_gather'))->toBe($avant)
        ->and($a->tries)->toBe(count($a->backoff) + 1);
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

test('contrôle final : une fiche à deux contacts les garde tous les deux, sans ligne en trop ; une fiche absente est ajoutée même si un autre segment l\'a', function () {
    [$double, $absente] = $this->fiches;
    $contacts = array_map(fn (int $i): int => (int) DB::table('contacts')->insertGetId(['workspace_id' => $this->ws, 'company_id' => $double, 'last_name' => "Nom{$i}",
        'email' => "nom{$i}@societe.example.test", 'email_status' => 'valid']), [1, 2]);
    $autre = EmailAudience::create(['workspace_id' => $this->ws, 'name' => 'ZZ autre', 'criteria' => []]);
    $taches = msCalculer();
    msJouer(...array_slice($taches, 0, 3));
    DB::table('audience_members')->insert(['audience_id' => $this->segment->id, 'company_id' => $double, 'workspace_id' => $this->ws]);
    AudienceMember::where('company_id', $absente)->update(['audience_id' => $autre->id]);
    msJouer($taches[3]);

    msComplet([$double, ...$this->fiches]);
    expect(AudienceMember::where('company_id', $double)->orderBy('contact_id')->pluck('contact_id')->all())->toBe($contacts);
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

test('morceaux de plusieurs fiches : chacun commence à la première fiche de son rang', function () {
    config(['crm.audiences.taille_lot' => 2]);
    $cinquieme = msFiche();

    expect(array_map(fn ($t): array => [$t->debut, $t->fin], msCalculer()))
        ->toBe([[0, $this->fiches[2]], [$this->fiches[2], $cinquieme], [$cinquieme, null]]);
});

test('clôture d\'un segment inconnu des statistiques : chaque ligne lue un petit nombre de fois, jamais tout le segment par fiche', function (bool $analysee) {
    $n = 2000;
    DB::statement("INSERT INTO companies (workspace_id, siren, denomination, region_code, discovery_source)
        SELECT ?, '97' || lpad(g::text, 7, '0'), 'Société fictive', '84', 'insee' FROM generate_series(1, {$n}) g", [$this->ws]);
    $membres = 'INSERT INTO audience_members (audience_id, company_id, workspace_id) SELECT ?, id, workspace_id FROM companies WHERE workspace_id = ?';
    if ($analysee) {   // d'autres segments déjà là, connus ; celui-ci, neuf, ne l'est pas
        foreach (range(1, 3) as $i) {
            DB::statement($membres, [EmailAudience::create(['workspace_id' => $this->ws, 'name' => "ZZ {$i}", 'criteria' => []])->id, $this->ws]);
        }
        DB::statement('ANALYZE audience_members');
    } else {
        DB::statement("DELETE FROM pg_statistic WHERE starelid = 'audience_members'::regclass");
        DB::statement("UPDATE pg_class SET reltuples = -1, relpages = 0 WHERE oid = 'audience_members'::regclass");
    }
    config(['crm.audiences.taille_lot' => 100000]);
    [$tache] = msCalculer();
    $tache->handle(app(AudienceBuilderService::class));
    $requetes = [];
    DB::listen(function (QueryExecuted $q) use (&$requetes): void {
        if (preg_match('/^(select|delete)\b.*audience_members/is', $q->sql) === 1) {
            $requetes[] = $q;
        }
    });
    $tache->batch()->recordSuccessfulJob((string) Str::uuid());
    $pire = max(array_map(fn (QueryExecuted $q): float => msLues(json_decode((string) DB::selectOne('EXPLAIN (ANALYZE, FORMAT JSON) ' . $q->sql, $q->bindings)->{'QUERY PLAN'}, true)[0]['Plan']), $requetes));

    expect(count($requetes))->toBeGreaterThanOrEqual(3)->and($pire)->toBeLessThan(20.0 * $n)
        ->and($this->segment->fresh()->member_count)->toBe($n + 4);
})->with(['autres segments analysés' => [true], 'table jamais analysée' => [false]]);

test('clôture trop longue : elle s\'arrête, le segment reste sans date et le dit aussitôt, un nouveau clic repart', function () {
    config(['crm.audiences.delai_cloture_ms' => 100]);
    $taches = msCalculer();
    DB::unprepared("CREATE FUNCTION zz_lent() RETURNS trigger LANGUAGE plpgsql AS 'BEGIN PERFORM pg_sleep(2); RETURN NEW; END';
        CREATE TRIGGER zz_lent BEFORE UPDATE ON email_audiences FOR EACH ROW EXECUTE FUNCTION zz_lent()");
    msJouer(...$taches);

    expect($this->segment->fresh()->refreshed_at)->toBeNull()
        ->and(SuiviCalcul::incomplets($this->ws, [(int) $this->segment->id]))->toBe([(int) $this->segment->id => SuiviCalcul::COUPE]);
    DB::unprepared('DROP TRIGGER zz_lent ON email_audiences');
    msJouer(...msCalculer());
    msComplet($this->fiches);
});

/** Un worker tué pendant la fin du lot : Laravel a noté le lot fini, sa fin n'a rien écrit et n'a rien rattrapé. */
function msMortALaCloture(Closure $dernierGeste): void
{
    app()->bind(AudienceBuilderService::class, fn () => new class extends AudienceBuilderService
    {
        public function cloturer(Batch $batch, int $audienceId, string $espace, string $empreinte): void {}
    });
    $dernierGeste();
    app()->offsetUnset(AudienceBuilderService::class);
}

test('worker tué pendant la clôture : segment sans date, dit incomplet deux minutes après au plus, puis repris par le rattrapage', function (bool $echec) {
    $this->segment->update(['is_active' => true, 'auto_refresh' => true]);
    $taches = msCalculer();
    msJouer(...array_slice($taches, 0, 3));
    msMortALaCloture(fn () => $echec
        ? $taches[3]->batch()->recordFailedJob((string) Str::uuid(), new RuntimeException('Panne fictive'))
        : msJouer($taches[3]));
    msJouer($taches[3]);   // la file redonne la tâche du worker tué : la fin du lot n'est pas rappelée pour autant

    $this->travel(3)->minutes();
    expect($this->segment->fresh()->refreshed_at)->toBeNull()
        ->and(SuiviCalcul::incomplets($this->ws, [(int) $this->segment->id]))->toBe([(int) $this->segment->id => SuiviCalcul::COUPE]);

    Artisan::call('audiences:full-refresh', ['--non-rafraichis-depuis' => 20]);
    expect(msDernieres()[0]->batchId)->not->toBe($taches[0]->batchId);
    msJouer(...msDernieres());
    msComplet($this->fiches);
})->with(['lot réussi' => [false], 'un morceau en échec' => [true]]);

test('retour arrière : la fin d\'un lot lancé par une autre version n\'existe pas ici ; le segment reste sans date et recliquer le complète', function () {
    $id = (int) $this->segment->id;
    $tache = new RefreshAudienceChunkJob($id, empreinte: AudienceBuilderService::empreinte($this->segment->fresh()));
    Bus::batch([$tache])->name("audience-refresh-{$id}")->allowFailures()
        ->finally(static fn (Batch $lot) => app(AudienceBuilderService::class)->{'finDUneAutreVersion'}($lot))->dispatch();
    msJouer(...msDernieres());
    expect($this->segment->fresh()->refreshed_at)->toBeNull();

    msJouer(...msCalculer());
    msComplet($this->fiches);
});

test('double clic sur un grand segment : chaque fiche comptée une fois, même si les tâches du premier clic passent pendant et après le second', function () {
    $premier = msCalculer();
    msJouer($premier[0]);
    $second = msCalculer();
    msJouer($premier[1], $second[0], $second[1], $premier[2], $second[2]);
    expect(msMembres())->toBe(array_slice($this->fiches, 0, 3));   // avant tout contrôle final

    msJouer($second[3], $premier[3]);
    msComplet($this->fiches);
});

/** Une personne qui peut lancer un calcul, et une file en panne. */
function msFileEnPanne(): User
{
    test()->seed(PermissionsAndRolesSeeder::class);
    $u = User::create(['id' => (string) Str::uuid(), 'email' => 'zz-ms@example.invalid', 'name' => 'ZZ op', 'password_hash' => 'x', 'current_workspace_id' => test()->ws, 'first_login_completed_at' => now()]);
    setPermissionsTeamId(test()->ws);
    $u->assignRole('operator');
    Queue::shouldReceive('connection')->andThrow(new RuntimeException('Connection refused'));
    app()->forgetInstance(BatchRepository::class);
    app()->forgetInstance(DatabaseBatchRepository::class);

    return $u;
}

test('file injoignable juste après le vidage : dit à la personne, segment sans date, aucun lot fantôme', function () {
    msJouer(...msCalculer());
    $this->actingAs(msFileEnPanne())->postJson("/api/v1/audiences/{$this->segment->id}/refresh", [], ['If-Match' => '*'])->assertStatus(503)
        ->assertJsonPath('message', 'Le calcul n’a pas pu démarrer. Le segment est vide pour l’instant, et aucune campagne ne l’utilisera tant qu’il n’est pas recalculé. Réessayez dans quelques minutes avec « Mettre à jour ».');
    expect($this->segment->fresh()->refreshed_at)->toBeNull()->and(msMembres())->toBe([])
        ->and(SuiviCalcul::incomplets($this->ws, [(int) $this->segment->id]))->toBe([(int) $this->segment->id => SuiviCalcul::COUPE]);
});

test('création d\'un segment, file injoignable : il est créé, sans date, et la réponse dit que le calcul n\'a pas démarré', function () {
    $this->actingAs(msFileEnPanne());
    $this->postJson('/api/v1/audiences', ['name' => 'ZZ neuf', 'criteria' => msRegion('84')])->assertCreated()->assertJsonPath('data.refreshed_at', null)
        ->assertJsonPath('avertissement', CalculNonLance::MESSAGE);

    config(['crm.audiences.seuil_lot' => 100]);   // petit segment : aucune file, aucun avertissement
    $this->postJson('/api/v1/audiences', ['name' => 'ZZ petit', 'criteria' => msRegion('84')])->assertCreated()->assertJsonMissingPath('avertissement')->assertJsonPath('data.member_count', 4);
});
