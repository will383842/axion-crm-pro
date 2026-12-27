<?php

use App\Console\Commands\BaseOperationLongue;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/*
 * De VRAIES autres connexions PostgreSQL (un processus chacune). Une transaction de plus de deux heures ne se fabrique pas : une vue du
 * même nom, placée AVANT le catalogue pour la seule connexion de la commande, vieillit (ou déguise) les sessions choisies par l'essai.
 * La commande lit et arrête donc de vraies sessions, sans aucun réglage d'essai dans son code.
 */
const BOL_LONGUE = "UPDATE zz_bol.cible SET n = 99, secret = 'texte-interdit' WHERE id = 1 AND (SELECT pg_sleep(90)) IS NOT NULL";

beforeEach(function () {
    $this->tiers = [];
    $o = DB::connection('pgsql_owner');
    $o->unprepared("DROP SCHEMA IF EXISTS zz_bol CASCADE; CREATE SCHEMA zz_bol;
        CREATE TABLE zz_bol.cible (id int PRIMARY KEY, n int, secret text);
        INSERT INTO zz_bol.cible VALUES (1, 1, ''), (2, 1, '');
        CREATE TABLE zz_bol.vieillir (nom text PRIMARY KEY, minutes int, genre text, minutes_instruction int);
        CREATE VIEW zz_bol.pg_stat_activity AS
            SELECT a.datname, a.pid, a.backend_start, a.state, a.query, coalesce(v.genre, a.backend_type) AS backend_type,
                   a.query_start - make_interval(mins => coalesce(v.minutes_instruction, v.minutes, 0)) AS query_start,
                   a.xact_start - make_interval(mins => coalesce(v.minutes, 0)) AS xact_start
              FROM pg_catalog.pg_stat_activity a LEFT JOIN zz_bol.vieillir v ON v.nom = a.application_name;");
    config(['database.connections.pgsql_owner.search_path' => 'zz_bol,pg_catalog,public']);
    DB::purge('pgsql_owner');
});

afterEach(function () {
    $o = DB::connection('pgsql_owner');
    $o->select("SELECT pg_terminate_backend(pid, 5000) FROM pg_catalog.pg_stat_activity WHERE application_name LIKE 'zz_bol_%'");
    array_map(static fn (Process $p) => $p->stop(1), $this->tiers);
    $o->unprepared('DROP SCHEMA zz_bol CASCADE');
    DB::purge('pgsql_owner');
});

/** Ouvre une autre session, y joue ces instructions, puis la laisse ouverte. Rend la main quand elle est dans l'état voulu. */
function bolOuvrir(array $sql, int $minutes = 400, string $etat = 'active', ?string $genre = null, ?int $instruction = null): string
{
    $test = test();
    $nom = 'zz_bol_' . count($test->tiers);
    $o = DB::connection('pgsql_owner');
    $o->insert('INSERT INTO zz_bol.vieillir VALUES (?, ?, ?, ?)', [$nom, $minutes, $genre, $instruction]);
    $c = config('database.connections.pgsql_owner');
    $code = '$p = new PDO(getenv("Z_DSN"), getenv("Z_U"), getenv("Z_P"), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        foreach (json_decode(getenv("Z_SQL")) as $s) { try { $p->exec($s); } catch (PDOException $e) { echo $e->getCode(); } } sleep(90);';
    $p = new Process([PHP_BINARY, '-r', $code], null, [
        'Z_DSN' => "pgsql:host={$c['host']};port={$c['port']};dbname={$c['database']};application_name={$nom}",
        'Z_U' => $c['username'], 'Z_P' => $c['password'], 'Z_SQL' => json_encode($sql),
    ]);
    $test->tiers = [...$test->tiers, $p];
    $p->start();
    $dernier = strtok((string) end($sql), ' ');
    for ($i = 0; $i < 100 && $o->table('pg_catalog.pg_stat_activity')->where('application_name', $nom)->where('state', $etat)->where('query', 'like', $dernier . '%')->doesntExist(); $i++) {
        usleep(100_000);
    }
    expect($i)->toBeLessThan(100, "la session d'essai n'est pas prête : " . $p->getErrorOutput());

    return $nom;
}

/** Le repère de cette session, tel que `voir` l'affiche (la vue vieillie, comme la commande). */
function bolRepere(string $nom): string
{
    return (string) DB::connection('pgsql_owner')->scalar("SELECT pid || '-' || floor(extract(epoch FROM xact_start))::bigint FROM zz_bol.pg_stat_activity
        WHERE pid = (SELECT pid FROM pg_catalog.pg_stat_activity WHERE application_name = ?)", [$nom]);
}

/** Options d'un `arreter` confirmé, visant ce repère. */
function bolViser(string $repere, array $plus = []): array
{
    return ['--confirmer' => 'OUI', '--repere' => $repere, ...$plus];
}

/** @return array{0: int, 1: string} code de sortie et sortie ; la sortie ne contient jamais le texte d'une requête */
function bolLancer(string $action = 'voir', array $options = ['--confirmer' => 'OUI']): array
{
    $code = Artisan::call('base:operation-longue', ['action' => $action, ...$options]);
    $sortie = Artisan::output();
    $c = config('database.connections.pgsql_owner');
    expect($sortie)->not->toContain('texte-interdit')->not->toContain('pg_sleep')->not->toContain('SET n')->not->toContain($c['host'])->not->toContain('SQLSTATE');

    return [$code, $sortie];
}

function bolVivante(string $nom): bool
{
    return DB::connection('pgsql_owner')->table('pg_catalog.pg_stat_activity')->where('application_name', $nom)->whereIn('state', ['active', 'idle in transaction'])->exists();
}

function bolCible(): array
{
    return DB::connection('pgsql_owner')->table('zz_bol.cible')->orderBy('id')->pluck('n')->all();
}

it('voir : dit l\'essentiel, ne change rien, ne montre aucun texte', function () {
    $longue = bolOuvrir(['BEGIN', 'LOCK TABLE media IN ROW EXCLUSIVE MODE', BOL_LONGUE]);
    bolOuvrir(['BEGIN', 'SELECT 1'], 30, 'idle in transaction'); // trop jeune pour être listée

    [$code, $sortie] = bolLancer('voir', []);

    expect($code)->toBe(0)
        ->and($sortie)->toContain('Transactions ouvertes depuis plus de 360 min : 1')
        ->toContain('n°1 : âge 400 min ; instruction depuis 400 min ; repère ' . bolRepere($longue) . ' ; processus client backend ; état active ; instruction UPDATE ; tables verrouillées en écriture : cible, media ; rattachement des médias aux entreprises : non')
        ->and(bolVivante($longue))->toBeTrue()->and(bolCible())->toBe([1, 1])
        ->and(bolLancer('voir', ['--minutes' => 10])[1])->toContain('plus de 10 min : 2')->toContain('état idle in transaction ; instruction SELECT');
});

it('arreter : annule la bonne, en entier, et le journalise', function () {
    $longue = bolOuvrir(['BEGIN', 'UPDATE zz_bol.cible SET n = 50 WHERE id = 2', BOL_LONGUE]);
    $jeune = bolOuvrir(['UPDATE zz_bol.vieillir SET minutes = minutes WHERE (SELECT pg_sleep(90)) IS NOT NULL'], 30);
    $lecture = bolOuvrir(['SELECT pg_sleep(90)']);
    Log::spy();

    [$code, $sortie] = bolLancer('arreter', bolViser(bolRepere($longue)));

    expect($code)->toBe(0)->and($sortie)->toContain('Résultat : plus ouverte')->not->toContain('Fermeture')
        ->and(bolVivante($longue))->toBeFalse()->and(bolVivante($jeune))->toBeTrue()->and(bolVivante($lecture))->toBeTrue()
        ->and(bolCible())->toBe([1, 1]); // rien à moitié fait
    $this->tiers[0]->waitUntil(static fn (string $type, string $sortie): bool => $sortie !== '');
    expect($this->tiers[0]->getOutput())->toBe('57014'); // annulée, pas coupée
    Log::shouldHaveReceived('warning')->withArgs(static fn (string $m, array $c): bool => str_contains($m, 'plus ouverte') && ! str_contains(json_encode($c), 'texte-interdit'))->once();
});

it('arreter : ferme la session seulement si elle résiste 30 s à l\'annulation', function () {
    DB::connection('pgsql_owner')->unprepared('CREATE FUNCTION zz_bol.tenace() RETURNS int AS $f$ BEGIN
        BEGIN PERFORM pg_sleep(90); EXCEPTION WHEN query_canceled THEN PERFORM pg_sleep(90); END; RETURN 1; END $f$ LANGUAGE plpgsql');
    $longue = bolOuvrir(['UPDATE zz_bol.cible SET n = 99 WHERE (SELECT zz_bol.tenace()) = 1']);
    $repere = bolRepere($longue);
    $debut = microtime(true);

    [$code, $sortie] = bolLancer('arreter', bolViser($repere));

    expect($code)->toBe(0)->and($sortie)->toContain('Fermeture de la session demandée', 'Résultat : plus ouverte')
        ->and(microtime(true) - $debut)->toBeGreaterThan(29.0)->toBeLessThan(45.0)
        ->and(bolVivante($longue))->toBeFalse()->and(bolCible())->toBe([1, 1]);
});

it('arreter : refuse tout ce qui n\'est pas exactement une vieille UPDATE active', function (array $sessions) {
    $noms = array_map(static fn (array $s): string => bolOuvrir(...$s), $sessions);

    [$code, $sortie] = bolLancer('arreter', bolViser($noms === [] ? '1-1000000000' : bolRepere($noms[0])));

    expect($code)->toBe(1)->and($sortie)->toContain('REFUS : il faut exactement')->not->toContain('demandée')
        ->and(array_map(bolVivante(...), $noms))->toBe(array_fill(0, count($noms), true));
})->with([
    'aucune' => [[]],
    'deux' => [[[[BOL_LONGUE]], [['UPDATE zz_bol.cible SET n = 98 WHERE id = 2 AND (SELECT pg_sleep(90)) IS NOT NULL']]]],
    'trop jeune' => [[[[BOL_LONGUE], 359]]],
    'transaction ancienne, instruction récente' => [[[[BOL_LONGUE], 400, 'active', null, 30]]],
    'inactive en transaction' => [[[['BEGIN', 'UPDATE zz_bol.cible SET n = 2'], 400, 'idle in transaction']]],
    'SELECT' => [[[['SELECT pg_sleep(90)']]]],
    'WITH … UPDATE' => [[[['WITH a AS (SELECT pg_sleep(90) AS s) UPDATE zz_bol.cible SET n = 2 FROM a WHERE s IS NOT NULL']]]],
    'autovacuum' => [[[[BOL_LONGUE], 400, 'active', 'autovacuum worker']]],
    'réplication' => [[[[BOL_LONGUE], 400, 'active', 'walsender']]],
]);

it('arreter : refuse sans OUI exact, sous le plancher, ou avec une entrée inconnue, sans rien toucher', function (string $action, array $options, string $dit) {
    $longue = bolOuvrir([BOL_LONGUE]);

    [$code, $sortie] = bolLancer($action, $options);

    expect($code)->toBe(1)->and($sortie)->toContain('REFUS : ', $dit)->and(bolVivante($longue))->toBeTrue();
})->with([
    ['arreter', [], 'confirmer'],
    ['arreter', ['--confirmer' => 'oui'], 'confirmer'],
    ['arreter', ['--confirmer' => 'OUI', '--minutes' => '119'], '120'],
    ['arreter', ['--confirmer' => 'OUI', '--minutes' => '-1'], 'entier'],
    ['tuer', ['--confirmer' => 'OUI'], 'action'],
]);

it('refuse de conclure quand le rôle ne voit pas les autres sessions', function () {
    config(['database.connections.pgsql_owner' => ['search_path' => 'public'] + config('database.connections.pgsql_app')]);
    DB::purge('pgsql_owner');
    try {
        $rendu = [bolLancer('voir'), bolLancer('arreter')];
    } finally {
        config(['database.connections.pgsql_owner' => config('database.connections.pgsql')]);
        DB::purge('pgsql_owner');
    }
    expect(array_column($rendu, 0))->toBe([1, 1])->and($rendu[0][1])->toContain('REFUS : ce rôle');
});

it('arreter : ne touche plus la session dès qu\'elle est passée à une autre transaction', function () {
    $suite = bolOuvrir([BOL_LONGUE, 'UPDATE zz_bol.cible SET n = 98 WHERE id = 2 AND (SELECT pg_sleep(90)) IS NOT NULL']);

    [$code, $sortie] = bolLancer('arreter', bolViser(bolRepere($suite)));

    expect($code)->toBe(0)->and($sortie)->toContain('Résultat : plus ouverte')->not->toContain('Fermeture')->and(bolVivante($suite))->toBeTrue();
});

it('arreter : exige un repère bien formé, sans rien toucher', function (?string $repere) {
    $longue = bolOuvrir([BOL_LONGUE]);
    // « %s » : le bon repère, suivi ou précédé de ce qui le rend mal formé.
    $options = ['--confirmer' => 'OUI', ...($repere === null ? [] : ['--repere' => sprintf($repere, bolRepere($longue))])];

    [$code, $sortie] = bolLancer('arreter', $options);

    expect($code)->toBe(1)->and($sortie)->toContain('REFUS : arreter demande --repere=')->and(bolVivante($longue))->toBeTrue();
})->with([
    'absent' => [null], 'vide' => [''], 'pid seul' => ['12345'], 'saut de ligne final' => ["%s\n"],
    'espace devant' => [' %s'], 'suite' => ['%s;x'],
]);

it('arreter : refuse le repère d\'une autre session', function () {
    $longue = bolOuvrir([BOL_LONGUE]);
    $autre = bolOuvrir(['BEGIN', 'SELECT 1'], 30, 'idle in transaction');

    [$code, $sortie] = bolLancer('arreter', bolViser(bolRepere($autre)));

    expect($code)->toBe(1)->and($sortie)->toContain('REFUS : aucune UPDATE active ne correspond au repère')->not->toContain('demandée')
        ->and(bolVivante($longue))->toBeTrue()->and(bolVivante($autre))->toBeTrue();
});

it('arreter : refuse un repère périmé, relevé avant que la transaction visée ne change', function () {
    $ancienne = bolOuvrir([BOL_LONGUE]);
    $perime = bolRepere($ancienne);
    DB::connection('pgsql_owner')->select('SELECT pg_terminate_backend(pid, 5000) FROM pg_catalog.pg_stat_activity WHERE application_name = ?', [$ancienne]);
    $nouvelle = bolOuvrir([BOL_LONGUE]);

    [$code, $sortie] = bolLancer('arreter', bolViser($perime));

    expect($code)->toBe(1)->and($sortie)->toContain('REFUS : aucune UPDATE active ne correspond au repère')->and(bolVivante($nouvelle))->toBeTrue();
});

it('arreter : le dit quand l\'instruction s\'est terminée avant l\'annulation', function () {
    $longue = bolOuvrir([BOL_LONGUE]);
    $repere = bolRepere($longue);
    // La session disparaît juste après la lecture des cibles, avant le signal.
    DB::listen(static function ($requete) use ($longue): void {
        if (str_contains($requete->sql, 'string_agg')) {
            DB::connection('pgsql_owner')->select('SELECT pg_terminate_backend(pid, 5000) FROM pg_catalog.pg_stat_activity WHERE application_name = ?', [$longue]);
        }
    });

    [$code, $sortie] = bolLancer('arreter', bolViser($repere));

    expect($code)->toBe(1)->and($sortie)->toContain("REFUS : aucune annulation demandée, l'instruction a changé ou s'est terminée.")
        ->not->toContain('Annulation demandée.')->not->toContain('Résultat');
});

it('dit le résultat même quand le journal ne peut pas être écrit', function () {
    $longue = bolOuvrir([BOL_LONGUE]);
    $repere = bolRepere($longue);
    Log::shouldReceive('info', 'warning', 'error')->andThrow(new RuntimeException('journal non inscriptible'));

    $voir = bolLancer('voir', []);
    $arret = bolLancer('arreter', bolViser($repere));
    $refus = bolLancer('arreter', bolViser($repere));

    expect($voir[0])->toBe(0)->and($voir[1])->toContain('Transactions ouvertes')
        ->and($arret[0])->toBe(0)->and($arret[1])->toContain('Résultat : plus ouverte')->not->toContain('ÉCHEC')
        ->and($refus[0])->toBe(1)->and($refus[1])->toContain('REFUS : il faut')->and(bolVivante($longue))->toBeFalse();
});

it('reconnaît l\'instruction du rattachement des médias, et elle seule', function () {
    $sql = [];
    DB::listen(static function ($r) use (&$sql): void {
        $sql[] = $r->sql;
    });
    Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'zz-bol', 'name' => 'Essai']);
    DB::insert("INSERT INTO media (workspace_id, name, media_type) SELECT id, 'Titre', 'presse_revue' FROM workspaces");
    Artisan::call('media:link-to-companies');
    $reconnue = static fn (string $s): bool => (bool) DB::scalar('SELECT ?::text ~* ?::text', [substr($s, 0, 1023), BaseOperationLongue::FORME_RATTACHEMENT]);
    $majs = array_unique(array_filter($sql, static fn (string $s): bool => preg_match('/UPDATE\s+media\s/', $s) === 1));

    expect($majs)->toHaveCount(2)->and(array_filter($majs, $reconnue))->toHaveCount(2) // par SIREN, par nom
        ->and($reconnue('UPDATE media m SET website = c.website FROM companies c'))->toBeFalse()
        ->and($reconnue('UPDATE contacts SET company_id = 1'))->toBeFalse();
});
