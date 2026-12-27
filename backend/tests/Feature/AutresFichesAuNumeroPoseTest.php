<?php

use App\Envoi\Gardes\RessembleAUnRefus;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/*
 * Pose de `2026_12_27_000898` : même méthode que `000896` (voir `SelectionRapidePoseTest`). Jouée hors de la transaction de `RefreshDatabase`
 * (`CONCURRENTLY` y est interdit) ; aucune donnée semée ; index et fonction reposés à la fin.
 */
const AFN_INDEX = ['idx_health_practitioners_numero_chiffres', 'idx_health_practitioners_numero_irregulier', 'idx_journalists_numero_chiffres', 'idx_journalists_numero_irregulier', 'idx_personnes_numero_chiffres', 'idx_personnes_numero_irregulier'];

beforeEach(function () {
    DB::rollBack(); // rien n'a encore été écrit : la base est seulement migrée
    expect(DB::transactionLevel())->toBe(0);
    $c = config('database.connections.pgsql');
    $this->tiers = new PDO(sprintf('pgsql:host=%s;port=%s;dbname=%s', $c['host'], $c['port'], $c['database']), $c['username'], $c['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $this->poses = [];
    DB::listen(function ($requete): void {
        if (str_starts_with($requete->sql, 'CREATE INDEX')) {
            $this->poses[] = str_contains($requete->sql, 'CONCURRENTLY');
        }
    });
});

afterEach(function () {
    $this->tiers = null;
    afnJouer(afnMigration());
    expect(afnEtat())->toBe([AFN_INDEX, 1]);
});

function afnMigration(): object
{
    $m = require database_path('migrations/2026_12_27_000898_autres_fiches_au_numero.php');
    [$m->attente, $m->attenteCourte] = ['20s', '1s'];

    return $m;
}

function afnJouer(object $m): string
{
    ob_start();
    try {
        $m->up();
    } finally {
        $sortie = (string) ob_get_clean();
    }

    return $sortie;
}

/** @return array{0: list<string>, 1: int} les index VALIDES, et le nombre de fonctions */
function afnEtat(): array
{
    return [DB::table('pg_index as i')->join('pg_class as c', 'c.oid', '=', 'i.indexrelid')->where('i.indisvalid', true)->whereIn('c.relname', AFN_INDEX)->orderBy('c.relname')->pluck('c.relname')->all(),
        DB::table('pg_proc')->where('proname', 'autres_fiches_au_numero')->count()];
}

it('se rejoue, remplace un index invalide, et son retour ne retire que ce qu\'elle a posé', function () {
    $autres = static fn (): array => [DB::table('pg_indexes')->where('schemaname', 'public')->whereNotIn('indexname', AFN_INDEX)->count(), DB::table('pg_proc')->where('proname', '<>', 'autres_fiches_au_numero')->count()];
    $avant = $autres();
    $oid = static fn (): int => (int) DB::selectOne("SELECT 'idx_personnes_numero_irregulier'::regclass::oid::bigint AS o")->o;
    $ancien = $oid();
    DB::update("UPDATE pg_index SET indisvalid = false WHERE indexrelid = to_regclass('idx_personnes_numero_irregulier')");

    afnJouer(afnMigration());
    expect(afnEtat())->toBe([AFN_INDEX, 1])->and($oid())->not->toBe($ancien)->and($this->poses)->toBe(array_fill(0, 6, true));

    afnMigration()->down();
    expect(afnEtat())->toBe([[], 0])->and($autres())->toBe($avant)->and(DB::selectOne('SHOW lock_timeout')->lock_timeout)->toBe('0');
});

it('aboutit pendant qu\'une autre connexion garde une vieille transaction ouverte, sans y toucher', function () {
    afnMigration()->down();
    $this->tiers->exec('BEGIN ISOLATION LEVEL REPEATABLE READ');
    $this->tiers->query('SELECT count(*) FROM migrations')->fetchAll();
    usleep(1_200_000);
    $m = afnMigration();
    $m->vieille = 1;

    $sortie = afnJouer($m);
    expect(afnEtat())->toBe([AFN_INDEX, 1])->and($this->poses)->toBe(array_fill(0, 6, false))
        ->and($sortie)->toContain('pose sans CONCURRENTLY')->and($this->tiers->query('SELECT 1')->fetchColumn())->toBe(1);
});

it('une pose d\'index qui échoue laisse la fonction en place', function () {
    afnMigration()->down();
    $this->tiers->exec('BEGIN');
    $this->tiers->exec('LOCK TABLE health_practitioners IN SHARE UPDATE EXCLUSIVE MODE');
    $m = afnMigration();
    $m->attente = '1s';
    expect(fn () => afnJouer($m))->toThrow(QueryException::class, '55P03')->and(afnEtat())->toBe([[], 1]);
    $this->tiers->exec('ROLLBACK');
});

it('la condition figée est bien celle du code, et chaque index peut servir', function () {
    $lisse = static fn (string $sql): string => (string) preg_replace('/\s+/', ' ', $sql);
    $irregulier = RessembleAUnRefus::numeroIrregulierSql();
    expect(substr_count($lisse((string) DB::selectOne("SELECT prosrc FROM pg_proc WHERE proname = 'autres_fiches_au_numero'")->prosrc), $lisse($irregulier)))->toBe(3);
    DB::statement('SET enable_seqscan = off');
    try {
        foreach (['health_practitioners', 'journalists', 'personnes'] as $table) {
            foreach (['chiffres' => "phone IS NOT NULL AND regexp_replace(phone, '[^0-9]', '', 'g') = '0639980001'", 'irregulier' => $irregulier] as $index => $condition) {
                expect(implode("\n", array_column(DB::select("EXPLAIN SELECT id FROM {$table} WHERE workspace_id = '00000000-0000-4000-8000-000000000001' AND {$condition}"), 'QUERY PLAN')))->toContain("idx_{$table}_numero_{$index}");
            }
        }
    } finally {
        DB::statement('RESET enable_seqscan');
    }
});
