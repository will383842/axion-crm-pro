<?php

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/*
 * Pose de `2026_12_27_000897` (deux index, quatre statistiques), sur le modèle de `IndexLenteursPoseVieilleTransactionTest` : hors de la
 * transaction de `RefreshDatabase` (`CONCURRENTLY` y est interdit), sans semer de donnée, avec une AUTRE connexion qui garde une
 * transaction ouverte. Chaque essai referme cette connexion et repose tout.
 */
const IVL_NOTE = 'idx_companies_ws_note_id';
const IVL_FERMEES = 'idx_companies_fermees_couvrant';
const IVL_STATS = ['st_companies_espace', 'st_company_tag_espace', 'st_contacts_espace', 'st_contacts_refus_telephone'];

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
    $this->tiers = null; // PDO fermé : PostgreSQL annule sa transaction
    ivlJouer(ivlMigration());
    expect(ivlValides())->toBe([true, true])->and(ivlStats())->toBe(IVL_STATS);
});

function ivlMigration(int $vieille = 60): object
{
    $migration = require database_path('migrations/2026_12_27_000897_vitesse_listes_segments.php');
    [$migration->attente, $migration->attenteCourte, $migration->vieille] = ['20s', '1s', $vieille];

    return $migration;
}

/** Joue la pose et rend ce qu'elle a écrit au journal du déploiement. */
function ivlJouer(object $migration): string
{
    ob_start();
    try {
        $migration->up();
    } finally {
        $sortie = (string) ob_get_clean();
    }

    return $sortie;
}

/** @return list<bool> les deux index existent et sont valides */
function ivlValides(): array
{
    return array_map(static fn (string $nom): bool => (bool) (DB::selectOne('SELECT indisvalid AS ok FROM pg_index WHERE indexrelid = to_regclass(?)', [$nom])->ok ?? false), [IVL_NOTE, IVL_FERMEES]);
}

/** @return list<string> */
function ivlStats(): array
{
    return DB::table('pg_statistic_ext')->whereIn('stxname', IVL_STATS)->orderBy('stxname')->pluck('stxname')->all();
}

function ivlInvalider(string $nom): int
{
    DB::update('UPDATE pg_index SET indisvalid = false WHERE indexrelid = to_regclass(?)', [$nom]);

    return ivlOid($nom);
}

function ivlOid(string $nom): int
{
    return (int) DB::selectOne('SELECT to_regclass(?)::oid::bigint AS o', [$nom])->o;
}

/** Une transaction qui tient un instantané, et depuis plus d'une seconde. */
function ivlOuvrir(PDO $tiers, string $puis = 'SELECT count(*) FROM migrations'): void
{
    $tiers->exec('BEGIN ISOLATION LEVEL REPEATABLE READ');
    $tiers->query($puis)->fetchAll();
    usleep(1_200_000);
}

/** @param list<string> $sql  @return list<bool> chaque pose est-elle `CONCURRENTLY` ? */
function ivlPoses(array $sql): array
{
    return array_values(array_map(static fn (string $s): bool => str_contains($s, 'CONCURRENTLY'), array_filter($sql, static fn (string $s): bool => str_starts_with($s, 'CREATE INDEX'))));
}

it('retire tout au retour arrière, repose tout, et se rejoue sans erreur', function () {
    ivlMigration()->down();
    expect(ivlValides())->toBe([false, false])->and(ivlStats())->toBe([]);

    ivlJouer(ivlMigration());
    ivlJouer(ivlMigration());

    expect(ivlValides())->toBe([true, true])->and(ivlStats())->toBe(IVL_STATS)
        ->and(array_unique(ivlPoses($this->sql)))->toBe([true])
        // Créées sans être calculées, des statistiques ne servent à rien : `ANALYZE` suit toujours, index d'abord.
        ->and(array_values(array_filter($this->sql, static fn (string $s): bool => str_starts_with($s, 'ANALYZE') || str_starts_with($s, 'CREATE STATISTICS')))[4])->toBe('ANALYZE companies')
        ->and(array_values(array_filter($this->sql, static fn (string $s): bool => str_starts_with($s, 'ANALYZE'))))->toHaveCount(6)
        ->and(DB::selectOne('SHOW lock_timeout')->lock_timeout)->toBe('0');
});

it('la règle de cloisonnement ne change pas', function () {
    $regles = static fn (): array => array_map(static fn (object $p): array => (array) $p, DB::select("SELECT tablename, policyname, cmd, qual, with_check FROM pg_policies WHERE tablename IN ('companies', 'contacts', 'company_tag') ORDER BY 1, 2"));
    $avec = $regles();
    ivlMigration()->down();
    expect($regles())->toBe($avec)->and($avec)->toHaveCount(3);
});

it('aboutit pendant qu\'une autre connexion garde une transaction ouverte, sans y toucher ni bloquer longtemps', function () {
    ivlMigration()->down();
    ivlOuvrir($this->tiers, 'SELECT count(*) FROM companies');

    $this->sql = [];
    $debut = microtime(true);
    $sortie = ivlJouer(ivlMigration(1));

    expect(ivlValides())->toBe([true, true])->and(ivlStats())->toBe(IVL_STATS)
        ->and(microtime(true) - $debut)->toBeLessThan(10.0)
        ->and(ivlPoses($this->sql))->toBe([false, false])
        ->and($this->sql)->toContain("SET lock_timeout = '1s'", "SET statement_timeout = '10s'")
        ->and($sortie)->toContain('pose sans CONCURRENTLY')
        ->and($this->tiers->query('SELECT 1')->fetchColumn())->toBe(1) // ni annulée, ni terminée
        ->and(DB::selectOne('SHOW lock_timeout')->lock_timeout)->toBe('0')
        ->and(DB::selectOne('SHOW statement_timeout')->statement_timeout)->toBe('0');
});

it('remplace un index invalide, avec ou sans vieille transaction', function (int $vieille) {
    $avant = ivlInvalider(IVL_NOTE);
    if ($vieille === 1) {
        ivlOuvrir($this->tiers);
    }
    ivlJouer(ivlMigration($vieille));

    expect(ivlValides())->toBe([true, true])->and(ivlOid(IVL_NOTE))->not->toBe($avant);
})->with([60, 1]);

it('reconstruit sur place un index invalide quand une transaction tient sa table', function () {
    ivlInvalider(IVL_FERMEES);
    ivlOuvrir($this->tiers, 'LOCK TABLE companies IN ACCESS SHARE MODE');

    expect(ivlJouer(ivlMigration(1)))->toContain('reconstruction sur place')->and(ivlValides())->toBe([true, true]);
});

it('un `ANALYZE` empêché se dit au journal, les autres tables sont relevées et la pose aboutit', function () {
    ivlMigration()->down();
    $this->sql = [];
    $tenue = false;
    DB::listen(function ($requete) use (&$tenue): void {
        if (! $tenue && str_contains($requete->sql, 'st_contacts_refus_telephone')) {
            $tenue = true;
            $this->tiers->exec('BEGIN');
            $this->tiers->exec('LOCK TABLE contacts IN SHARE UPDATE EXCLUSIVE MODE');
        }
    });

    $sortie = ivlJouer(ivlMigration());

    expect($sortie)->toContain('statistiques de contacts non relevées (55P03) : à refaire par « ANALYZE contacts »')
        ->and($this->sql)->toContain('ANALYZE companies', 'ANALYZE company_tag')->not->toContain('ANALYZE contacts')
        ->and(ivlValides())->toBe([true, true])->and(ivlStats())->toBe(IVL_STATS)
        ->and(DB::selectOne('SHOW statement_timeout')->statement_timeout)->toBe('0');
});

/** La commande de rattrapage : son code de sortie ; `$dit` reçoit ce qu'elle écrit. */
function ivlRattraper(?string &$dit = null): int
{
    ob_start();
    try {
        $code = Artisan::call('crm:listes:poser-index');
        $dit = Artisan::output();

        return $code;
    } finally {
        ob_end_clean();
    }
}

it('une écriture ouverte tient la table : le déploiement continue sans l’index ni les statistiques et le dit, puis la commande rattrape', function () {
    ivlMigration()->down();
    ivlOuvrir($this->tiers, 'LOCK TABLE companies IN ROW EXCLUSIVE MODE');

    $debut = microtime(true);
    $sortie = ivlJouer(ivlMigration(1));
    expect(microtime(true) - $debut)->toBeLessThan(10.0)
        ->and(DB::selectOne('SELECT to_regclass(?) AS i', [IVL_NOTE])->i)->toBeNull()
        ->and($sortie)->toContain('[' . IVL_NOTE . '] NON POSÉ (55P03)', '[' . IVL_FERMEES . '] NON POSÉ (55P03)', 'php artisan crm:listes:poser-index', 'statistiques NON POSÉES')
        // Seules, sans les index, les statistiques ralentissent des lectures : elles attendent.
        ->and(ivlStats())->toBe([])
        ->and(DB::selectOne('SHOW lock_timeout')->lock_timeout)->toBe('0')->and(DB::selectOne('SHOW statement_timeout')->statement_timeout)->toBe('0');

    $this->tiers->exec('ROLLBACK');
    expect(ivlRattraper())->toBe(0)->and(ivlValides())->toBe([true, true])->and(ivlStats())->toBe(IVL_STATS)->and(ivlRattraper())->toBe(0);
});

it('une pose trop longue est coupée net : aucun index à moitié fait, et la relance aboutit', function () {
    ivlMigration()->down();
    ivlOuvrir($this->tiers, 'LOCK TABLE companies IN ROW EXCLUSIVE MODE'); // la pose dure alors plus que `poseMax`, à coup sûr
    $migration = ivlMigration(1);
    $migration->poseMax = '200ms';

    expect(ivlJouer($migration))->toContain('[' . IVL_NOTE . '] NON POSÉ (57014)')
        ->and(DB::table('pg_class')->whereIn('relname', [IVL_NOTE, IVL_FERMEES])->count())->toBe(0);
    $this->tiers->exec('ROLLBACK');
    ivlJouer(ivlMigration());
    expect(ivlValides())->toBe([true, true]);
});

it('un index invalide qu’on ne peut pas reconstruire à temps reste invalide, c’est dit, et la commande le répare', function () {
    ivlInvalider(IVL_NOTE);
    ivlOuvrir($this->tiers, 'LOCK TABLE companies IN ROW EXCLUSIVE MODE');
    expect(ivlJouer(ivlMigration(1)))->toContain('[' . IVL_NOTE . '] NON POSÉ')->not->toContain('[' . IVL_FERMEES . '] NON POSÉ')
        ->and(ivlValides())->toBe([false, true]);

    $this->tiers->exec('ROLLBACK');
    expect(ivlRattraper())->toBe(0)->and(ivlValides())->toBe([true, true]);
});

it('une autre erreur arrête toujours le déploiement', function () {
    ivlMigration()->down();
    DB::statement('ALTER TABLE companies RENAME COLUMN quality_score TO zz_note');
    try {
        expect(fn () => ivlJouer(ivlMigration()))->toThrow(QueryException::class, '42703');
    } finally {
        DB::statement('ALTER TABLE companies RENAME COLUMN zz_note TO quality_score');
    }
});

it('un index posé mais pas encore utilisable retient les statistiques ; la commande les pose ensuite et le dit', function () {
    ivlMigration()->down();
    $this->tiers->exec('BEGIN');
    $this->tiers->query('SELECT pg_current_xact_id()')->fetchAll(); // plus ancienne que l'index, et elle a écrit
    ivlJouer(ivlMigration());
    // L'état que laisse une pose sans `CONCURRENTLY` sur une fiche modifiée sur place (`IndexPasEncoreUtilisableTest` le produit pour de vrai).
    DB::update('UPDATE pg_index SET indcheckxmin = true WHERE indexrelid = to_regclass(?)', [IVL_NOTE]);
    array_map(static fn (string $nom) => DB::statement('DROP STATISTICS IF EXISTS ' . $nom), IVL_STATS);
    $this->sql = [];

    expect(ivlJouer(ivlMigration()))->toContain('[' . IVL_NOTE . '] posé et valide, PAS ENCORE UTILISABLE', 'statistiques NON POSÉES')->not->toContain('[' . IVL_FERMEES . '] posé et valide')
        ->and(ivlValides())->toBe([true, true])->and(ivlStats())->toBe([])
        ->and(ivlPoses($this->sql))->toBe([])->and(implode($this->sql))->not->toContain('ANALYZE');
    expect(ivlRattraper($dit))->toBe(1)->and($dit)->toContain('Posé mais pas encore utilisable : ' . IVL_NOTE)->and(ivlStats())->toBe([]);

    $this->tiers->exec('ROLLBACK');
    // Le drapeau, lui, reste vrai pour toujours : ce n'est pas lui qui décide.
    expect(DB::scalar('SELECT indcheckxmin FROM pg_index WHERE indexrelid = to_regclass(?)', [IVL_NOTE]))->toBeTrue();
    expect(ivlRattraper($dit))->toBe(0)->and($dit)->toContain('Statistiques : posées maintenant')->and(ivlStats())->toBe(IVL_STATS);
    expect(ivlRattraper($dit))->toBe(0)->and($dit)->toContain('Statistiques : déjà là, recalculées');
    DB::statement('REINDEX INDEX ' . IVL_NOTE);
});

it('un nettoyage automatique n’est pas une vieille transaction, une analyse ou une requête l’est', function (string $genre, string $requete, bool $concurremment) {
    ivlMigration()->down();
    // Une relation temporaire passe avant celle du catalogue : la pose y lit l'activité qu'on lui montre.
    DB::statement('CREATE TEMP TABLE pg_stat_activity (datname text, pid int, xact_start timestamptz, backend_type text, state text, query text)');
    try {
        DB::insert("INSERT INTO pg_stat_activity VALUES (current_database(), 0, now() - interval '1 hour', ?, 'active', ?)", [$genre, $requete]);
        $sortie = ivlJouer(ivlMigration());
    } finally {
        DB::statement('DROP TABLE pg_temp.pg_stat_activity');
    }
    expect(ivlPoses($this->sql))->toBe([$concurremment, $concurremment])
        ->and(str_contains($sortie, 'pose sans CONCURRENTLY'))->toBe(! $concurremment);
})->with([
    'VACUUM automatique' => ['autovacuum worker', 'autovacuum: VACUUM public.contacts', true],
    'VACUUM automatique de fond' => ['autovacuum worker', 'autovacuum: VACUUM public.contacts (to prevent wraparound)', true],
    'VACUUM ANALYZE automatique' => ['autovacuum worker', 'autovacuum: VACUUM ANALYZE public.contacts', false],
    'ANALYZE automatique' => ['autovacuum worker', 'autovacuum: ANALYZE public.contacts', false],
    'une requête qui cite ce texte' => ['client backend', 'autovacuum: VACUUM public.contacts', false],
    'une autre transaction' => ['client backend', 'SELECT 1', false],
]);
