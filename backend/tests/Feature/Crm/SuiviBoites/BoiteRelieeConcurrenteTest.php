<?php

/**
 * EM-15 — deux VRAIS processus sur la même boîte, et une coupure en pleine écriture. Sans `RefreshDatabase` : les processus doivent voir des données
 * validées. Espace propre au test, nettoyé à la fin. Rôle applicatif, sous RLS. Faux serveur IMAP, données fictives.
 */

use App\Crm\SuiviBoites\DepotSuiviBoites;
use App\Support\WorkspaceContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BoiteReliee;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

uses(TestCase::class)->group('envoi');

const BRC_TABLES = ['envoi_departs', 'envoi_contenus_envoyes', 'envoi_registre_envois'];
const BRC_APRES_DEPART = 'insert into "envoi_departs"';

beforeEach(function () {
    BoiteReliee::allumer();
    $this->ws = F::espace('zz-suivi-course');
    WorkspaceContext::set($this->ws);
    $this->user = (string) Str::uuid();
    DB::table('users')->insert(['id' => $this->user, 'email' => "zz-{$this->user}@zz-suivi.test", 'name' => 'ZZ', 'password_hash' => 'x', 'created_at' => now(), 'updated_at' => now()]);
    F::contact($this->ws, F::fiche($this->ws, 'ZZ Suivi'), 'Alex', 'ZZCOURSE', ['email' => 'alex.course@zz-suivi.test']);
    $this->boite = (string) app(DepotSuiviBoites::class)->brancher($this->ws, $this->user, 'imap.gmail.com', 'moi@zz-suivi.test', BoiteReliee::MOT_DE_PASSE, false);
    $c = config('database.connections.pgsql');
    $this->tiers = new PDO(sprintf('pgsql:host=%s;port=%s;dbname=%s', $c['host'], $c['port'], $c['database']), $c['username'], $c['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $this->ouvriers = [];
    $this->comptes = fn (): array => array_map(fn (string $t): int => DB::table($t)->where('workspace_id', $this->ws)->count(), BRC_TABLES);
});

afterEach(function () {
    if ($this->tiers->inTransaction()) {
        $this->tiers->rollBack();
    }
    array_map(brcFinir(...), $this->ouvriers);
    DB::transaction(function (): void {
        // Tables sans suppression : la garde n'est levée que pour les lignes de ce test, dans cette transaction.
        DB::statement("SET LOCAL session_replication_role = 'replica'");
        foreach (DB::select("SELECT table_name AS t FROM information_schema.columns JOIN information_schema.tables USING (table_schema, table_name)
                              WHERE table_schema = 'public' AND column_name = 'workspace_id' AND table_type = 'BASE TABLE'") as $table) {
            DB::table($table->t)->where('workspace_id', $this->ws)->delete();
        }
        DB::table('users')->where('id', $this->user)->delete();
        DB::table('workspaces')->where('id', $this->ws)->delete();
    });
    WorkspaceContext::clear();
});

/** @return array{0: resource, 1: array<int, resource>} */
function brcLancer(object $t, string $geste, int $messages, string $pause = ''): array
{
    $c = config('database.connections.pgsql');
    $app = config('database.connections.pgsql_app');
    $p = proc_open([PHP_BINARY, base_path('tests/Support/boite-reliee-concurrente.php'), $t->ws, $t->user, $t->boite, $geste, (string) $messages], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tubes, base_path(), array_merge(getenv(), [
        'APP_ENV' => 'testing', 'APP_KEY' => (string) config('app.key'), 'ENVOI_REEL_ACTIF' => 'false', 'LOG_CHANNEL' => 'null', 'ZZ_PAUSE' => $pause,
        'DB_HOST' => (string) $c['host'], 'DB_PORT' => (string) $c['port'], 'DB_DATABASE' => (string) $c['database'], 'DB_USERNAME' => (string) $c['username'], 'DB_PASSWORD' => (string) $c['password'],
        'ENVOI_CLE_EMPREINTE_PERSONNES' => (string) config('envoi.cle_empreinte_personnes'),
        'CRM_DB_APP_ROLE_ENABLED' => 'true', 'DB_APP_USERNAME' => (string) $app['username'], 'DB_APP_PASSWORD' => (string) $app['password'],
    ]));
    expect($p)->not->toBeFalse();

    return $t->ouvriers[] = [$p, $tubes];
}

function brcFinir(array $ouvrier): string
{
    [$p, $tubes] = $ouvrier;
    if (! is_resource($p)) {
        return '';
    }
    $sortie = trim(stream_get_contents($tubes[1]) . "\n" . stream_get_contents($tubes[2]));
    proc_close($p);

    return $sortie;
}

/** Retient tout processus lancé avec ZZ_PAUSE. */
function brcRetenir(object $t): void
{
    $t->tiers->beginTransaction();
    $t->tiers->prepare('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))')->execute(['zz_pause|' . $t->ws]);
}

function brcAttendreBloques(int $n): void
{
    for ($i = 0, $bloques = 0; $i < 600 && $bloques < $n; $i++) {
        $bloques = (int) DB::scalar('SELECT count(*) FROM pg_stat_activity WHERE datname = current_database() AND cardinality(pg_blocking_pids(pid)) > 0');
        usleep(25000);
    }
    expect($bloques)->toBe($n, 'les processus ne se sont pas arrêtés où il faut');
}

test('deux ouvriers à la fois, sans le verrou de boîte : une seule ligne par message', function () {
    brcRetenir($this);
    $premier = brcLancer($this, 'sans-verrou', 12, BRC_APRES_DEPART);
    brcAttendreBloques(1);
    $second = brcLancer($this, 'sans-verrou', 12);
    brcAttendreBloques(2); // le second attend le départ que le premier écrit
    $this->tiers->rollBack();
    expect([brcFinir($premier), brcFinir($second)])->toBe(['lue', 'lue'])->and(($this->comptes)())->toBe([12, 12, 12]);
});

test('le verrou de boîte écarte le second ouvrier', function () {
    brcRetenir($this);
    $premier = brcLancer($this, 'releve', 3, BRC_APRES_DEPART);
    brcAttendreBloques(1);
    expect(brcFinir(brcLancer($this, 'releve', 3)))->toBe('occupee');
    $this->tiers->rollBack();
    expect(brcFinir($premier))->toBe('lue')->and(($this->comptes)())->toBe([3, 3, 3]);
});

test('coupure juste après le départ, avant le contenu : rien ne reste, et la reprise écrit chaque message une fois', function () {
    brcRetenir($this);
    [$p] = $coupe = brcLancer($this, 'releve', 3, BRC_APRES_DEPART);
    brcAttendreBloques(1);
    proc_terminate($p, SIGKILL);
    brcFinir($coupe);
    $this->tiers->rollBack();
    for ($i = 0; $i < 200 && (int) DB::scalar("SELECT count(*) FROM pg_locks WHERE locktype = 'advisory' AND pid <> pg_backend_pid()") > 0; $i++) {
        usleep(25000); // la base constate la mort du processus et rend ses verrous
    }
    expect(($this->comptes)())->toBe([0, 0, 0])->and((int) DB::table('suivi_curseurs')->where('workspace_id', $this->ws)->value('dernier_uid'))->toBe(0)
        ->and(brcFinir(brcLancer($this, 'releve', 3)))->toBe('lue')->and(($this->comptes)())->toBe([3, 3, 3])
        ->and(brcFinir(brcLancer($this, 'releve', 3)))->toBe('lue')->and(($this->comptes)())->toBe([3, 3, 3]);
});

test('débrancher pendant une relève : elle s’arrête au message suivant', function () {
    brcRetenir($this);
    $releve = brcLancer($this, 'releve', 3, BRC_APRES_DEPART);
    brcAttendreBloques(1);
    $c = config('database.connections.pgsql');
    $retrait = proc_open([PHP_BINARY, '-r', '$p=new PDO($argv[1],$argv[2],$argv[3]);$p->exec("UPDATE suivi_boites SET etat=\'debranchee\' WHERE id=\'".$argv[4]."\'");', sprintf('pgsql:host=%s;port=%s;dbname=%s', $c['host'], $c['port'], $c['database']), $c['username'], $c['password'], $this->boite], [], $vide);
    brcAttendreBloques(2); // le retrait attend la fin du message en cours
    $this->tiers->rollBack();
    expect(brcFinir($releve))->toBe('debranchee')->and(proc_close($retrait))->toBe(0)->and(($this->comptes)())->toBe([1, 1, 1]);
});

test('sous le rôle applicatif, un autre espace ne voit aucune des trois tables', function () {
    $app = DB::connection('pgsql_app');
    $voir = function (?string $ws) use ($app): array {
        $app->select("SELECT set_config('app.current_workspace_id', ?, false)", [$ws ?? '']);

        return array_map(fn (string $t): int => $app->table($t)->count(), ['suivi_boites', 'suivi_boites_acces']);
    };
    expect($voir($this->ws))->toBe([1, 1])->and($voir((string) Str::uuid()))->toBe([0, 0])->and($voir(null))->toBe([0, 0]);
    $voir($this->ws);
    foreach (["UPDATE suivi_boites SET adresse = 'x@zz.test'", 'UPDATE suivi_boites SET user_id = gen_random_uuid()', 'DELETE FROM suivi_boites_acces', 'TRUNCATE suivi_curseurs'] as $sql) {
        expect(fn () => $app->statement($sql))->toThrow(QueryException::class);
    }
    DB::purge('pgsql_app');
});
