<?php

use App\Services\Http\SsrfGuard;
use App\Support\WorkspaceContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AuteurRegistre;
use Tests\Support\CasNombreux;
use Tests\Support\DnsFictif;
use Tests\Support\EspaceValide;
use Tests\TestCase;

/*
 * Les deux outils des fichiers de test lents ne changent rien à ce qu'un cas voit : la connexion gardée ouverte ne laisse rien passer
 * d'un cas à l'autre, et le DNS fictif n'enlève à la garde SSRF que la question posée au vrai résolveur.
 */
uses(TestCase::class, CasNombreux::class);

final class OtlTemoin
{
    /** @var list<int> sessions Postgres vues, une par cas */
    public static array $sessions = [];
}

afterEach(fn () => DnsFictif::reel());

test('connexion gardée : chaque cas trouve une session neuve, puis la salit pour le suivant', function () {
    $lire = fn (string $reglage): string => (string) DB::selectOne('SELECT current_setting(?, true) AS v', [$reglage])->v;

    expect($lire(WorkspaceContext::PG_SETTING))->toBe('')
        ->and($lire('search_path'))->toBe('public')->and($lire('TimeZone'))->toBe((string) config('database.connections.pgsql.timezone'))
        ->and(DB::selectOne('SELECT current_user = session_user AS o')->o)->toBeTrue()
        ->and(DB::selectOne("SELECT to_regclass('pg_temp.zz_temoin') IS NULL AS o")->o)->toBeTrue()
        ->and(DB::selectOne("SELECT count(*) AS n FROM pg_locks WHERE locktype = 'advisory' AND pid = pg_backend_pid()")->n)->toBe(0);

    OtlTemoin::$sessions[] = (int) DB::selectOne('SELECT pg_backend_pid() AS p')->p;
    expect(array_unique(OtlTemoin::$sessions))->toHaveCount(1); // la même session : c'est bien elle qui est remise à neuf

    DB::commit(); // rien n'est écrit ; hors transaction, les réglages qui suivent survivent à l'annulation de fin de cas
    DB::select('SELECT set_config(?, ?, false)', [WorkspaceContext::PG_SETTING, (string) Str::uuid()]);
    DB::statement("SET TIME ZONE 'Asia/Tokyo'");
    DB::statement('SET search_path TO pg_catalog');
    DB::statement('CREATE TEMP TABLE zz_temoin (a int)');
    DB::select('SELECT pg_advisory_lock(424242)');
    DB::statement('SET ROLE "' . config('database.connections.pgsql_app.username') . '"');
    DB::beginTransaction();
})->with(['premier', 'deuxième', 'troisième']);

test('transaction du cas : un PDO oublié par le cas précédent ne l annule pas', function () {
    expect(DB::selectOne("SELECT to_regclass('zz_perdue') IS NULL AS o")->o)->toBeTrue();
    DB::statement('CREATE TABLE zz_perdue (a int)');
    gc_collect_cycles(); // ce que PHP fait de lui-même, à un moment quelconque
    expect(DB::selectOne("SELECT to_regclass('zz_perdue') IS NOT NULL AS o")->o)->toBeTrue();

    $oublie = new stdClass; // un cycle : seul le ramasse-miettes le détruira
    $oublie->soi = $oublie;
    $oublie->pdo = DB::connection()->getPdo();
})->with(['premier', 'deuxième', 'troisième']);

test('transaction du cas perdue en route : le cas échoue, au lieu de continuer sans elle', function () {
    $this->exigerTransaction(DB::connection()); // témoin : ouverte
    DB::connection()->getPdo()->rollBack(); // ce que fait la destruction d'un vieux PDO, à l'insu de Laravel
    try {
        expect(fn () => $this->exigerTransaction(DB::connection()))->toThrow(LogicException::class, 'transaction');
    } finally {
        DB::connection()->getPdo()->beginTransaction();
    }
});

test('DNS fictif : un nom ne se résout pas, tout le reste de la garde SSRF tient', function () {
    DnsFictif::muet();
    $ancien = getenv('SSRF_GUARD_REQUIRE_DNS');
    putenv('SSRF_GUARD_REQUIRE_DNS=1');
    try {
        expect(SsrfGuard::verifier('https://zz-temoin.test/'))->toBe(['ok' => false, 'reason' => 'dns_no_records', 'ip' => null]);
    } finally {
        putenv($ancien === false ? 'SSRF_GUARD_REQUIRE_DNS' : "SSRF_GUARD_REQUIRE_DNS={$ancien}");
    }

    expect(SsrfGuard::verifier('https://zz-temoin.test/')['ok'])->toBeTrue()
        ->and(SsrfGuard::verifier('http://127.0.0.1/')['ok'])->toBeFalse()
        ->and(SsrfGuard::verifier('http://[::1]/')['ok'])->toBeFalse()
        ->and(SsrfGuard::verifier('https://zz-temoin.test:8080/', [80, 443])['reason'])->toBe('deny_port:8080');
});

test('nettoyage d un espace validé : tenu par la transaction du test, il échoue vite au lieu d attendre sans fin', function (bool $parSonAuteur) {
    $proprio = DB::connection('pgsql_owner');
    $espace = fn () => $proprio->table('workspaces')->where('id', $this->espace);
    $this->espace = (string) Str::uuid();
    $espace()->insert(['id' => $this->espace, 'name' => 'ZZ Tenu', 'slug' => 'zz-tenu-' . substr($this->espace, 0, 8), 'created_at' => now(), 'updated_at' => now()]);
    try {
        // Ce que ferait une écriture du test dans cet espace, ou sur son auteur fictif, que le nettoyage retire en premier.
        $parSonAuteur
            ? DB::table('users')->where('id', AuteurRegistre::pour($this->espace, 'pgsql_owner'))->lockForUpdate()->first()
            : DB::table('workspaces')->where('id', $this->espace)->lockForUpdate()->first();
        $debut = microtime(true);
        expect(fn () => EspaceValide::retirer($this->espace))->toThrow(QueryException::class, '55P03')
            ->and(microtime(true) - $debut)->toBeLessThan(20.0)->and($espace()->exists())->toBeTrue();
    } finally {
        DB::rollBack(); // le verrou est rendu
        EspaceValide::retirer($this->espace);
        DB::beginTransaction();
    }

    expect($espace()->exists())->toBeFalse()
        ->and($proprio->scalar("SELECT current_setting('lock_timeout') || ' ' || current_setting('session_replication_role')"))->toBe('0 origin'); // réglages rendus
})->with(['l espace' => [false], 'son auteur' => [true]]);
