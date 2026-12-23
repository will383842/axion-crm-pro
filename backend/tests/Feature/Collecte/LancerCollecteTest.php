<?php

use App\Crm\Collecte\LancementCollecte;
use App\Crm\Collecte\VueSystemes;
use App\Jobs\LancerCollecteJob;
use App\Models\User;
use App\Models\Workspace;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Process\ProcessResult;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
 * V3-12 — lancer une collecte du serveur depuis l'écran. Données inventées ; aucune commande réelle (Process simulé).
 */
uses(TestCase::class, RefreshDatabase::class);

const LANCER = '/api/v1/collecte/systemes/presse/lancer';

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-23 10:00:00', 'UTC'));
    $this->seed(PermissionsAndRolesSeeder::class);
    Cache::flush();
    DB::table('scraping_sources')->updateOrInsert(['slug' => 'presse-2026'], [
        'name' => 'Presse', 'kind' => 'import', 'enabled' => true, 'ttl_days' => 365,
    ]);
});

afterEach(fn () => Carbon::setTestNow());

/** @return array{0: User, 1: string} */
function compteLancement(string $role = 'admin'): array
{
    $espace = (string) Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'lan-' . Str::random(8), 'name' => 'Espace'])->id;
    $compte = User::create([
        'id' => (string) Str::uuid(), 'email' => 'lan-' . Str::random(6) . '@exemple.test', 'name' => 'Compte',
        'password_hash' => password_hash('MotDePasseDeTest2026!', PASSWORD_BCRYPT, ['cost' => 4]),
        'current_workspace_id' => $espace, 'first_login_completed_at' => now(),
    ]);
    setPermissionsTeamId($espace);
    $compte->assignRole($role);

    return [$compte, $espace];
}

function passagesEcran(string $espace): Collection
{
    return DB::table('collecte_passages')->where('workspace_id', $espace)->where('declencheur', 'ecran')->get();
}

function jouer(LancerCollecteJob $job): void
{
    app()->call([$job, 'handle']);
}

it('journalise qui et quand, puis met UN job en file', function () {
    Queue::fake();
    [$u, $e] = compteLancement();

    $this->actingAs($u)->postJson(LANCER, ['collecte' => 'arcom'])->assertStatus(202)->assertJsonPath('data.duree_max_s', 540);

    $p = passagesEcran($e)->sole();
    expect($p->systeme)->toBe('presse')->and($p->issue)->toBe('en_cours')->and($p->lance_par)->toBe((string) $u->id)
        ->and(json_decode($p->compteurs, true))->toBe(['duree_max_s' => 540]);
    Queue::assertPushed(LancerCollecteJob::class, 1);
});

it('double clic : un seul passage et un seul job ; un passage mort ne bloque pas pour toujours', function () {
    Queue::fake();
    [$u, $e] = compteLancement();

    $this->actingAs($u)->postJson(LANCER, ['collecte' => 'arcom'])->assertStatus(202);
    $this->actingAs($u)->postJson(LANCER, ['collecte' => 'cppap'])->assertStatus(409)->assertJsonPath('motif', 'deja_en_cours');
    expect(passagesEcran($e))->toHaveCount(1);
    Queue::assertPushed(LancerCollecteJob::class, 1);

    Carbon::setTestNow(now()->addSeconds(901));
    $this->actingAs($u)->postJson(LANCER, ['collecte' => 'arcom'])->assertStatus(202);
    expect(passagesEcran($e)->pluck('issue')->sort()->values()->all())->toBe(['echec', 'en_cours']);
});

it('liste blanche fermée : ni commande libre, ni autre système', function () {
    Queue::fake();
    [$u, $e] = compteLancement();

    $this->actingAs($u)->postJson(LANCER, ['collecte' => 'db:wipe'])->assertStatus(422);
    $this->actingAs($u)->postJson(LANCER, ['collecte' => ['arcom']])->assertStatus(422);
    $this->actingAs($u)->postJson('/api/v1/collecte/systemes/google_places/lancer', ['collecte' => 'arcom'])->assertStatus(422);
    $this->actingAs($u)->postJson('/api/v1/collecte/systemes/inconnu/lancer', ['collecte' => 'arcom'])->assertNotFound();
    expect(passagesEcran($e))->toHaveCount(0);
    Queue::assertNothingPushed();
});

it('aucune collecte de la liste ne relève d’un système fermé par drapeau (dépense, annuaires)', function () {
    foreach (LancementCollecte::LISTE as $entree) {
        expect(array_keys(VueSystemes::DRAPEAUX))->not->toContain($entree['systeme']);
    }
});

it('refuse sans le droit scraping.run', function () {
    Queue::fake();
    [$u] = compteLancement('viewer');
    $this->actingAs($u)->postJson(LANCER, ['collecte' => 'arcom'])->assertForbidden();
    Queue::assertNothingPushed();
});

it('interrupteur coupé : refus clair, et la liste le dit', function () {
    Queue::fake();
    [$u, $e] = compteLancement();
    DB::table('scraping_sources')->where('slug', 'presse-2026')->update(['enabled' => false]);

    $this->actingAs($u)->postJson(LANCER, ['collecte' => 'arcom'])->assertStatus(409)->assertJsonPath('motif', 'interrupteur_ferme');
    $this->actingAs($u)->getJson('/api/v1/collecte/systemes/presse/passages')->assertJsonPath('lancements.0.refus', 'interrupteur_ferme');
    expect(passagesEcran($e))->toHaveCount(0);
    Queue::assertNothingPushed();
});

it('le job lance la commande fixée, avec la durée maximale, et clôt le passage', function (int $code, string $issue, ?string $motif) {
    Queue::fake();
    Process::fake(['*' => Process::result(exitCode: $code)]);
    [$u, $e] = compteLancement();
    $this->actingAs($u)->postJson(LANCER, ['collecte' => 'cppap'])->assertStatus(202);

    jouer(Queue::pushed(LancerCollecteJob::class)->first());

    Process::assertRan(fn ($p) => array_slice($p->command, 2) === ['media:import-opendatasoft', 'cppap', '--workspace=' . $e] && $p->timeout === 540);
    $p = passagesEcran($e)->sole();
    expect($p->issue)->toBe($issue)->and($p->motif_arret)->toBe($motif)->and($p->fin_le)->not->toBeNull();
})->with([[0, 'reussi', null], [1, 'echec', 'code de sortie 1']]);

it('durée maximale dépassée : le passage le dit', function () {
    Queue::fake();
    $processus = new Symfony\Component\Process\Process(['php']);
    Process::fake(['*' => fn () => throw new ProcessTimedOutException(
        new Symfony\Component\Process\Exception\ProcessTimedOutException($processus, 1),
        new ProcessResult($processus),
    )]);
    [$u, $e] = compteLancement();
    $this->actingAs($u)->postJson(LANCER, ['collecte' => 'arcom'])->assertStatus(202);

    jouer(Queue::pushed(LancerCollecteJob::class)->first());

    expect(passagesEcran($e)->sole()->motif_arret)->toBe('duree_max_depassee');
});

it('interrupteur coupé après le clic : le job ne lance rien', function () {
    Queue::fake();
    Process::fake();
    [$u, $e] = compteLancement();
    $this->actingAs($u)->postJson(LANCER, ['collecte' => 'arcom'])->assertStatus(202);
    DB::table('scraping_sources')->where('slug', 'presse-2026')->update(['enabled' => false]);

    jouer(Queue::pushed(LancerCollecteJob::class)->first());

    Process::assertNothingRan();
    expect(passagesEcran($e)->sole()->motif_arret)->toBe('interrupteur_ferme');
});

it('un job mort (tué par la file) laisse un échec, pas un « en cours » éternel', function () {
    Queue::fake();
    [$u, $e] = compteLancement();
    $this->actingAs($u)->postJson(LANCER, ['collecte' => 'arcom'])->assertStatus(202);

    Queue::pushed(LancerCollecteJob::class)->first()->failed(new RuntimeException('tué'));

    expect(passagesEcran($e)->sole()->issue)->toBe('echec');
});
