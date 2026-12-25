<?php

/**
 * Le rapport global d'une panne non attrapée : classe, code, endroit, causes, requête sans ses valeurs, et ce qui tournait (route, commande,
 * tâche). Mesuré dans un VRAI fichier de journal, dans chaque contexte : web, API, commande, file, planificateur.
 */

use App\Exceptions\ErreurDeLaBase;
use App\Exceptions\Gestionnaire;
use App\Support\Pannes\HorizonPannesSobres;
use App\Support\Pannes\RapportPanne;
use App\Support\Pannes\TachesEchoueesSobres;
use App\Support\SentryFiltre;
use Illuminate\Bus\Queueable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Contracts\Redis\Factory;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\JobPayload;
use Sentry\Event as EvenementSentry;
use Sentry\ExceptionDataBag;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\ErrorHandler\Error\FatalError;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const RDP_SECRET = 'zz.faux-secret@example.invalid';

beforeEach(function () {
    $this->dossier = sys_get_temp_dir() . '/rdp-' . bin2hex(random_bytes(6));
    mkdir($this->dossier);
    config(['app.debug' => false, 'logging.default' => 'rdp', 'logging.channels.rdp' => ['driver' => 'single', 'path' => $this->dossier . '/journal.log', 'level' => 'debug']]);
    $this->argv = $_SERVER['argv'] ?? [];
});

afterEach(function () {
    $_SERVER['argv'] = $this->argv;
    array_map(unlink(...), glob($this->dossier . '/*') ?: []);
    rmdir($this->dossier);
});

/** Une VRAIE erreur SQL, dont le message et celui de sa cause recopient la valeur. */
function rdpPanne(): never
{
    DB::transaction(static fn () => DB::select('SELECT ?::int AS zz_colonne', [RDP_SECRET]));
    throw new LogicException('la requête aurait dû échouer');
}

function rdpJournal(): string
{
    return (string) @file_get_contents(test()->dossier . '/journal.log');
}

/** Une seule ligne d'erreur, qui permet de chercher, sans la valeur. */
function rdpVerifier(string ...$reperes): void
{
    expect(substr_count(rdpJournal(), '.ERROR:'))->toBe(1)
        ->and(rdpJournal())->toContain('QueryException', '22P02', 'PDOException (22P02)', 'SELECT ?::int AS zz_colonne', ...$reperes)->not->toContain(RDP_SECRET);
}

final class RdpTache implements ShouldQueue
{
    use InteractsWithQueue, Queueable;

    public function __construct(public bool $rattrapee = false) {}

    public function handle(): void
    {
        $this->rattrapee ? rescue(rdpPanne(...)) : rdpPanne();
    }
}

test('témoin : le message brut porte bien la valeur', fn () => expect(rdpPanne(...))->toThrow(QueryException::class, RDP_SECRET));

test('web et API : le journal garde la route, la réponse ne dit rien de la panne', function (string $chemin, string $modele) {
    Route::get($modele, rdpPanne(...))->name('zz.panne');

    $r = $this->get($chemin)->assertStatus(500);

    expect($r->getContent())->not->toContain(RDP_SECRET)->not->toContain('zz_colonne')->not->toContain('SQLSTATE');
    rdpVerifier('"route":"GET ' . $modele . '"');
    expect(rdpJournal())->not->toContain('valeur-du-chemin');
})->with(['web' => ['/zz-panne/valeur-du-chemin', 'zz-panne/{id}'], 'API' => ['/api/zz-panne/valeur-du-chemin', 'api/zz-panne/{id}']]);

test('commande : ni le journal ni l écran ne montrent la valeur ; le nom de la commande y est, pas ses arguments', function () {
    Artisan::command('zz:panne {adresse}', function (): void {
        rdpPanne();
    });
    $_SERVER['argv'] = ['artisan', 'zz:panne', RDP_SECRET];

    $code = app(Kernel::class)->handle(new ArgvInput($_SERVER['argv']), $ecran = new BufferedOutput);

    expect($code)->toBe(1)->and($ecran->fetch())->toContain('QueryException', '22P02')->not->toContain(RDP_SECRET);
    rdpVerifier('"commande":"zz:panne"');
});

test('commande : une panne sans requête garde son message à l écran, pour l opérateur', function () {
    app(ExceptionHandler::class)->renderForConsole($ecran = new BufferedOutput, new RuntimeException('Fichier zz.csv absent.'));

    expect($ecran->fetch())->toContain('Fichier zz.csv absent.');
});

/** Joue une tâche par le vrai ouvrier de file. */
function rdpOuvrier(RdpTache $tache): void
{
    DB::statement('CREATE TABLE IF NOT EXISTS zz_jobs (id bigserial PRIMARY KEY, queue text, payload text, attempts int, reserved_at int, available_at int, created_at int)');
    config(['queue.connections.zz' => ['driver' => 'database', 'table' => 'zz_jobs', 'queue' => 'default', 'retry_after' => 90, 'after_commit' => false]]);
    dispatch($tache->onConnection('zz'));
    app('queue.worker')->runNextJob('zz', 'default', new WorkerOptions(maxTries: 1));
}

test('file : une tâche en panne, ou qui signale elle-même une panne, est nommée au journal', function (bool $rattrapee) {
    rdpOuvrier(new RdpTache($rattrapee));

    rdpVerifier('"tache":"RdpTache');
})->with(['non attrapée' => [false], 'signalée' => [true]]);

test('file : le registre des tâches échouées garde le repère et la tâche à rejouer, sans la valeur', function () {
    DB::statement('CREATE TABLE failed_jobs (id bigserial PRIMARY KEY, uuid text, connection text, queue text, payload text, exception text, failed_at timestamptz)');
    $charge = json_encode(['uuid' => 'zz-1', 'displayName' => 'RdpTache']);
    try {
        rdpPanne();
    } catch (QueryException $e) {
        app('queue.failer')->log('zz', 'default', $charge, $e);
    }

    $ligne = DB::table('failed_jobs')->sole();
    expect($ligne->exception)->toContain('QueryException', '22P02', 'SELECT ?::int')->not->toContain(RDP_SECRET)
        ->and($ligne->payload)->toBe($charge)->and(rdpJournal())->toBe('');
});

test('file : registre impossible à écrire, la panne d origine reste au journal', function () {
    expect(app('queue.failer'))->toBeInstanceOf(TachesEchoueesSobres::class);
    try {
        rdpPanne();
    } catch (QueryException $e) {
        DB::transaction(fn () => expect(app('queue.failer')->log('zz', 'default', '{"uuid":"zz-1"}', $e))->toBeNull());
    }

    expect(rdpJournal())->toContain('22P02', '42P01', 'registre des tâches échouées')->not->toContain(RDP_SECRET);
});

test('Horizon : le détail d une tâche échouée est sobre', function () {
    $garde = [];
    $tuyau = Mockery::mock()->shouldIgnoreMissing();
    $tuyau->shouldReceive('hmset')->andReturnUsing(function ($cle, array $valeurs) use (&$garde): void {
        $garde = $valeurs;
    });
    $connexion = Mockery::mock();
    $connexion->shouldReceive('pipeline')->andReturnUsing(static fn (Closure $f) => $f($tuyau));
    $this->mock(Factory::class)->shouldReceive('connection')->andReturn($connexion);
    app()->forgetInstance(JobRepository::class);
    try {
        rdpPanne();
    } catch (QueryException $e) {
        app(JobRepository::class)->failed($e, 'redis', 'default', new JobPayload('{"id":"zz-1","uuid":"zz-1","displayName":"RdpTache"}'));
    }

    expect(app(JobRepository::class))->toBeInstanceOf(HorizonPannesSobres::class)
        ->and($garde['exception'])->toContain('QueryException', '22P02')->not->toContain(RDP_SECRET);
});

test('planificateur : la tâche prévue est nommée', function () {
    $horaire = new Schedule;
    $horaire->call(rdpPanne(...))->name('zz-prevue')->everyMinute();
    app()->instance(Schedule::class, $horaire);

    Artisan::call('schedule:run');

    rdpVerifier('"planifiee":"zz-prevue"');
    expect(Artisan::output())->not->toContain(RDP_SECRET);
});

test('service externe : une erreur de la base part sans son message, ses causes non plus', function () {
    try {
        rdpPanne();
    } catch (QueryException $e) {
        $evenement = EvenementSentry::createEvent();
        $evenement->setExceptions([new ExceptionDataBag($e->getPrevious()), new ExceptionDataBag(new RuntimeException('Échec pour ' . RDP_SECRET, 0, $e))]);
    }

    $valeurs = array_map(static fn (ExceptionDataBag $b): string => $b->getType() . $b->getValue(), SentryFiltre::avantEnvoi($evenement)->getExceptions());
    expect(implode('|', $valeurs))->toContain('PDOException', '22P02')->not->toContain(RDP_SECRET);
});

test('jamais avalée : journal impossible à écrire, la panne sort sur la voie de secours', function () {
    config(['logging.channels.rdp.path' => '/dev/null/impossible.log']);
    Log::forgetChannel('rdp');
    $avant = ini_set('error_log', $this->dossier . '/secours.log');
    try {
        rescue(rdpPanne(...));
    } finally {
        ini_set('error_log', (string) $avant);
    }

    expect((string) file_get_contents($this->dossier . '/secours.log'))->toContain('QueryException', '22P02', 'journal impossible')->not->toContain(RDP_SECRET);
});

test('jamais avalée : un repère impossible à calculer laisse au moins la classe et l endroit', function () {
    $e = new class extends RuntimeException
    {
        public function __construct()
        {
            parent::__construct(RDP_SECRET);
            $this->code = [RDP_SECRET];
        }
    };
    report($e);

    expect(rdpJournal())->toContain('RuntimeException', 'RapportDePanneTest.php')->not->toContain(RDP_SECRET);
});

test('un message fixe par construction reste au journal', function () {
    report(new ErreurDeLaBase('Oppositions illisibles.', '57014'));

    expect(rdpJournal())->toContain('Oppositions illisibles.', '57014');
});

test('la requête est gardée sans aucune valeur écrite dedans', function (string $sql, ?string $attendu) {
    expect(RapportPanne::sansValeurs($sql))->toBe($attendu);
})->with([
    'liaison' => ['select * from "contacts" where email = ?', 'select * from "contacts" where email = ?'],
    'texte' => ["select 'l''adresse a@b.test', \"col\" from t", 'select ?, "col" from t'],
    'apostrophe en commentaire' => ["select 1 -- l'adresse\n from t where a = 'secret'", 'select 1 from t where a = ?'],
    'commentaire en bloc' => ["select /* a@b.test l' */ a from t where b = 'secret'", 'select a from t where b = ?'],
    'dollars' => ['select $x$ secret $x$ from t', 'select ? from t'],
    'texte non fermé' => ["select 'secret", 'select ?'],
    'numéro' => ['select * from t where tel = 0199000071 limit 50', 'select * from t where tel = ? limit 50'],
    'barre oblique : lecture incertaine' => ["select E'l\\'adresse', 'secret'", null],
]);

const RDP_REQUETE = '01234567-89ab-4cde-8f01-23456789abcd';

test('base coupée, session ouverte : la route, la requête, la commande et la tâche restent au journal', function () {
    config(['database.connections.zz_coupee' => ['host' => '127.0.0.1', 'port' => 1] + config('database.connections.pgsql'), 'auth.guards.zz' => ['driver' => 'zz']]);
    Auth::viaRequest('zz', static fn () => DB::connection('zz_coupee')->table('users')->first()); // l'utilisateur se lit en base
    Auth::shouldUse('zz');
    expect(fn () => Auth::id())->toThrow(QueryException::class); // témoin
    $_SERVER['argv'] = ['artisan', 'zz:panne', RDP_SECRET];
    Route::get('zz-panne/{id}', static fn () => rdpOuvrier(new RdpTache(rattrapee: true)));

    $this->get('/zz-panne/valeur-du-chemin', ['X-Request-Id' => RDP_REQUETE])->assertOk();

    rdpVerifier('"route":"GET zz-panne/{id}"', '"requete_id":"' . RDP_REQUETE . '"', '"commande":"zz:panne"', '"tache":"RdpTache');
    expect(rdpJournal())->not->toContain('userId');
});

test('numéro de requête : gardé s il a la forme d un identifiant, jamais un autre texte de l appelant', function (string $recu, bool $garde) {
    Route::get('zz-panne', rdpPanne(...));

    $this->get('/zz-panne', ['X-Request-Id' => $recu])->assertStatus(500);

    rdpVerifier('"route":"GET zz-panne"');
    expect(str_contains(rdpJournal(), '"requete_id":"' . $recu . '"'))->toBe($garde)->and(str_contains(rdpJournal(), 'requete_id'))->toBe($garde);
})->with([
    'identifiant' => [RDP_REQUETE, true], 'sans tirets' => [str_repeat('0a', 16), true], 'texte' => ['Zoe-Fictive-0199000071', false],
    'trop long' => [RDP_REQUETE . '0', false], 'identifiant suivi d un texte' => [RDP_REQUETE . ' x', false], 'trop court' => ['0a0a', false],
]);

test('commande : une panne avant la configuration montre quand même son repère', function () {
    $config = app('config');
    app()->offsetUnset('config');
    try {
        app(Gestionnaire::class)->renderForConsole($ecran = new BufferedOutput, new QueryException('zz', 'select ?', [RDP_SECRET], new PDOException('refus de ' . RDP_SECRET)));
    } finally {
        app()->instance('config', $config);
    }

    expect($ecran->fetch())->toContain('Panne : ', 'QueryException', 'select ?')->not->toContain(RDP_SECRET);
});

test('file : une tâche terminée n est plus nommée dans la panne suivante', function () {
    rdpOuvrier(new RdpTache(rattrapee: true));
    expect(rdpJournal())->toContain('"tache":"RdpTache'); // témoin
    file_put_contents($this->dossier . '/journal.log', '');

    rescue(rdpPanne(...));

    rdpVerifier();
    expect(rdpJournal())->not->toContain('"tache"');
});

test('panne née hors de app/ : son fichier et sa ligne d origine sont ajoutés au passage dans app/', function () {
    $dans = static function (Throwable $e, string $fichier, int $ligne, array $trace = []): Throwable {
        foreach (['file' => $fichier, 'line' => $ligne, 'trace' => $trace] as $champ => $valeur) {
            (new ReflectionProperty(Exception::class, $champ))->setValue($e, $valeur);
        }

        return $e;
    };
    $passage = [['file' => app_path('Zz/Passage.php'), 'line' => 42]];
    $redis = $dans(new RuntimeException('x'), base_path('vendor/zz/Redis.php'), 7, $passage);

    expect(RapportPanne::trace($redis))->toMatchArray(['lieu' => 'Passage.php:42', 'origine' => 'vendor/zz/Redis.php:7'])
        // La première cause, pas son emballage.
        ->and(RapportPanne::trace($dans(new RuntimeException('x', 0, $redis), app_path('Zz/Emballage.php'), 3)))->toMatchArray(['lieu' => 'Emballage.php:3', 'origine' => 'vendor/zz/Redis.php:7'])
        // Rien à ajouter : née là où `lieu` le dit, dans app/ ou ailleurs.
        ->and(RapportPanne::trace($dans(new RuntimeException('x'), app_path('Zz/Passage.php'), 42, $passage)))->not->toHaveKey('origine')
        ->and(RapportPanne::trace($dans(new RuntimeException('x'), base_path('vendor/zz/Redis.php'), 7)))->not->toHaveKey('origine')
        // Hors du projet : le nom seul, jamais le chemin du serveur.
        ->and(RapportPanne::trace($dans(new RuntimeException('x'), '/zz-serveur/prive/Outil.php', 9, $passage)))->toMatchArray(['origine' => 'Outil.php:9']);
});

test('erreur fatale : un mot fixe dit mémoire ou durée, jamais le message', function (string $message, ?string $raison) {
    report(new FatalError($message, 0, ['type' => E_ERROR, 'message' => $message, 'file' => __FILE__, 'line' => 1]));

    expect(rdpJournal())->toContain('FatalError')->not->toContain($message)->not->toContain(RDP_SECRET)
        ->and(preg_match('/"raison":"(\w+)"/', rdpJournal(), $m) === 1 ? $m[1] : null)->toBe($raison);
})->with([
    'mémoire' => ['Allowed memory size of 134217728 bytes exhausted (tried to allocate 20480 bytes)', 'memoire'],
    'mémoire du serveur' => ['Out of memory (allocated 2097152 bytes) (tried to allocate 20480 bytes)', 'memoire'],
    'durée' => ['Maximum execution time of 30 seconds exceeded', 'duree'],
    'autre' => ['Uncaught zz ' . RDP_SECRET . ' Out of memory, Maximum execution time', null],
]);
