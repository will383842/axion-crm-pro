<?php

/**
 * Le journal technique ne reçoit jamais le message brut d'une exception : une erreur SQL y recopie sa requête et ses valeurs (adresse,
 * numéro), et un refus de contrat y recopie ce que l'émetteur a envoyé. La classe, le code et l'endroit du code suffisent à chercher.
 */

use App\Envoi\Imap\AdresseParEmpreinteCrm;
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

/** Le propriétaire de l'espace fictif. */
function jsmCompte(): User
{
    test()->seed(PermissionsAndRolesSeeder::class);
    $ws = (string) DB::table('workspaces')->where('slug', 'zz-jsm')->value('id');
    $compte = User::create(['id' => (string) Str::uuid(), 'email' => 'zz.jsm.compte@example.invalid', 'name' => 'ZZ', 'password_hash' => 'x', 'current_workspace_id' => $ws, 'first_login_completed_at' => now()]);
    setPermissionsTeamId($ws);
    $compte->assignRole('owner');

    return $compte;
}

test('écran en panne : le journal ne recopie ni la valeur cherchée, ni un paramètre libre de l adresse', function (string $sql, string $route, string $titre) {
    $compte = jsmCompte();
    DB::statement($sql);

    $r = $this->actingAs($compte)->getJson($route . urlencode(JSM_ADRESSE))->assertOk();

    expect($r->getContent())->toContain('"degraded":true')
        ->and(implode("\n", $this->journal))->toContain($titre)->toContain('42703')->not->toContain(JSM_ADRESSE);
})->with([
    'contacts' => ['ALTER TABLE contacts RENAME COLUMN last_name TO zz_nom', '/api/v1/contacts?filter[last_name]=', 'contacts.index failed'],
    'couverture' => ['ALTER MATERIALIZED VIEW coverage_matrix_cells RENAME COLUMN company_count TO zz_compte', '/api/v1/coverage?level=', 'coverage.index failed'],
]);

test('exception enveloppée : la classe et le code de chaque cause, le chemin des appels de l application, jamais un message', function () {
    DB::statement('ALTER TABLE contacts RENAME COLUMN email TO zz_email');
    try {
        try {
            AdresseParEmpreinteCrm::trouver((string) Str::uuid(), JSM_ADRESSE);
        } catch (QueryException $e) {
            throw new RuntimeException('Panne pour ' . JSM_ADRESSE, 7, $e);
        }
    } catch (RuntimeException $e) {
        $trace = TracePanne::de($e);
    }

    expect($trace['causes'])->toBe(['Illuminate\Database\QueryException (42703)', 'PDOException (42703)'])
        ->and($trace['appels'])->toHaveCount(2)->each->toMatch('#^app/Envoi/Imap/AdresseParEmpreinteCrm\.php:\d+$#')
        ->and(json_encode($trace))->not->toContain(JSM_ADRESSE)->not->toContain(base_path())
        ->and(TracePanne::de(new RuntimeException('x')))->toMatchArray(['causes' => [], 'appels' => []]);
});

/** Une exception au code libre : `getCode()` rend ce que la classe y a mis. */
class JsmCodeLibre extends RuntimeException
{
    public function __construct(mixed $code, ?Throwable $cause = null)
    {
        parent::__construct('Panne pour ' . JSM_ADRESSE, 0, $cause);
        $this->code = $code;
    }
}

test('le code : entier ou court, sinon rien ; un tableau ne fait pas lever le repère', function (mixed $code, string $garde) {
    $e = new JsmCodeLibre($code);
    expect(TracePanne::de($e)['code'])->toBe($garde)->and(TracePanne::de(new RuntimeException('x', 0, $e))['causes'])->toBe([JsmCodeLibre::class . " ({$garde})"]);
    // La base : la même valeur, sur une exception de PDO.
    $pdo = new class($code) extends PDOException
    {
        public function __construct(mixed $code)
        {
            parent::__construct('x');
            $this->code = $code;
        }
    };
    expect(TracePanne::de($pdo)['code'])->toBe($garde);
})->with([
    'entier' => [1234567890, '1234567890'], 'négatif' => [-1, '-1'], 'code de la base' => ['23505', '23505'], 'court' => ['HY000', 'HY000'], 'texte libre' => [JSM_ADRESSE, ''], 'trop long' => ['ABCDEFGHI', ''],
    'numéro en texte' => ['0199000071', ''], 'saut de ligne' => ["HY000\n", ''], 'tableau' => [[JSM_ADRESSE], ''], 'rien' => [null, ''],
]);

test('classe anonyme : son nom s arrête avant le chemin du fichier, comme cause aussi', function () {
    $e = new class('x') extends RuntimeException {};
    expect($e::class)->toContain(base_path()); // témoin : le nom brut porte le chemin
    $trace = TracePanne::de(new RuntimeException('x', 0, $e));
    expect(TracePanne::de($e)['exception'])->toBe('RuntimeException@anonymous')->and($trace['causes'])->toBe(['RuntimeException@anonymous (0)'])
        ->and(json_encode([$trace, TracePanne::de($e)]))->not->toContain('\\u0000')->not->toContain(trim(json_encode(base_path()), '"'));
});

test('causes et appels bornés à 5 : les causes les plus profondes, les appels les plus proches de la panne', function () {
    $origine = new RuntimeException('x', 1);
    (new ReflectionProperty(Exception::class, 'trace'))->setValue($origine, array_map(static fn (int $n): array => ['file' => app_path('Zz.php'), 'line' => $n, 'function' => 'zz', 'args' => [JSM_ADRESSE]], range(1, 8)));
    $e = array_reduce(range(2, 9), static fn (Throwable $cause, int $n): RuntimeException => new RuntimeException('x', $n, $cause), $origine);
    $trace = TracePanne::de($e);
    expect($trace['causes'])->toBe(array_map(static fn (int $n): string => "RuntimeException ({$n})", [5, 4, 3, 2, 1]))
        ->and($trace['appels'])->toBe(array_map(static fn (int $n): string => "app/Zz.php:{$n}", range(1, 5)));
});

/** Contrôleurs qui remettent encore une exception entière au gestionnaire (`report`), sans journalisation à eux : liste à vider, jamais à allonger. */
const JSM_REPORT_RESTANTS = ['CollecteGithubController' => 1, 'EnvoiOppositionExportController' => 1, 'EnvoiOppositionManuelleController' => 2, 'ObservabilityController' => 1,
    'OriginesController' => 1, 'PasswordChangeController' => 1, 'ProspectionLinkedInController' => 1];

/** Un refus de contrat : son message est RENDU à l'émetteur, jamais journalisé (tenu par le test « charge refusée »). */
const JSM_MESSAGE_RENDU = ['ScraperResultController' => 1, 'SiteSyncController' => 1];

/**
 * Ce qui, dans un `catch` qui journalise, peut faire sortir le message : `getMessage()`, une trace en texte, ou l'exception elle-même donnée à
 * autre chose qu'une fonction qui n'en garde que la classe et le code. Hors d'un `catch` : `getMessage()` dans l'appel qui journalise.
 *
 * @return array{fuites: int, report: int}
 */
function jsmFuites(string $source): array
{
    // Le code seul : un commentaire peut parler de `report($e)`.
    $source = implode('', array_map(static fn (PhpToken $t): string => $t->is([T_COMMENT, T_DOC_COMMENT]) ? '' : $t->text, PhpToken::tokenize($source)));
    $journal = '(?:\bLog::\w+|\blogger|\berror_log|::journaliser)\s*\(';
    $message = '->\s*(?:getMessage|getTraceAsString|__toString)\s*\(';
    $fuites = 0;
    preg_match_all('/\bcatch\s*\([^)$]*(\$\w+)\s*\)\s*(\{(?:[^{}]++|(?2))*\})/', $source, $blocs, PREG_SET_ORDER);
    foreach ($blocs as [$bloc, $e, $corps]) {
        $source = str_replace($bloc, '', $source);
        if (preg_match("/{$journal}/", $corps) !== 1) {
            continue;
        }
        $v = preg_quote($e, '/') . '\b';
        $sur = preg_replace(["/(?:TracePanne::de|CodeErreurSql::de|::estDepassement|self::contexteErreur|self::panneSansSql|\breport)\(\s*{$v}\s*\)|\bthrow {$v}/", "/(::journaliser\(\s*'[^']*',\s*){$v}/"], ['', '$1'], $corps);
        $fuites += preg_match_all("/{$message}/", $corps) + preg_match_all("/{$v}(?!\s*(?:->|::|instanceof\b))/", (string) $sur);
    }
    preg_match_all("/{$journal}(?:[^()]++|(\((?:[^()]++|(?1))*\)))*\)/", $source, $appels);

    return ['fuites' => $fuites + preg_match_all("/{$message}/", implode('', $appels[0])), 'report' => preg_match_all('/(?<![\w>:])report\s*\(\s*\$/', implode('', array_column($blocs, 0)) . $source)];
}

test('garde : aucun contrôleur ne journalise un message brut, ni ne remet l erreur entière au gestionnaire, qui l écrirait', function () {
    $rendus = $signales = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path('Http/Controllers'), FilesystemIterator::SKIP_DOTS)) as $fichier) {
        ['fuites' => $f, 'report' => $r] = jsmFuites((string) file_get_contents((string) $fichier));
        $rendus += $f > 0 ? [basename((string) $fichier, '.php') => $f] : [];
        $signales += $r > 0 ? [basename((string) $fichier, '.php') => $r] : [];
    }
    ksort($rendus);
    ksort($signales);

    expect($rendus)->toBe(JSM_MESSAGE_RENDU)->and($signales)->toBe(JSM_REPORT_RESTANTS);
});

test('la garde voit chaque façon d écrire le message, et laisse passer les façons sûres', function (string $corps, int $fuites) {
    expect(jsmFuites("<?php try { f(); } catch (\\Throwable \$e) { {$corps} }")['fuites'])->toBe($fuites);
})->with([
    'message' => ["Log::error('x', ['exception' => \$e->getMessage()]);", 1],
    'exception entière' => ["Log::error('x', ['exception' => \$e]);", 1],
    'canal' => ["Log::channel('crm')->error('x', ['m' => \$e->getMessage()]);", 1],
    'variable' => ["\$m = \$e->getMessage(); if (\$m) { Log::error('x', ['m' => \$m]); }", 1],
    'logger()' => ["logger()->error('x', ['m' => \$e->getMessage()]);", 1],
    'texte' => ['Log::error("x {$e}");', 1],
    'sûr : filtre' => ["PanneSansCoordonnee::journaliser('x', \$e, ['id' => 1]); throw \$e;", 0],
    'sûr : classe et code' => ["Log::error('x', ['c' => \$e::class, 'n' => \$e->getCode()] + TracePanne::de(\$e));", 0],
    'sans journal' => ['return $e->getMessage();', 0],
]);
