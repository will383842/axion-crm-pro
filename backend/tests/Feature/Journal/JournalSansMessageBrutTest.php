<?php

/**
 * Le journal technique ne reçoit jamais le message brut d'une exception : une erreur SQL y recopie sa requête et ses valeurs (adresse,
 * numéro), et un refus de contrat y recopie ce que l'émetteur a envoyé. La classe, le code et l'endroit du code suffisent à chercher.
 */

use App\Support\TracePanne;
use Database\Seeders\ScrapingSourcesSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const JSM_ADRESSE = 'zz.jsm@example.invalid';

beforeEach(function () {
    config([
        'crm.ingest.enabled' => true, 'crm.ingest.hmac_secret' => str_repeat('fictif-', 6), 'crm.scrape_funnel.enabled' => true,
        'services.worker_internal.hmac_secret' => str_repeat('fictif-', 6), 'crm.scrape_funnel.validate_mx' => false,
        'crm.ingest.business_workspace' => 'zz-jsm', 'crm.provenance_tiers.cle_empreinte_telephone' => str_repeat('cle-fictive-', 4),
    ]);
    DB::table('workspaces')->insert(['id' => (string) Str::uuid(), 'slug' => 'zz-jsm', 'name' => 'ZZ JSM', 'settings' => '{}', 'cost_cap_eur' => 100,
        'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    $this->seed(ScrapingSourcesSeeder::class);
    $this->journal = [];
    Log::listen(function ($e): void {
        $this->journal[] = json_encode([$e->message, $e->context], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    });
});

/** @param  array<string, mixed>  $charge */
function jsmPoster(string $route, array $charge): TestResponse
{
    $corps = json_encode($charge, JSON_THROW_ON_ERROR);
    $heure = (string) time();
    $secret = str_repeat('fictif-', 6);

    return test()->call('POST', $route, [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_SITE_TIMESTAMP' => $heure, 'HTTP_X_SITE_SIGNATURE' => hash_hmac('sha256', $heure . '.' . $corps, $secret),
        'HTTP_X_WORKER_SIGNATURE' => hash_hmac('sha256', $corps, $secret),
    ], $corps);
}

/** Une VRAIE erreur SQL, dont le message recopie l'adresse. */
function jsmPanne(): never
{
    DB::transaction(static fn () => DB::select('SELECT colonne_absente FROM users WHERE email = ?', [JSM_ADRESSE]));
    throw new LogicException('la requête aurait dû échouer');
}

function jsmEvenement(array $autres = []): array
{
    return $autres + ['schema_version' => 1, 'event_id' => (string) Str::uuid(), 'event_type' => 'form_submission', 'form_type' => 'audit',
        'occurred_at' => '2026-12-01T09:30:00+01:00', 'subject_ref' => 'site:submission:' . Str::uuid(),
        'person' => ['person_key' => hash('sha256', JSM_ADRESSE), 'email' => JSM_ADRESSE, 'first_name' => 'Zoé', 'last_name' => 'ZZ Jsm'],
        'company' => ['siren' => '900000101', 'name' => 'ZZ JSM SAS', 'postcode' => '38000', 'city' => 'Grenoble'],
        'consent' => ['version' => 'v1-2026-05-24', 'at' => '2026-12-01T09:29:00+01:00', 'text_ref' => 'unified-contact-form'], 'tags' => []];
}

test('erreur SQL pendant une réception : la classe, le code et l endroit, jamais les valeurs', function (string $route, array $charge, string $titre) {
    DB::statement('ALTER TABLE contacts ADD CONSTRAINT zz_jsm_refus CHECK (false) NOT VALID'); // annulé avec la transaction du cas

    jsmPoster($route, $charge)->assertStatus(500)->assertExactJson(['error' => 'ingest_failed']);

    expect(implode("\n", $this->journal))->toContain($titre)->toContain('QueryException')->toContain('23514')->toMatch('/"lieu":"[A-Za-z]+\.php:\d+"/')
        ->not->toContain(JSM_ADRESSE)->not->toContain('insert into');
})->with([
    'site' => ['/api/internal/site-sync', fn () => jsmEvenement(), 'site-sync en erreur'],
    'collecte' => ['/api/internal/scraper-result', fn () => ['schema_version' => 1, 'source' => 'mentions-legales',
        'run_id' => 'jsm-1', 'fetched_at' => '2026-12-01T11:00:00+01:00', 'status' => 'success', 'company' => ['siren' => '900000202', 'fields' => ['denomination' => 'ZZ JSM SARL']],
        'persons' => [['first_name' => 'Zoé', 'last_name' => 'ZZ Jsm', 'role' => 'gérant', 'email' => JSM_ADRESSE, 'kind' => 'person']],
        'evidence' => ['url' => 'https://zz-jsm.example.invalid/'], 'confidence' => 90], 'scraper-result en erreur'],
]);

test('charge refusée : l émetteur lit le motif en entier, le journal ne garde que son code', function (string $route, array $charge, string $code) {
    $reponse = jsmPoster($route, $charge)->assertStatus(422)->assertJsonPath('error', $code);

    expect($reponse->json('message'))->toContain(JSM_ADRESSE) // témoin : c'est bien ce message-là qui ne doit pas être journalisé
        ->and(implode("\n", $this->journal))->toContain('refusé')->toContain($code)->not->toContain(JSM_ADRESSE);
})->with([
    'site' => ['/api/internal/site-sync', fn () => jsmEvenement(['tags' => [JSM_ADRESSE]]), 'invalid_tag'],
    'collecte' => ['/api/internal/scraper-result', fn () => ['schema_version' => 1, JSM_ADRESSE => 'x'], 'unknown_field'],
]);

test('le repère : premier endroit de l application, code de la base même sous une autre exception', function () {
    try {
        JsmLecteur::lire();
    } catch (Throwable $e) {
        $trace = TracePanne::de($e);
    }

    expect($trace['exception'])->toBe(RuntimeException::class)->and($trace['code'])->toBe('42703')
        ->and($trace['lieu'])->toMatch('/^[A-Za-z]+\.php:\d+$/')
        ->and(json_encode($trace))->not->toContain(JSM_ADRESSE)
        ->and(TracePanne::de(new RuntimeException('x', 12)))->toMatchArray(['exception' => RuntimeException::class, 'code' => '12']);
});

final class JsmLecteur
{
    public static function lire(): void
    {
        try {
            jsmPanne();
        } catch (QueryException $e) {
            throw new RuntimeException('Panne pour ' . JSM_ADRESSE, 0, $e);
        }
    }
}

test('garde : aucun contrôleur ne journalise un message brut, sauf ceux qui signalent l erreur entière par `report`', function () {
    $fautifs = $signales = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path('Http/Controllers'), FilesystemIterator::SKIP_DOTS)) as $fichier) {
        $source = (string) file_get_contents((string) $fichier);
        // Un appel `Log::…(…);` complet, parenthèses équilibrées, et ce qui le suit.
        preg_match_all('/Log::\w+(\((?:[^()]++|(?1))*\));\s*(report\(\$)?/', $source, $appels, PREG_SET_ORDER);
        foreach ($appels as $appel) {
            if (str_contains($appel[1], 'getMessage()')) {
                isset($appel[2]) ? $signales[] = basename((string) $fichier) : $fautifs[] = basename((string) $fichier);
            }
        }
    }

    // Avec `report($e)`, Laravel écrit de toute façon le message : à traiter au gestionnaire d'exceptions, pas ici. La liste ne doit pas grandir.
    expect($fautifs)->toBe([])->and(count($signales))->toBeGreaterThan(0)->toBeLessThanOrEqual(25);
});
