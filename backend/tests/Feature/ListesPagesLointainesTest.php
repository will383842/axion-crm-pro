<?php

/**
 * PAGES LOINTAINES DES LISTES « CONTACTS » ET « ENTREPRISES » (1,3 M de contacts, 4,4 M de fiches en production).
 *
 * Mesuré : passé la page 100, PostgreSQL cessait de suivre l'index et triait toute la table, puis comparait chaque contact à
 * toutes les fermées ; le délai SQL tombait et la page revenait VIDE. Ces essais tiennent le PLAN (jamais une durée), les
 * LIGNES (les mêmes, dans le même ordre, sans trou ni répétition) et l'aveu quand le total est inconnu. Données inventées.
 */

use App\Models\User;
use App\Models\Workspace;
use App\Support\DelaiRequeteSql;
use App\Support\WorkspaceContext;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    Cache::flush();
    [$this->espace, $this->autre] = array_map(fn (string $slug): string => Workspace::create([
        'id' => (string) Str::uuid(), 'slug' => $slug, 'name' => $slug, 'settings' => [],
    ])->id, ['ws-lointaines', 'ws-lointaines-autre']);
    $this->actingAs(accorderLectureEspace(User::create([
        'id' => (string) Str::uuid(), 'email' => 'lointaines@example.test', 'name' => 'U',
        'password_hash' => Hash::make('PasswordTest12345!'),
        'current_workspace_id' => $this->espace, 'first_login_completed_at' => now(),
    ])));
});

/** Vingt fiches (une sur cinq fermée) et `$n` contacts répartis, plus un contact sur neuf dans l'autre espace. */
function plJeu(string $espace, string $autre, int $n): void
{
    // Sans les déclencheurs de score : ils recalculent celui posé ici et réécrivent la fiche à chaque contact inséré.
    DB::statement('SET LOCAL session_replication_role = replica');
    foreach ([$espace => 100000000, $autre => 200000000] as $ws => $siren) {
        DB::insert("INSERT INTO companies (workspace_id, siren, denomination, quality_score, insee_ferme_le)
            SELECT ?::uuid, (?::int + g)::text, 'Société inventée ' || g, g, CASE WHEN g % 5 = 0 THEN DATE '2026-01-01' END
              FROM generate_series(1, 20) g", [$ws, $siren]);
    }
    DB::insert("WITH f AS (SELECT id, workspace_id, row_number() OVER (PARTITION BY workspace_id ORDER BY id) AS rang FROM companies)
        INSERT INTO contacts (workspace_id, company_id, last_name, first_name)
        SELECT f.workspace_id, f.id, 'Inventé ' || g, 'P' || g
          FROM generate_series(1, ?::int) g
          JOIN f ON f.rang = 1 + g % 20 AND f.workspace_id = CASE WHEN g % 9 = 0 THEN ?::uuid ELSE ?::uuid END
         ORDER BY g", [$n, $autre, $espace]);
    DB::statement('SET LOCAL session_replication_role = origin');
}

/** @return list<int> l'ordre attendu, calculé ici sans la condition de l'application */
function plAttendus(string $espace, bool $fermees = false): array
{
    return DB::table('contacts')->join('companies', 'companies.id', '=', 'contacts.company_id')
        ->where('contacts.workspace_id', $espace)->whereNull('contacts.deleted_at')
        ->when(! $fermees, static fn ($q) => $q->whereNull('companies.insee_ferme_le'))
        ->pluck('contacts.id')->map(static fn ($id): int => (int) $id)->sortDesc()->values()->all();
}

/** Le plan réel de la lecture de page, relevé sous les réglages en vigueur au moment où elle s'exécute. */
function plPlan(string $table, callable $appel): string
{
    $plan = '';
    $releve = false;
    DB::listen(static function (QueryExecuted $q) use (&$plan, &$releve, $table): void {
        if (! $releve && str_contains($q->sql, 'from "' . $table . '"') && preg_match('/order by .* desc limit/', $q->sql) === 1) {
            $releve = true;
            $plan = implode("\n", array_column(DB::select('EXPLAIN ' . $q->sql, $q->bindings), 'QUERY PLAN')) . "\njit=" . DB::scalar('SHOW jit');
        }
    });
    $appel();

    return $plan;
}

test('contacts : de la première à la dernière page, aucune ligne perdue ni répétée, dans les deux formes de lecture', function () {
    plJeu($this->espace, $this->autre, 14700);
    $attendus = plAttendus($this->espace);
    // Le jeu dépasse le seuil où la lecture change de forme.
    expect(count($attendus))->toBeGreaterThan(10_100);
    $pages = array_chunk($attendus, 100);

    foreach ([1, 2, 99, 100, 101, 102, count($pages)] as $page) {
        $r = $this->getJson('/api/v1/contacts?per_page=100&page=' . $page)->assertOk();
        expect(array_column($r->json('data'), 'id'))->toBe($pages[$page - 1])
            ->and($r->json('meta.total'))->toBe(count($attendus))
            ->and($r->json('meta.last_page'))->toBe(count($pages))
            ->and($r->json('meta.current_page'))->toBe($page);
    }
    $toutes = plAttendus($this->espace, fermees: true);
    $r = $this->getJson('/api/v1/contacts?per_page=100&page=110&fermees=inclure')->assertOk();
    expect(array_column($r->json('data'), 'id'))->toBe(array_slice($toutes, 10900, 100));
});

test('contacts : la page suit l’index sans trier, et ne compare jamais un contact à toutes les fermées', function (int $page, string $fermees) {
    plJeu($this->espace, $this->autre, 60);
    $plan = plPlan('contacts', fn () => $this->getJson("/api/v1/contacts?per_page=100&page={$page}&fermees={$fermees}")->assertOk());

    expect($plan)->toContain('idx_contacts_ws_id_desc')->not->toContain('Sort')->not->toContain('Seq Scan on contacts')->not->toContain('Anti Join')->toContain('jit=off');
    // Les réglages de cette lecture ne débordent pas sur les suivantes.
    expect(DB::scalar('SHOW enable_sort') . DB::scalar('SHOW enable_seqscan') . DB::scalar('SHOW enable_bitmapscan'))->toBe('ononon');
})->with([[1, ''], [60, ''], [150, ''], [150, 'inclure']]);

test('contacts : une page lointaine filtrée ne compare pas non plus chaque contact à toutes les fermées', function () {
    plJeu($this->espace, $this->autre, 60);
    $plan = plPlan('contacts', fn () => $this->getJson('/api/v1/contacts?per_page=100&page=60&filter[last_name]=inv')->assertOk());

    expect($plan)->toContain('hashed SubPlan')->not->toContain('Anti Join');
});

test('entreprises : la page suit l’index du score sans trier la table', function () {
    plJeu($this->espace, $this->autre, 1);
    $plan = plPlan('companies', fn () => $this->getJson('/api/v1/companies?per_page=100&page=150&vue=liste')->assertOk());
    expect($plan)->toContain('idx_companies_workspace_score')->not->toContain('Sort')->not->toContain('Seq Scan on companies')->not->toContain('Gather');

    $r = $this->getJson('/api/v1/companies?per_page=5&page=2&vue=liste')->assertOk();
    expect(array_column($r->json('data'), 'quality_score'))->toBe([13, 12, 11, 9, 8]);
});

test('contacts : un comptage trop long laisse partir la page, total inconnu et jamais zéro ; une lecture ratée se dit', function () {
    plJeu($this->espace, $this->autre, 60);
    $attendus = plAttendus($this->espace);
    $motif = '/^select count\(\*\).*from "contacts"/i';
    DB::connection()->beforeExecuting(static function (string $sql, array $valeurs) use (&$motif): void {
        if ($motif !== null && preg_match($motif, $sql) === 1) {
            throw new QueryException('pgsql', $sql, $valeurs, new class('canceling statement due to statement timeout') extends PDOException
            {
                protected $code = DelaiRequeteSql::SQLSTATE_ANNULEE;
            });
        }
    });

    $r = $this->getJson('/api/v1/contacts?per_page=10')->assertOk();
    expect(array_column($r->json('data'), 'id'))->toBe(array_slice($attendus, 0, 10))
        ->and($r->json('meta.total'))->toBeNull()->and($r->json('meta.suite'))->toBeTrue()->and($r->json('meta.a_relire'))->toBeTrue();

    $motif = '/^select "contacts"."id"/';
    $r = $this->getJson('/api/v1/contacts?per_page=10&page=3')->assertOk();
    expect($r->json('meta.degraded'))->toBeTrue()->and($r->json('meta.total'))->toBeNull()->and($r->json('meta.current_page'))->toBe(3);

    $motif = null;
    WorkspaceContext::clear();
    app(DeferredCallbackCollection::class)->invoke();
    $this->getJson('/api/v1/contacts?per_page=10')->assertJsonPath('meta.total', count($attendus));
});

test('contacts : filtrée ou triée, la page 1 lit les fermées une seule fois, jamais la fiche de chaque contact parcouru', function (string $demande) {
    plJeu($this->espace, $this->autre, 60);
    // Le défaut ne se voit pas aux lignes rendues : la fiche était relue pour chaque contact qui passe le filtre, avant le tri.
    $plan = plPlan('contacts', fn () => $this->getJson('/api/v1/contacts?per_page=50&page=1&' . $demande)->assertOk()->assertJsonMissingPath('meta.degraded'));

    expect($plan)->toContain('hashed SubPlan')->not->toContain('Anti Join')->toContain('jit=off');
    expect(DB::scalar('SHOW jit'))->toBe('on');
})->with([
    'joignabilité' => 'filter[joignabilite]=sans_contact', 'pays' => 'filter[country_code]=FR', 'tri par nom' => 'sort=last_name',
    'tri par date' => 'sort=-created_at', 'filtre et tri' => 'filter[joignabilite]=sans_contact&sort=email_score',
]);

test('contacts : la lecture de la page ne rallume pas la compilation à la volée pour la suite de la requête', function (string $demande) {
    plJeu($this->espace, $this->autre, 60);
    $jit = null;
    DB::listen(static function (QueryExecuted $q) use (&$jit): void {
        if ($jit === null && preg_match('/^select \* from "contacts".*"id" in \(/', $q->sql) === 1) {
            $jit = DB::scalar('SHOW jit');
        }
    });
    $this->getJson('/api/v1/contacts?per_page=10' . $demande)->assertOk()->assertJsonMissingPath('meta.degraded');

    expect($jit)->toBe('off');
})->with(['sans filtre' => '', 'triée' => '&sort=last_name']);

test('contacts : triés sur une valeur que beaucoup partagent, aucune ligne répétée ni sautée d’une page à l’autre', function (string $tri) {
    plJeu($this->espace, $this->autre, 300);
    DB::table('contacts')->update(['last_name' => 'Homonyme', 'email_score' => 50, 'created_at' => '2026-01-01 00:00:00']);
    $lus = [];
    foreach (range(1, 9) as $page) {
        $lus = [...$lus, ...array_column($this->getJson("/api/v1/contacts?per_page=25&page={$page}&sort={$tri}")->json('data'), 'id')];
    }

    expect($lus)->toBe(plAttendus($this->espace));
})->with(['last_name', '-email_score', 'created_at']);

test('entreprises : une lecture ratée se dit, avec la vraie page et un total inconnu', function () {
    DB::connection()->beforeExecuting(static function (string $sql): void {
        if (str_starts_with($sql, 'select "companies"."id"')) {
            throw new RuntimeException('panne inventée');
        }
    });

    $r = $this->getJson('/api/v1/companies?per_page=10&page=7&vue=liste')->assertOk()->assertJsonPath('degraded', true);
    expect($r->json('meta'))->toBe(['total' => null, 'per_page' => 10, 'current_page' => 7, 'last_page' => null, 'degraded' => true]);
});
