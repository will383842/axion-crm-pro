<?php

use App\Envoi\Gardes\RessembleAUnRefus;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/*
 * Pose de `2026_12_27_000896` : même méthode que `000893` (voir `IndexLenteursPoseVieilleTransactionTest`). Jouée hors de la transaction de
 * `RefreshDatabase` (`CONCURRENTLY` y est interdit) ; aucune donnée semée ; index et fonctions reposés à la fin.
 */
const SRP_INDEX = ['idx_contacts_lien_irregulier', 'idx_contacts_numero_irregulier', 'idx_contacts_profil_linkedin', 'idx_envoi_inscriptions_adresse', 'idx_opt_out_email_hash'];

beforeEach(function () {
    DB::rollBack(); // rien n'a encore été écrit : la base est seulement migrée
    expect(DB::transactionLevel())->toBe(0);
    $c = config('database.connections.pgsql');
    $this->tiers = new PDO(sprintf('pgsql:host=%s;port=%s;dbname=%s', $c['host'], $c['port'], $c['database']), $c['username'], $c['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $this->sql = [];
    DB::listen(function ($requete): void {
        $this->sql[] = $requete->sql;
    });
});

afterEach(function () {
    $this->tiers = null;
    srpJouer(srpMigration());
    expect(srpEtat())->toBe([SRP_INDEX, 2]);
});

function srpMigration(): object
{
    $m = require database_path('migrations/2026_12_27_000896_selection_destinataires_rapide.php');
    [$m->attente, $m->attenteCourte] = ['20s', '1s'];

    return $m;
}

function srpJouer(object $m): string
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
function srpEtat(): array
{
    return [DB::table('pg_index as i')->join('pg_class as c', 'c.oid', '=', 'i.indexrelid')->where('i.indisvalid', true)->whereIn('c.relname', SRP_INDEX)->orderBy('c.relname')->pluck('c.relname')->all(),
        DB::table('pg_proc')->whereIn('proname', ['contacts_portant_adresse', 'contacts_portant_identite'])->count()];
}

/** @param list<string> $sql @return list<bool> chaque pose d'index : avec CONCURRENTLY ? */
function srpPoses(array $sql): array
{
    return array_values(array_map(static fn (string $s): bool => str_contains($s, 'CONCURRENTLY'), array_filter($sql, static fn (string $s): bool => str_starts_with($s, 'CREATE INDEX'))));
}

it('se rejoue, remplace un index invalide, et son retour ne retire que ce qu\'elle a posé', function () {
    $autres = static fn (): array => [DB::table('pg_indexes')->where('schemaname', 'public')->whereNotIn('indexname', SRP_INDEX)->count(), DB::table('pg_proc')->whereNotIn('proname', ['contacts_portant_adresse', 'contacts_portant_identite'])->count()];
    $avant = $autres();
    $oid = static fn (): int => (int) DB::selectOne("SELECT 'idx_contacts_numero_irregulier'::regclass::oid::bigint AS o")->o;
    $ancien = $oid();
    DB::update("UPDATE pg_index SET indisvalid = false WHERE indexrelid = to_regclass('idx_contacts_numero_irregulier')");

    srpJouer(srpMigration());
    expect(srpEtat())->toBe([SRP_INDEX, 2])->and($oid())->not->toBe($ancien)->and(srpPoses($this->sql))->toBe(array_fill(0, 5, true));

    srpMigration()->down();
    expect(srpEtat())->toBe([[], 0])->and($autres())->toBe($avant)->and(DB::selectOne('SHOW lock_timeout')->lock_timeout)->toBe('0');
});

it('aboutit pendant qu\'une autre connexion garde une vieille transaction ouverte, sans y toucher', function () {
    srpMigration()->down();
    $this->tiers->exec('BEGIN ISOLATION LEVEL REPEATABLE READ');
    $this->tiers->query('SELECT count(*) FROM migrations')->fetchAll();
    usleep(1_200_000);
    $m = srpMigration();
    $m->vieille = 1;

    $debut = microtime(true);
    $sortie = srpJouer($m);
    expect(srpEtat())->toBe([SRP_INDEX, 2])->and(microtime(true) - $debut)->toBeLessThan(10.0)->and(srpPoses($this->sql))->toBe(array_fill(0, 5, false))
        ->and($sortie)->toContain('pose sans CONCURRENTLY')->and($this->tiers->query('SELECT 1')->fetchColumn())->toBe(1);
});

it('une pose d\'index qui échoue laisse les deux fonctions en place', function () {
    srpMigration()->down();
    $this->tiers->exec('BEGIN');
    $this->tiers->exec('LOCK TABLE opt_out IN SHARE UPDATE EXCLUSIVE MODE');
    $m = srpMigration();
    $m->attente = '1s';
    expect(fn () => srpJouer($m))->toThrow(QueryException::class, '55P03')->and(srpEtat())->toBe([[], 2]);
    $this->tiers->exec('ROLLBACK');
});

it('relève les statistiques des trois tables à la fin ; un relevé qui échoue se dit et ne casse rien', function () {
    $releves = fn (): array => array_values(array_filter($this->sql, static fn (string $s): bool => str_starts_with($s, 'ANALYZE')));
    srpJouer(srpMigration());
    expect($releves())->toBe(['ANALYZE contacts', 'ANALYZE envoi_inscriptions', 'ANALYZE opt_out']);

    $this->sql = [];
    DB::connection()->beforeExecuting(function (string $sql): void {
        if ($sql === 'ANALYZE contacts') { // la table est prise juste avant ce relevé, après la pose des index
            $this->tiers->exec('BEGIN');
            $this->tiers->exec('LOCK TABLE contacts IN SHARE UPDATE EXCLUSIVE MODE');
        }
    });
    $sortie = srpJouer(srpMigration());
    $this->tiers->exec('ROLLBACK');
    expect($sortie)->toContain('statistiques de contacts non relevées (55P03)')->and($releves())->toBe(['ANALYZE envoi_inscriptions', 'ANALYZE opt_out'])
        ->and(srpEtat())->toBe([SRP_INDEX, 2])->and(DB::selectOne('SHOW lock_timeout')->lock_timeout)->toBe('0');
    DB::purge(); // retire l'écoute ci-dessus avant la remise en état
});

it('les conditions figées sont bien celles du code : si l\'une change seule, cet essai rougit', function () {
    $lisse = static fn (string $sql): string => (string) preg_replace('/\s+/', ' ', $sql);
    $source = $lisse((string) DB::selectOne("SELECT prosrc FROM pg_proc WHERE proname = 'contacts_portant_identite'")->prosrc);
    expect($source)->toContain(RessembleAUnRefus::PROFIL)->toContain(RessembleAUnRefus::LIEN_IRREGULIER)->toContain($lisse(RessembleAUnRefus::numeroIrregulierSql()))
        ->toContain('AND ' . RessembleAUnRefus::PROFIL . ' = ANY(p_profils)'); // l'égalité entière, derrière le début borné que sert l'index
    DB::statement('SET enable_seqscan = off');
    try {
        foreach (['idx_contacts_profil_linkedin' => 'linkedin_url IS NOT NULL AND left(' . RessembleAUnRefus::PROFIL . ", 200) = 'zed'", 'idx_contacts_lien_irregulier' => RessembleAUnRefus::LIEN_IRREGULIER, 'idx_contacts_numero_irregulier' => RessembleAUnRefus::numeroIrregulierSql()] as $index => $condition) {
            expect(implode("\n", array_column(DB::select("EXPLAIN SELECT id FROM contacts WHERE workspace_id = '00000000-0000-4000-8000-000000000001' AND {$condition}"), 'QUERY PLAN')))->toContain($index);
        }
    } finally {
        DB::statement('RESET enable_seqscan');
    }
});
