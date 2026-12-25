<?php

/**
 * Le journal technique ne reçoit jamais le message brut d'une exception : une erreur SQL y recopie sa requête et ses valeurs (adresse,
 * numéro), et un refus de contrat y recopie ce que l'émetteur a envoyé. La classe, le code et l'endroit du code suffisent à chercher.
 */

use App\Models\User;
use App\Support\PanneSansCoordonnee;
use App\Support\TracePanne;
use Database\Seeders\PermissionsAndRolesSeeder;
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

test('écran en panne : la cause technique est au journal, une seule fois, sans la valeur cherchée', function () {
    Log::spy();
    try {
        jsmPanne();
    } catch (QueryException $e) {
        PanneSansCoordonnee::journaliser('contacts.index failed', $e, ['level' => 'zz']);
    }

    Log::shouldHaveReceived('error')->once()->withArgs(fn (string $titre, array $c): bool => $titre === 'contacts.index failed' && $c['level'] === 'zz'
        && $c['exception'] === QueryException::class && $c['code'] === '42703' && preg_match('/^[A-Za-z]+\.php:\d+$/', $c['lieu']) === 1 && ! str_contains(json_encode($c), JSM_ADRESSE));
});

test('écran Contacts en panne pendant une recherche : le journal ne recopie pas l adresse cherchée', function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    $ws = (string) DB::table('workspaces')->where('slug', 'zz-jsm')->value('id');
    $compte = User::create(['id' => (string) Str::uuid(), 'email' => 'zz.jsm.compte@example.invalid', 'name' => 'ZZ', 'password_hash' => 'x', 'current_workspace_id' => $ws, 'first_login_completed_at' => now()]);
    setPermissionsTeamId($ws);
    $compte->assignRole('owner');
    DB::statement('ALTER TABLE contacts RENAME COLUMN last_name TO zz_nom');

    $this->actingAs($compte)->getJson('/api/v1/contacts?filter[last_name]=' . urlencode(JSM_ADRESSE))->assertOk()->assertJsonPath('meta.degraded', true);

    expect(implode("\n", $this->journal))->toContain('contacts.index failed')->toContain('42703')->not->toContain(JSM_ADRESSE);
});

/** Contrôleurs qui remettent encore une exception entière au gestionnaire (`report`), sans journalisation à eux : liste à vider, jamais à allonger. */
const JSM_REPORT_RESTANTS = ['CollecteGithubController' => 1, 'EnvoiOppositionExportController' => 1, 'EnvoiOppositionManuelleController' => 2, 'ObservabilityController' => 1,
    'OriginesController' => 1, 'PasswordChangeController' => 1, 'ProspectionLinkedInController' => 1];

test('garde : aucun contrôleur ne journalise un message brut, ni ne remet l erreur entière au gestionnaire, qui l écrirait', function () {
    $fautifs = $signales = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path('Http/Controllers'), FilesystemIterator::SKIP_DOTS)) as $fichier) {
        // Le code seul : un commentaire peut parler de `report($e)`.
        $source = implode('', array_map(static fn (PhpToken $t): string => $t->is([T_COMMENT, T_DOC_COMMENT]) ? '' : $t->text, PhpToken::tokenize((string) file_get_contents((string) $fichier))));
        $nom = basename((string) $fichier, '.php');
        // Un appel `Log::…(…)` ou `journaliser(…)` complet, parenthèses équilibrées.
        preg_match_all('/(?:Log::\w+|::journaliser)(\((?:[^()]++|(?1))*\))/', $source, $appels);
        if (str_contains(implode('', $appels[1]), 'getMessage()')) {
            $fautifs[] = $nom;
        }
        if (($n = preg_match_all('/(?<![\w>:])report\s*\(\s*\$/', $source)) > 0) {
            $signales[$nom] = $n;
        }
    }
    ksort($signales);

    expect($fautifs)->toBe([])->and($signales)->toBe(JSM_REPORT_RESTANTS);
});
