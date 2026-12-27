<?php

use App\Models\User;
use App\Support\LectureParIndex;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/*
 * UN INDEX VALIDE N'EST PAS TOUJOURS UTILISABLE. Posé sans `CONCURRENTLY` sur une table dont une fiche vient d'être modifiée sur place
 * (chaîne HOT rompue), il porte `indcheckxmin` : PostgreSQL l'ignore tant qu'une transaction ayant écrit AVANT lui reste ouverte.
 * Joué avec DEUX vraies connexions, hors de la transaction de `RefreshDatabase` ; tout ce qui est écrit est retiré à la fin.
 */
const IPU_NOTE = 'idx_companies_ws_note_id';

beforeEach(function () {
    DB::rollBack();
    expect(DB::transactionLevel())->toBe(0);
    Cache::flush();
    $this->espace = F::espace('zz-index');
    $this->ids = [];
    foreach ([10, 90, 50, 90] as $note) {
        $this->ids[] = F::fiche($this->espace, 'Société inventée', ['address' => 'avant']);
        ipuSansDeclencheur(fn () => DB::table('companies')->where('id', end($this->ids))->update(['quality_score' => $note]));
    }
    $c = config('database.connections.pgsql');
    $this->tiers = new PDO(sprintf('pgsql:host=%s;port=%s;dbname=%s', $c['host'], $c['port'], $c['database']), $c['username'], $c['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
});

afterEach(function () {
    $this->tiers = null; // PDO fermé : PostgreSQL annule sa transaction
    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
    DB::table('companies')->where('workspace_id', $this->espace)->delete();
    DB::table('workspaces')->where('id', $this->espace)->delete();
    ipuReposer();
});

/** Les déclencheurs changeraient `updated_at`, indexée : la modification ne se ferait plus sur place. */
function ipuSansDeclencheur(Closure $corps): void
{
    DB::statement('SET session_replication_role = replica');
    $corps();
    DB::statement('RESET session_replication_role');
}

function ipuReposer(): void
{
    DB::statement('DROP INDEX IF EXISTS ' . IPU_NOTE);
    DB::statement('CREATE INDEX ' . IPU_NOTE . ' ON companies (workspace_id, quality_score DESC, id DESC) INCLUDE (insee_ferme_le) WHERE deleted_at IS NULL');
}

/** @return array{sql: string, plan: string, ids: list<int>} la première lecture de la liste Entreprises, son plan réel et sa réponse */
function ipuListe(string $espace): array
{
    DB::beginTransaction();
    test()->seed(PermissionsAndRolesSeeder::class);
    test()->actingAs(accorderLectureEspace(User::create([
        'id' => (string) Str::uuid(), 'email' => Str::random(8) . '@example.test', 'name' => 'U', 'password_hash' => 'x',
        'current_workspace_id' => $espace, 'first_login_completed_at' => now(),
    ])));
    $vu = ['sql' => '', 'plan' => ''];
    DB::listen(function ($q) use (&$vu): void {
        if ($vu['sql'] === '' && preg_match('/^select "companies"\."id" from "companies" .* limit /', $q->sql) === 1) {
            $vu['sql'] = $q->sql;
            $vu['plan'] = implode("\n", array_column(DB::select('EXPLAIN ' . $q->sql, $q->bindings), 'QUERY PLAN'));
        }
    });
    $r = test()->getJson('/api/v1/companies?per_page=3&vue=liste')->assertOk()->assertJsonMissingPath('degraded');
    DB::rollBack();

    return $vu + ['ids' => array_column($r->json('data'), 'id')];
}

it('une transaction plus ancienne a écrit : la liste passe par le repli ; elle finit, l’index sert', function () {
    $this->tiers->exec('BEGIN');
    $this->tiers->exec("INSERT INTO workspaces (id, slug, name) VALUES (gen_random_uuid(), 'zz-tiers', 'zz')");
    ipuSansDeclencheur(fn () => DB::table('companies')->where('id', $this->ids[0])->update(['address' => 'après']));
    ipuReposer();
    $etat = DB::selectOne('SELECT indisvalid AS valide, indcheckxmin AS differe FROM pg_index WHERE indexrelid = to_regclass(?)', [IPU_NOTE]);
    expect($etat->valide)->toBeTrue()->and($etat->differe)->toBeTrue('le banc ne reproduit plus la chaîne HOT rompue');

    $pendant = ipuListe($this->espace);
    expect(LectureParIndex::pret(IPU_NOTE))->toBeFalse()
        ->and($pendant['sql'])->toContain('order by "quality_score" desc limit') // le repli : l'ordre que l'ancien index sert
        ->and($pendant['plan'])->toContain('idx_companies_workspace_score')->not->toContain('Sort')
        ->and($pendant['ids'])->toHaveCount(3)->and($pendant['ids'][2])->toBe($this->ids[2]);

    $this->tiers->exec('ROLLBACK');
    $apres = ipuListe($this->espace);
    expect(LectureParIndex::pret(IPU_NOTE))->toBeTrue()
        ->and($apres['sql'])->toContain('"companies"."id" desc limit')
        ->and($apres['plan'])->toContain(IPU_NOTE)->not->toContain('Sort')
        ->and($apres['ids'])->toBe([$this->ids[3], $this->ids[1], $this->ids[2]]);
});

it('la réponse est celle du planificateur, quelle que soit la transaction ouverte', function (string $ouverture, bool $avant) {
    $ouvrir = function () use ($ouverture): void {
        $this->tiers->exec('BEGIN ISOLATION LEVEL REPEATABLE READ');
        $this->tiers->query($ouverture)->fetchAll();
    };
    $avant ? $ouvrir() : null;
    $garde = $avant ? null : DB::connection('pgsql_owner'); // l'ancienne version de la fiche doit rester visible de quelqu'un
    $garde?->beginTransaction();
    $garde?->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $garde?->select('SELECT count(*) FROM migrations');
    ipuSansDeclencheur(fn () => DB::table('companies')->where('id', $this->ids[0])->update(['address' => 'après']));
    ipuReposer();
    expect(DB::selectOne('SELECT indcheckxmin AS differe FROM pg_index WHERE indexrelid = to_regclass(?)', [IPU_NOTE])->differe)->toBeTrue();
    $avant ? null : $ouvrir();

    $plan = DB::transaction(function (): string {
        DB::statement('SET LOCAL enable_seqscan = off');
        DB::statement('SET LOCAL enable_bitmapscan = off');
        DB::statement('SET LOCAL enable_sort = off');
        DB::statement('SET LOCAL enable_incremental_sort = off');

        return implode("\n", array_column(DB::select('EXPLAIN SELECT id FROM companies WHERE workspace_id = ? AND deleted_at IS NULL ORDER BY quality_score DESC, id DESC LIMIT 3', [$this->espace]), 'QUERY PLAN'));
    });
    $sert = str_contains($plan, IPU_NOTE);
    $garde?->rollBack();

    expect($sert)->toBe(! ($avant && str_contains($ouverture, 'xact_id')))->and(LectureParIndex::pret(IPU_NOTE))->toBe($sert);
})->with([
    'plus ancienne, a écrit' => ['SELECT pg_current_xact_id()', true],
    'plus ancienne, lit seulement' => ['SELECT count(*) FROM migrations', true],
    'plus récente, a écrit' => ['SELECT pg_current_xact_id()', false],
]);

it('un index absent ou invalide n’est pas prêt', function () {
    expect(LectureParIndex::pret('idx_qui_n_existe_pas'))->toBeFalse()->and(LectureParIndex::pret(IPU_NOTE))->toBeTrue();
    DB::update('UPDATE pg_index SET indisvalid = false WHERE indexrelid = to_regclass(?)', [IPU_NOTE]);
    expect(LectureParIndex::pret(IPU_NOTE))->toBeFalse();
});
