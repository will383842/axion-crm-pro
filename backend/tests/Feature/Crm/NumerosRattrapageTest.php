<?php

/**
 * Oppositions générales reçues du site : la preuve que la tâche des numéros est allée au bout, et la reprise quotidienne de celles qui n'en ont pas.
 * Par la vraie route et la vraie commande, sous le rôle applicatif (RLS). Données fictives.
 */

use App\Crm\Identite\CleDePersonne;
use App\Jobs\FermerNumerosJob;
use App\Models\Workspace;
use App\Services\Rgpd\GdprErasureService;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\BancMicroCrm as B;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const NRT_IDA = 'ida@example.test';
const NRT_MOBILE = '+33700000010';
const NRT_COMMANDE = 'crm:oppositions:reprendre-numeros';
// Valeur de banc tirée au hasard à chaque lancement : aucune valeur fixe dans le dépôt.
define('NRT_SECRET', 'nrt-' . bin2hex(random_bytes(24)));

beforeEach(function (): void {
    B::ouvrir();
    Http::fake(['*' => Http::response(['ok' => true])]);
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->ws = (string) Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'axion-ia', 'name' => 'WS', 'settings' => []])->id;
    config(['crm.ingest.business_workspace' => 'axion-ia', 'crm.ingest.enabled' => true, 'crm.ingest.personnes_enabled' => true, 'crm.ingest.hmac_secret' => NRT_SECRET]);
    $this->contact = B::contact($this->ws, B::fiche($this->ws), ['first_name' => 'Ida', 'email' => NRT_IDA, 'phone' => NRT_MOBILE, 'person_key' => CleDePersonne::pour(NRT_IDA)]);
});

/** @param  array<string, mixed>  $plus */
function nrtSite(string $type = 'newsletter_optout', string $sujet = 'site:email_opposition:', array $plus = [], string $adresse = NRT_IDA): void
{
    $corps = json_encode($plus + ['schema_version' => 2, 'event_id' => (string) Str::uuid(), 'event_type' => $type, 'occurred_at' => now()->toIso8601ZuluString(),
        'subject_ref' => $sujet . Str::uuid(), 'person' => ['person_key' => CleDePersonne::pour($adresse), 'email' => $adresse]], JSON_THROW_ON_ERROR);
    $h = (string) time();
    test()->travelBack();
    B::sousRls(fn () => test()->call('POST', '/api/internal/site-sync', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_SITE_TIMESTAMP' => $h,
        'HTTP_X_SITE_SIGNATURE' => hash_hmac('sha256', $h . '.' . $corps, NRT_SECRET)], $corps))->assertSuccessful();
}

/** La file accepte la tâche, puis la perd. @param  array<string, mixed>  $plus */
function nrtPerdue(string $type = 'newsletter_optout', string $sujet = 'site:email_opposition:', array $plus = [], string $adresse = NRT_IDA): void
{
    config(['queue.default' => 'null', 'queue.connections.null' => ['driver' => 'null']]);
    nrtSite($type, $sujet, $plus, $adresse);
    config(['queue.default' => 'sync']);
    expect(nrtFerme())->toBeFalse();
}

function nrtFerme(): bool
{
    return DB::table('opt_out')->where('scope', 'business')->where('phone', NRT_MOBILE)->exists();
}

/** @param  array<string, mixed>  $options @return array{int, string} */
function nrtReprendre(array $options = [], int $heures = 3): array
{
    test()->travel($heures)->hours();
    $code = B::sousRls(fn (): int => Artisan::call(NRT_COMMANDE, $options));
    test()->travelBack();
    $sortie = Artisan::output();
    expect($sortie)->not->toContain(NRT_IDA)->not->toContain(substr(NRT_MOBILE, 3));

    return [$code, $sortie];
}

test('tâche perdue par la file : la reprise du lendemain ferme les numéros, une seule fois', function (string $type, string $sujet, array $plus) {
    nrtPerdue($type, $sujet, $plus);
    expect(nrtReprendre()[0])->toBe(0)->and(nrtFerme())->toBeTrue();
    Queue::fake();
    nrtReprendre();
    Queue::assertNothingPushed();
})->with([
    'désinscription générale' => ['newsletter_optout', 'site:email_opposition:', []],
    'opposition' => ['opt_out', 'site:email_opposition:', []],
    'accords portés par un autre message' => ['lead_magnet_requested', 'site:guide_request:', ['opposition' => ['actif' => true, 'date' => '2026-12-01T10:00:00Z']]],
]);

test('tâche allée au bout : la preuve est écrite, sans adresse ni numéro de plus, et rien n’est repris', function () {
    nrtSite();
    $activite = DB::table('activities')->first();
    $trace = array_intersect_key(json_decode($activite->payload, true), ['numeros' => 1, 'numeros_le' => 1]);
    expect(nrtFerme())->toBeTrue()->and($trace['numeros'])->toBe('traites')->and($trace['numeros_le'])->toBe(now()->toDateString());
    Queue::fake();
    expect(nrtReprendre()[0])->toBe(0);
    Queue::assertNothingPushed();
});

test('jamais repris : désabonnement de la lettre, vivier, lettre du réseau, opposition trop récente ou trop ancienne', function (string $type, string $sujet, array $plus, int $heures) {
    nrtPerdue($type, $sujet, $plus);
    Queue::fake();
    nrtReprendre(heures: $heures);
    Queue::assertNothingPushed();
})->with([
    'lettre' => ['newsletter_optout', 'site:newsletter_subscriber:', [], 3],
    'vivier' => ['opt_out', 'site:job_application:', ['payload' => ['scope' => 'vivier']], 3],
    'réseau' => ['opt_out', 'site:apporteur:', ['payload' => ['scope' => 'reseau']], 3],
    'la tâche a encore ses essais à faire' => ['opt_out', 'site:email_opposition:', [], 1],
    'hors des derniers jours' => ['opt_out', 'site:email_opposition:', [], 24 * 9],
]);

test('l’adresse n’est plus opposée : rien n’est repris, et c’est compté', function () {
    nrtPerdue();
    DB::table('opt_out')->where('scope', 'business')->update(['scope' => 'lettre']);
    [$code, $sortie] = nrtReprendre();
    expect($code)->toBe(0)->and($sortie)->toContain('1 plus opposée')->and(nrtFerme())->toBeFalse();
});

test('reçue avant cette trace, ou adresse retrouvée par la seule clé de la personne : reprise aussi', function (bool $ancienne) {
    nrtPerdue();
    DB::update('UPDATE activities SET payload = payload - ?::text', [$ancienne ? 'numeros' : 'pending_match']);
    nrtReprendre();
    expect(nrtFerme())->toBeTrue();
})->with([true, false]);

test('adresse introuvable : la commande échoue et le dit, sans arrêter les autres', function () {
    nrtPerdue(adresse: 'inconnue@example.test');
    DB::update("UPDATE activities SET payload = payload - 'pending_match'");
    nrtPerdue();
    [$code, $sortie] = nrtReprendre();
    expect($code)->toBe(1)->and($sortie)->toContain('1 sans adresse')->and(nrtFerme())->toBeTrue();
});

test('à blanc : compte sans rien lancer ; borné : le reste est dit et attend le lendemain', function () {
    nrtPerdue();
    nrtPerdue();
    Queue::fake();
    expect(nrtReprendre(['--a-blanc' => true])[1])->toContain('2 à reprendre');
    Queue::assertNothingPushed();
    expect(nrtReprendre(['--limite' => 1])[1])->toContain('1 reprise')->toContain('limite atteinte');
    Queue::assertPushed(FermerNumerosJob::class, 1);
});

test('clé d’empreinte absente : la commande échoue sans rien lancer', function () {
    nrtPerdue();
    config(['crm.provenance_tiers.cle_empreinte_telephone' => '']);
    Queue::fake();
    expect(nrtReprendre()[0])->toBe(1);
    Queue::assertNothingPushed();
});

test('une erreur de la base pendant la tâche, interblocage compris, est relancée sans adresse ni numéro ; rien n’est prouvé', function (Closure $panne) {
    nrtPerdue();
    $this->mock(GdprErasureService::class)->shouldReceive('opposerDepuisLeSite')->andThrow($panne());
    $tache = (new FermerNumerosJob(NRT_IDA))->pourEspace($this->ws)->pourTrace((int) DB::table('activities')->value('id'));
    $recue = null;
    try {
        app()->call([$tache, 'handle']);
    } catch (Throwable $e) {
        $recue = $e;
    }
    expect($recue)->not->toBeNull()->and((string) $recue)->not->toContain(NRT_IDA)->not->toContain(substr(NRT_MOBILE, 3))->and($recue->getPrevious())->toBeNull()
        ->and((string) $recue->sqlstate)->toBe('40P01')
        ->and(DB::table('activities')->value('payload'))->not->toContain('traites');
})->with([
    'QueryException' => [fn () => nrtErreurSql()],
    'DeadlockException' => [fn () => new DeadlockException(nrtErreurSql()->getMessage(), 0, nrtErreurSql())],
]);

function nrtErreurSql(): QueryException
{
    $cause = new PDOException('deadlock detected');
    (new ReflectionProperty(Exception::class, 'code'))->setValue($cause, '40P01');

    return new QueryException('pgsql', 'select ?, ?', [NRT_IDA, NRT_MOBILE], $cause);
}

test('alerte : dit qu’il y a une ou plusieurs tâches, donne le repère de la tâche, jamais l’empreinte de l’adresse', function () {
    Log::spy();
    (new FermerNumerosJob(NRT_IDA))->pourEspace($this->ws)->pourTrace(12)->failed(new RuntimeException(NRT_IDA));
    Log::shouldHaveReceived('critical')->withArgs(function (string $m, array $c): bool {
        $tout = $m . json_encode($c, JSON_UNESCAPED_UNICODE);

        return str_contains($tout, 'Une ou plusieurs tâches') && $c['activite'] === 12 && array_key_exists('tache', $c)
            && ! str_contains($tout, NRT_IDA) && ! str_contains($tout, substr(hash('sha256', NRT_IDA), 0, 12));
    })->once();
});
