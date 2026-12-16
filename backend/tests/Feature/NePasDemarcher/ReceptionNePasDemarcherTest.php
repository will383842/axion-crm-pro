<?php

use App\Support\WorkspaceContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
 * V2-38 / V2-39 — table des entreprises à ne pas démarcher et réception signée. Données fictives (SIREN d'exemple).
 */
uses(TestCase::class, RefreshDatabase::class);

const NPD_SECRET = 'secret-de-test-npd-aaaabbbbccccddddeeeeffff0000';
const NPD_ROUTE = '/api/internal/ne-pas-demarcher';

beforeEach(function () {
    $this->ws = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $this->ws, 'name' => 'Npd', 'slug' => 'npd-' . substr($this->ws, 0, 8), 'created_at' => now(), 'updated_at' => now()]);
    config([
        'crm.ingest.hmac_secret' => NPD_SECRET,
        'crm.ingest.max_clock_skew_seconds' => 300,
        'crm.ingest.replay_store' => 'array',
        'crm.ingest.business_workspace' => 'npd-' . substr($this->ws, 0, 8),
        'crm.ne_pas_demarcher.enabled' => true,
    ]);
});

function npdAppel(string $corps, ?string $secret = NPD_SECRET, ?string $ts = null)
{
    $ts ??= (string) time();

    return test()->call('POST', NPD_ROUTE, [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_SITE_TIMESTAMP' => $ts,
        'HTTP_X_SITE_SIGNATURE' => hash_hmac('sha256', $ts . '.' . $corps, (string) $secret),
    ], $corps);
}

function npdLignes(string $ws): int
{
    return (int) WorkspaceContext::run($ws, fn () => DB::table('entreprises_ne_pas_demarcher')->where('workspace_id', $ws)->count());
}

test('V2-39 drapeau fermé : 503 et rien n\'est écrit', function () {
    config(['crm.ne_pas_demarcher.enabled' => false]);
    npdAppel('{"entreprises":[{"siren":"123456782"}]}')->assertStatus(503)->assertJson(['error' => 'canal_ferme']);
    expect(npdLignes($this->ws))->toBe(0);
});

test('V2-39 signature fausse : 401, avant le drapeau', function () {
    config(['crm.ne_pas_demarcher.enabled' => false]);
    npdAppel('{"entreprises":[{"siren":"123456782"}]}', 'autre-secret')->assertStatus(401);
});

test('V2-39 reçoit SIREN, SIRET et date de fin ; la réponse compte les lignes', function () {
    npdAppel('{"entreprises":[{"siren":"123456782","fin_le":"2027-06-30"},{"siret":"12345678200011"}]}')
        ->assertOk()->assertJson(['recues' => 2, 'ajoutees' => 2]);
    $l = WorkspaceContext::run($this->ws, fn () => DB::table('entreprises_ne_pas_demarcher')->orderBy('siret')->get());
    expect($l)->toHaveCount(2)->and(trim((string) $l[0]->siren))->toBe('123456782');
});

test('V2-39 la même déclaration reçue deux fois n\'écrit qu\'une ligne', function () {
    $corps = '{"entreprises":[{"siren":"123456782","fin_le":"2027-06-30"}]}';
    npdAppel($corps, NPD_SECRET, (string) (time() - 1))->assertOk()->assertJson(['ajoutees' => 1]);
    npdAppel($corps)->assertOk()->assertJson(['ajoutees' => 0]);
    expect(npdLignes($this->ws))->toBe(1);
});

test('V2-39 contrat strict : aucun motif, aucun champ inconnu, formats fermés', function (string $corps) {
    npdAppel($corps)->assertStatus(422);
    expect(npdLignes($this->ws))->toBe(0);
})->with([
    'motif' => ['{"entreprises":[{"siren":"123456782","motif":"x"}]}'],
    'champ racine inconnu' => ['{"entreprises":[{"siren":"123456782"}],"motif":"x"}'],
    'siren trop court' => ['{"entreprises":[{"siren":"1234"}]}'],
    'siret d\'un autre siren' => ['{"entreprises":[{"siren":"123456782","siret":"99999999900011"}]}'],
    'date impossible' => ['{"entreprises":[{"siren":"123456782","fin_le":"2027-02-30"}]}'],
    'liste vide' => ['{"entreprises":[]}'],
]);

test('V2-38 la table est en ajout seul (UPDATE, DELETE, TRUNCATE refusés) et n\'a aucune colonne de motif', function () {
    npdAppel('{"entreprises":[{"siren":"123456782"}]}')->assertOk();
    foreach (['UPDATE entreprises_ne_pas_demarcher SET fin_le = now()', 'DELETE FROM entreprises_ne_pas_demarcher', 'TRUNCATE entreprises_ne_pas_demarcher'] as $sql) {
        DB::statement('SAVEPOINT s');
        expect(fn () => DB::statement($sql))->toThrow(QueryException::class);
        DB::statement('ROLLBACK TO SAVEPOINT s');
    }
    $colonnes = array_map(static fn ($c) => $c->column_name, DB::select("SELECT column_name FROM information_schema.columns WHERE table_name = 'entreprises_ne_pas_demarcher'"));
    expect($colonnes)->not->toContain('motif')->and(npdLignes($this->ws))->toBe(1);
});

test('V2-38 RLS : un autre espace ne voit rien', function () {
    npdAppel('{"entreprises":[{"siren":"123456782"}]}')->assertOk();
    $autre = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $autre, 'name' => 'Autre', 'slug' => 'autre-' . substr($autre, 0, 8), 'created_at' => now(), 'updated_at' => now()]);
    DB::transaction(function () use ($autre) {
        WorkspaceContext::set($autre);
        DB::statement('SET LOCAL ROLE "' . str_replace('"', '""', (string) config('database.connections.pgsql_app.username')) . '"');
        expect(DB::table('entreprises_ne_pas_demarcher')->count())->toBe(0);
    });
    WorkspaceContext::clear();
});
