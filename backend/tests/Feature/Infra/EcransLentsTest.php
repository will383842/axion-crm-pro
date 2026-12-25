<?php

/**
 * 24/12/2026 — ÉCRANS LENTS ET FAUX ZÉROS (plus de 4 M de fiches, plus de 5 000 étiquettes).
 *
 * Gardes côté serveur :
 *   - un comptage trop long ne retient pas l'écran : la page part, le total vaut `null` (inconnu), jamais 0, et le calcul
 *     complet se fait après la réponse ;
 *   - les étiquettes donnent leurs VRAIS nombres, se paginent et se cherchent ;
 *   - la vue d'ensemble des collectes rend la vraie date connue, sinon rien ;
 *   - rien ne passe d'un espace à l'autre.
 *
 * Le dépassement est SIMULÉ avant l'exécution (même code d'état que Postgres) : un vrai dépassement avorterait la
 * transaction du test. Fixtures FICTIVES (dépôt public).
 */

use App\Crm\Collecte\RegistreCollectes;
use App\Http\Controllers\Api\CompaniesController;
use App\Http\Controllers\Api\TagsController;
use App\Models\User;
use App\Support\ChiffreLent;
use App\Support\DelaiRequeteSql;
use App\Support\WorkspaceContext;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/** @return array{0: string, 1: User} */
function elEspace(): array
{
    $espace = (string) Str::uuid();
    DB::table('workspaces')->insert([
        'id' => $espace, 'slug' => 'zz-el-' . substr(str_replace('-', '', $espace), 0, 10), 'name' => 'ZZ lents',
        'settings' => '{}', 'cost_cap_eur' => 100, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $user = User::create([
        'id' => (string) Str::uuid(), 'email' => Str::uuid() . '@example.test', 'name' => 'ZZ',
        'password_hash' => Hash::make('PasswordTest12345!'), 'current_workspace_id' => $espace, 'first_login_completed_at' => now(),
    ]);
    app(PermissionRegistrar::class)->setPermissionsTeamId($espace);
    $user->assignRole('owner');

    return [$espace, $user];
}

/** @param  array<string, mixed>  $plus */
function elFiche(string $espace, string $nom, array $plus = []): int
{
    return (int) DB::table('companies')->insertGetId($plus + [
        'workspace_id' => $espace, 'siren' => '9' . str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT),
        'denomination' => $nom, 'created_at' => now(), 'updated_at' => now(),
    ]);
}

/** @param  array<string, mixed>  $plus */
function elEtiquette(string $espace, string $slug, string $nom, array $plus = []): int
{
    return (int) DB::table('tags')->insertGetId($plus + [
        'workspace_id' => $espace, 'slug' => $slug, 'name' => $nom, 'category' => 'custom', 'kind' => 'manual',
        'created_at' => now(), 'updated_at' => now(),
    ]);
}

/** Tant que `$pendant` tourne, toute requête reconnue par `$motif` « dépasse » son délai, comme le dirait Postgres. */
function elEnDepassement(string $motif, callable $pendant): mixed
{
    $actif = true;
    DB::connection()->beforeExecuting(static function (string $sql, array $valeurs) use (&$actif, $motif): void {
        if ($actif && preg_match($motif, $sql) === 1) {
            $cause = new class('canceling statement due to statement timeout') extends PDOException
            {
                protected $code = DelaiRequeteSql::SQLSTATE_ANNULEE;
            };
            throw new QueryException('pgsql', $sql, $valeurs, $cause);
        }
    });
    try {
        return $pendant();
    } finally {
        $actif = false;
    }
}

/** Joue ce qui part après la réponse, contexte d'espace retiré comme en production. */
function elApresLaReponse(): void
{
    WorkspaceContext::clear();
    app(DeferredCallbackCollection::class)->invoke();
}

beforeEach(function () {
    Cache::flush();
    config(['crm.console_v2' => true]);
    $this->seed(PermissionsAndRolesSeeder::class);
    [$this->espace, $this->user] = elEspace();
    $this->actingAs($this->user);
});

test('entreprises : un comptage trop long laisse partir la page, total inconnu et jamais zéro ; il est juste ensuite', function () {
    foreach (['A', 'B', 'C'] as $n) {
        elFiche($this->espace, "ZZ {$n}");
    }

    $r = elEnDepassement('/count\(\*\).*from "companies"/i', fn () => $this->getJson('/api/v1/companies?per_page=2&vue=liste')->assertOk());
    expect($r->json('data'))->toHaveCount(2)
        ->and($r->json('meta'))->toBe(['total' => null, 'per_page' => 2, 'current_page' => 1, 'last_page' => null, 'suite' => true, 'calcule_le' => null, 'a_relire' => true]);

    elApresLaReponse();
    $r = $this->getJson('/api/v1/companies?per_page=2&vue=liste')->assertOk();
    expect($r->json('meta.total'))->toBe(3)->and($r->json('meta.last_page'))->toBe(2);
});

test('passages et fédérations : même règle', function () {
    DB::table('scraper_runs')->insert(['workspace_id' => $this->espace, 'source' => 'zz', 'status' => 'success', 'created_at' => now(), 'updated_at' => now()]);
    $fiche = elFiche($this->espace, 'ZZ Fédération', ['entity_nature' => 'federation']);
    DB::table('federations')->insert(['company_id' => $fiche, 'workspace_id' => $this->espace, 'famille' => 'ordre', 'niveau' => 'national', 'pertinence' => 'haute', 'contactabilite' => 'aucun_contact']);

    elEnDepassement('/^select count\(\*\) as aggregate/i', function (): void {
        $this->getJson('/api/v1/scraper-runs')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('meta.total', null)->assertJsonPath('meta.suite', false);
        $this->getJson('/api/v1/federations')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('meta.total', null)->assertJsonPath('meta.suite', false);
    });

    elApresLaReponse();
    $this->getJson('/api/v1/scraper-runs')->assertJsonPath('meta.total', 1);
    $this->getJson('/api/v1/federations')->assertJsonPath('meta.total', 1);
});

test('pastilles des contacts, pays et santé du système : « calcul en cours », sans aucun chiffre', function () {
    elFiche($this->espace, 'ZZ');

    elEnDepassement('/from "companies"/i', function (): void {
        $this->getJson('/api/v1/crm/contacts-hub/counts')->assertOk()
            ->assertJson(['total' => null, 'by_relation_type' => null, 'by_lifecycle_stage' => null, 'calcul_en_cours' => true]);
        $this->getJson('/api/v1/companies/pays')->assertOk()->assertExactJson(['data' => [], 'calcul_en_cours' => true]);
        $this->getJson('/api/v1/observability/summary')->assertOk()->assertExactJson(['data' => null, 'calcul_en_cours' => true]);
    });

    elApresLaReponse();
    $this->getJson('/api/v1/crm/contacts-hub/counts')->assertJsonPath('total', 1);
    $this->getJson('/api/v1/companies/pays')->assertExactJson(['data' => [['code' => 'FR', 'count' => 1]]]);
    expect($this->getJson('/api/v1/observability/summary')->json('data.calcule_le'))->toBeString();
});

test('une panne n est pas un dépassement : elle ne se déguise pas en « calcul en cours »', function () {
    DB::connection()->beforeExecuting(static function (string $sql): void {
        if (preg_match('/count\(\*\).*from "companies"/i', $sql) === 1) {
            throw new RuntimeException('panne fictive');
        }
    });
    $this->getJson('/api/v1/companies/pays')->assertStatus(500);
    $r = $this->getJson('/api/v1/companies')->assertOk();
    expect($r->json('degraded'))->toBeTrue()->and($r->json('meta.total'))->toBeNull();
});

test('un second écran ouvert pendant le calcul ne relance pas le même comptage', function () {
    elFiche($this->espace, 'ZZ');
    $verrou = Cache::lock('crm:chiffre-lent:verrou:crm:hub:counts:v1:' . $this->espace, 60);
    $verrou->get();
    $lectures = 0;
    DB::listen(static function ($q) use (&$lectures): void {
        $lectures += str_contains($q->sql, 'relation_type, lifecycle_stage, count') ? 1 : 0;
    });
    $this->getJson('/api/v1/crm/contacts-hub/counts')->assertOk()->assertJsonPath('total', null);
    expect($lectures)->toBe(0);
});

test('pays : la France comptée par différence reste exacte, et l ordre ne change pas', function () {
    foreach (['FR', 'FR', 'BE', 'CH'] as $i => $pays) {
        elFiche($this->espace, "ZZ {$i}", ['country_code' => $pays]);
    }
    elFiche($this->espace, 'ZZ corbeille', ['country_code' => 'BE', 'deleted_at' => now()]);
    [$autre] = elEspace();
    elFiche($autre, 'ZZ ailleurs', ['country_code' => 'RO']);

    $this->getJson('/api/v1/companies/pays')->assertOk()->assertExactJson(['data' => [
        ['code' => 'FR', 'count' => 2], ['code' => 'BE', 'count' => 1], ['code' => 'CH', 'count' => 1],
    ]]);
});

test('fédérations : la page lue par groupes est la même que la liste entière triée, fiches à la corbeille comprises', function () {
    $noms = ['haute' => ['national' => 3, 'local' => 2], 'moyenne' => ['regional' => 3], 'faible' => ['departemental' => 4]];
    foreach (array_reverse($noms) as $pertinence => $niveaux) {
        foreach ($niveaux as $niveau => $nombre) {
            foreach (range($nombre, 1) as $i) {
                $id = elFiche($this->espace, "ZZ {$pertinence} {$niveau} {$i}", ['entity_nature' => 'federation', 'deleted_at' => $pertinence === 'haute' && $i === 1 ? now() : null]);
                DB::table('federations')->insert(['company_id' => $id, 'workspace_id' => $this->espace, 'famille' => 'ordre', 'niveau' => $niveau, 'pertinence' => $pertinence, 'contactabilite' => 'aucun_contact']);
            }
        }
    }
    $attendu = [
        'ZZ haute national 2', 'ZZ haute national 3', 'ZZ haute local 2', 'ZZ moyenne regional 1', 'ZZ moyenne regional 2',
        'ZZ moyenne regional 3', 'ZZ faible departemental 1', 'ZZ faible departemental 2', 'ZZ faible departemental 3', 'ZZ faible departemental 4',
    ];
    foreach ([1, 2, 3, 4, 10, 50] as $parPage) {
        $lus = [];
        for ($page = 1; $page <= (int) ceil(10 / $parPage); $page++) {
            $r = $this->getJson("/api/v1/federations?page={$page}&per_page={$parPage}")->assertOk();
            $lus = [...$lus, ...array_column($r->json('data'), 'denomination')];
            expect($r->json('meta.suite'))->toBe($page * $parPage < 10)->and($r->json('meta.total'))->toBe(10);
        }
        expect($lus)->toBe($attendu);
    }
});

test('étiquettes : les vrais nombres de tout l espace, par nature et par rubrique, quelle que soit la page', function () {
    $lignes = [];
    foreach (range(1, 5010) as $i) {
        $lignes[] = ['workspace_id' => $this->espace, 'slug' => "zz-a-{$i}", 'name' => "ZZ auto {$i}", 'category' => 'custom', 'kind' => 'auto', 'created_at' => now(), 'updated_at' => now()];
    }
    foreach (array_chunk($lignes, 1000) as $lot) {
        DB::table('tags')->insert($lot);
    }
    elEtiquette($this->espace, 'zz-m', 'ZZ à la main', ['category' => 'sector']);
    elEtiquette($this->espace, 'zz-ia', 'ZZ proposée', ['category' => 'ia', 'kind' => 'llm']);
    [$autre] = elEspace();
    elEtiquette($autre, 'zz-ailleurs', 'ZZ ailleurs');

    $r = $this->getJson('/api/v1/tags?per_page=50&page=2')->assertOk();
    expect($r->json('data'))->toHaveCount(50)
        ->and($r->json('meta.total'))->toBe(5012)
        ->and($r->json('meta.last_page'))->toBe(101)
        ->and($r->json('meta.par_nature'))->toBe(['auto' => 5010, 'manual' => 1, 'llm' => 1])
        ->and($r->json('meta.par_rubrique'))->toEqual(['custom' => 5010, 'sector' => 1, 'ia' => 1]);

    $this->getJson('/api/v1/tags?per_page=50&kind=manual')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.slug', 'zz-m')->assertJsonPath('meta.total', 1)->assertJsonPath('meta.par_nature.auto', 5010);

    // Sans pagination, la borne se DIT, et le total reste le vrai.
    $r = $this->getJson('/api/v1/tags')->assertOk();
    expect($r->json('data'))->toHaveCount(TagsController::LIMITE_LISTE)->and($r->json('meta.tronquee'))->toBeTrue()->and($r->json('meta.total'))->toBe(5012);
});

test('étiquettes : la recherche de la fiche rend quelques posables, sans compter les fiches ; jokers pris au mot', function () {
    elEtiquette($this->espace, 'zz-libre', 'ZZ Salon 50%');
    elEtiquette($this->espace, 'zz-verrou', 'ZZ Salon verrouillé', ['is_locked' => true]);
    elEtiquette($this->espace, 'src:zz', 'ZZ Salon provenance');
    elEtiquette($this->espace, 'zz-autre', 'ZZ Salon 50 fiches');
    [$autre] = elEspace();
    elEtiquette($autre, 'zz-ailleurs', 'ZZ Salon ailleurs');
    $comptages = 0;
    DB::listen(static function ($q) use (&$comptages): void {
        $comptages += str_contains($q->sql, 'company_tag') ? 1 : 0;
    });

    $r = $this->getJson('/api/v1/tags?posables=1&sans_comptes=1&per_page=10&q=' . urlencode('salon'))->assertOk();
    expect(array_column($r->json('data'), 'slug'))->toBe(['zz-autre', 'zz-libre'])
        ->and($r->json('data.0.companies_count'))->toBeNull()
        ->and($comptages)->toBe(0);
    $this->getJson('/api/v1/tags?per_page=10&q=' . urlencode('50%'))->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.slug', 'zz-libre');
    $this->getJson('/api/v1/tags?per_page=100000')->assertOk()->assertJsonPath('meta.per_page', TagsController::PAR_PAGE_MAX);
});

test('étiquettes : nombre de fiches exact, inconnu (et non zéro) tant qu il n est pas compté', function () {
    $tag = elEtiquette($this->espace, 'zz', 'ZZ');
    DB::table('company_tag')->insert(['company_id' => elFiche($this->espace, 'ZZ'), 'tag_id' => $tag, 'workspace_id' => $this->espace]);

    elEnDepassement('/company_tag/', fn () => $this->getJson('/api/v1/tags?per_page=10')->assertOk()
        ->assertJsonPath('data.0.companies_count', null)->assertJsonPath('meta.total', 1)->assertJsonPath('meta.comptes_calcules_le', null));
    elApresLaReponse();
    $this->getJson('/api/v1/tags?per_page=10')->assertJsonPath('data.0.companies_count', 1);
});

test('collecte : un import d avant le journal rend sa vraie date ; sans trace, rien ; jamais celle d un autre espace', function () {
    [$autre] = elEspace();
    $trace = static fn (string $espace, string $chemin, string $le, int $statut = 200) => DB::table('audit_logs')->insert([
        'workspace_id' => $espace, 'event_type' => 'ZZ', 'path' => $chemin, 'status_code' => $statut,
        'prev_hash' => 'zz', 'current_hash' => 'zz', 'created_at' => $le,
    ]);
    $trace($this->espace, 'artisan crm:import-evenements', '2026-10-02 10:00:00+00');
    $trace($this->espace, 'artisan crm:import-evenements', '2026-10-05 08:30:00+00');
    $trace($this->espace, 'artisan crm:emails:verifier — bilan fictif', '2026-11-01 09:00:00+00');
    $trace($this->espace, 'artisan crm:presse:importer', '2026-11-02 09:00:00+00', 500);
    $trace($this->espace, 'artisan crm:doublons:detecter — hors collecte', '2026-11-03 09:00:00+00');
    $trace($autre, 'artisan crm:import-federations', '2026-10-09 10:00:00+00');

    $lus = collect($this->getJson('/api/v1/collecte/systemes')->assertOk()->json('data'))->pluck('derniere_trace_le', 'cle');
    expect($lus)->toHaveCount(count(RegistreCollectes::cles()))
        ->and($lus->filter()->all())->toBe(['verification_emails' => '2026-11-01T09:00:00+00:00', 'evenements' => '2026-10-05T08:30:00+00:00']);
});

// ── Corrections du verdict sur 9b786e75 ─────────────────────────────────────

dataset('anciennetés', ['10 min' => 600, '2 h' => 7200, '23 h' => 82800]);

test('scénario 1 : une étiquette vide puis posée par l action de masse, le filtre rouvert montre ses fiches', function (int $secondes) {
    $fiches = [elFiche($this->espace, 'ZZ A'), elFiche($this->espace, 'ZZ B')];
    elEtiquette($this->espace, 'zz-vide', 'ZZ vide');
    $url = '/api/v1/companies?per_page=100&vue=liste&filter[tag]=zz-vide';
    $this->getJson($url)->assertOk()->assertJsonPath('meta.total', 0)->assertJsonCount(0, 'data');
    $this->postJson('/api/v1/companies/tags/bulk', ['ids' => $fiches, 'tag' => 'zz-vide', 'action' => 'add'])->assertOk();

    $this->travel($secondes)->seconds();
    $r = $this->getJson($url)->assertOk()->assertJsonCount(2, 'data');
    expect($r->json('meta.total'))->toBeNull()->and($r->json('meta.a_relire'))->toBeTrue();
    elApresLaReponse();
    $r = $this->getJson($url)->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('meta.total', 2);
    expect($r->json('meta.a_relire'))->toBeFalse();
})->with('anciennetés');

test('scénario 2 : un passage enregistré après un total de 0 se voit', function (int $secondes) {
    $this->getJson('/api/v1/scraper-runs')->assertOk()->assertJsonPath('meta.total', 0);
    DB::table('scraper_runs')->insert(['workspace_id' => $this->espace, 'source' => 'zz', 'status' => 'success', 'created_at' => now(), 'updated_at' => now()]);

    $this->travel($secondes)->seconds();
    $this->getJson('/api/v1/scraper-runs')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('meta.total', null)->assertJsonPath('meta.a_relire', true);
    elApresLaReponse();
    $this->getJson('/api/v1/scraper-runs')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('meta.total', 1)->assertJsonPath('meta.a_relire', false);
})->with('anciennetés');

test('un total ancien trop petit ne ferme pas les dernières pages', function () {
    elFiche($this->espace, 'ZZ 1');
    elFiche($this->espace, 'ZZ 2');
    $url = '/api/v1/companies?per_page=2&vue=liste&page=';
    $this->getJson($url . 1)->assertOk()->assertJsonPath('meta.total', 2)->assertJsonPath('meta.last_page', 1);
    foreach ([3, 4, 5] as $i) {
        elFiche($this->espace, "ZZ {$i}");
    }
    $this->travel(2)->hours();

    $this->getJson($url . 1)->assertJsonPath('meta.total', null)->assertJsonPath('meta.suite', true)->assertJsonPath('meta.last_page', null);
    // La page 3 existe : ses lignes sont rendues même si le total gardé dit « 1 page ».
    $this->getJson($url . 3)->assertOk()->assertJsonCount(1, 'data');
    elApresLaReponse();
    $this->getJson($url . 1)->assertJsonPath('meta.total', 5)->assertJsonPath('meta.last_page', 3);
});

test('un total encore frais mais contredit par la page est recompté tout de suite', function () {
    $this->getJson('/api/v1/scraper-runs')->assertJsonPath('meta.total', 0);
    DB::table('scraper_runs')->insert(['workspace_id' => $this->espace, 'source' => 'zz', 'status' => 'success', 'created_at' => now(), 'updated_at' => now()]);
    $this->getJson('/api/v1/scraper-runs')->assertJsonCount(1, 'data')->assertJsonPath('meta.total', null);
    elApresLaReponse();
    $this->getJson('/api/v1/scraper-runs')->assertJsonPath('meta.total', 1);
});

test('un chiffre ancien est daté : entreprises, fédérations, passages et pastilles des contacts', function () {
    $this->travelTo(now()->startOfSecond());
    $le = now()->utc()->toIso8601ZuluString();
    $lire = fn (): array => [
        $this->getJson('/api/v1/companies?vue=liste')->assertOk()->json('meta'),
        $this->getJson('/api/v1/federations')->assertOk()->json('meta'),
        $this->getJson('/api/v1/scraper-runs')->assertOk()->json('meta'),
        $this->getJson('/api/v1/crm/contacts-hub/counts')->assertOk()->json(),
    ];
    $lire();
    $this->travel(5)->hours();
    foreach ($lire() as $meta) {
        expect($meta['calcule_le'] ?? $meta['computed_at'])->toBe($le)->and($meta['a_relire'])->toBeTrue();
    }
});

test('état des serveurs : une rubrique en panne vaut null et est nommée, jamais 0', function (string $table, string $rubrique) {
    DB::connection()->beforeExecuting(static function (string $sql) use ($table): void {
        if (str_contains($sql, $table)) {
            throw new RuntimeException('panne fictive');
        }
    });
    $r = $this->getJson('/api/v1/observability/summary')->assertOk();
    expect($r->json('data'))->toHaveKey($rubrique)
        ->and($r->json("data.{$rubrique}"))->toBeNull()
        ->and($r->json('data.indisponibles'))->toContain($rubrique);
})->with([
    ['activities', 'site_sync'], ['crm_outbound_events', 'outbound'], ['email_verification_logs', 'hunter_quota_month'],
    ['google_places_pending', 'google_places_quota'], ['business_events', 'audience_failures_7d'], ['business_events', 'recent_events'],
]);

test('état des serveurs : une rubrique toujours trop lente est nommée, et les autres s affichent', function (string $motif, string $rubrique) {
    DB::table('companies')->where('id', elFiche($this->espace, 'ZZ'))->update(['archive_reason' => 'no_email']);
    $url = '/api/v1/observability/summary';
    elEnDepassement($motif, function () use ($url, $rubrique): void {
        $this->getJson($url)->assertOk()->assertExactJson(['data' => null, 'calcul_en_cours' => true]);
        elApresLaReponse();

        $r = $this->getJson($url)->assertOk()->json('data');
        expect($r)->toHaveKey($rubrique)->and($r[$rubrique])->toBeNull()
            ->and($r['indisponibles'])->toBe([$rubrique])
            ->and($r['calcule_le'])->toBeString();
        if ($rubrique !== 'archive_reasons') {
            expect($r['archive_reasons'])->toBe(['no_email' => 1]);
        }
        if ($rubrique !== 'outbound') {
            expect($r['outbound'])->toBe(['pending' => 0, 'gave_up' => 0]);
        }
    });

    // Redevenue rapide : l'état complet revient.
    $this->travel(2)->minutes();
    $this->getJson($url)->assertOk();
    elApresLaReponse();
    expect($this->getJson($url)->json('data.indisponibles'))->toBe([]);
})->with([
    ['/crm_outbound_events/', 'outbound'], ['/"activities"/', 'site_sync'], ['/google_places_pending/', 'google_places_quota'],
    ['/"scraper_runs"/', 'waterfall_errors_24h'], ['/"archive_reason"/', 'archive_reasons'],
]);

test('deux calculs complets au plus à la fois : le troisième rend null et repart plus tard', function () {
    elFiche($this->espace, 'ZZ');
    $places = [Cache::lock(ChiffreLent::clePlace(0), 60), Cache::lock(ChiffreLent::clePlace(1), 60)];
    foreach ($places as $place) {
        expect($place->get())->toBeTrue();
    }
    $url = '/api/v1/crm/contacts-hub/counts';
    elEnDepassement('/from "companies"/i', fn () => $this->getJson($url)->assertJsonPath('total', null));
    $lectures = 0;
    DB::listen(static function ($q) use (&$lectures): void {
        $lectures += str_contains($q->sql, 'relation_type, lifecycle_stage, count') ? 1 : 0;
    });
    elApresLaReponse();
    expect(ChiffreLent::rechauffer('crm:zz:' . $this->espace, $this->espace, 60, static fn (): int => 1))->toBeFalse()
        ->and($lectures)->toBe(0);

    $places[0]->release();
    expect(ChiffreLent::rechauffer('crm:zz:' . $this->espace, $this->espace, 60, static fn (): int => 1))->toBeTrue()
        ->and(Cache::lock(ChiffreLent::clePlace(0), 60)->get())->toBeTrue(); // la place est rendue
    $places[1]->release();
});

test('calcul après la réponse : borné par requête, sous axion_app, il pose lui-même son espace', function () {
    elFiche($this->espace, 'ZZ');
    [$autre] = elEspace();
    elFiche($autre, 'ZZ ailleurs');
    // Comme en production : rôle soumis à la sécurité par espace, contexte retiré par la fin de la requête.
    WorkspaceContext::clear();
    DB::statement('SET LOCAL ROLE axion_app');
    expect(DB::table('companies')->count())->toBe(0); // témoin : sans contexte, on ne voit rien

    $delai = null;
    $cle = 'crm:zz:' . $this->espace;
    expect(ChiffreLent::rechauffer($cle, $this->espace, 60, static function () use (&$delai): int {
        $delai = DelaiRequeteSql::courantMs();

        return DB::table('companies')->count();
    }))->toBeTrue()
        ->and(Cache::get($cle))->toBe(1)
        ->and($delai)->toBe(ChiffreLent::DELAI_COMPLET_MS)
        ->and(WorkspaceContext::current())->toBeNull();

    // Valeur ancienne : le recalcul différé suit la même règle.
    $this->travel(2)->hours();
    ChiffreLent::lire($cle, $this->espace, 60, static fn (): int => DB::table('companies')->count() + 10);
    elApresLaReponse();
    expect(Cache::get($cle))->toBe(11);
});

test('réchauffage : la durée totale est bornée, chaque requête aussi, et l abandon n est pas un échec', function () {
    elFiche($this->espace, 'ZZ');
    $delais = [];
    DB::listen(function ($q) use (&$delais): void {
        if (str_contains($q->sql, 'from "companies"') || str_contains($q->sql, 'TABLESAMPLE')) {
            $delais[] = (int) DB::connection()->getPdo()->query("SELECT setting FROM pg_settings WHERE name = 'statement_timeout'")->fetchColumn();
        }
    });
    $this->artisan('crm:entreprises:rechauffer-cache', ['--workspace' => $this->espace, '--duree-max' => 30])->assertSuccessful();
    expect($delais)->not->toBeEmpty()->and(min($delais))->toBeGreaterThan(0)->and(max($delais))->toBeLessThanOrEqual(30000)
        ->and(DelaiRequeteSql::courantMs())->toBe(0);

    Cache::flush();
    $this->artisan('crm:entreprises:rechauffer-cache', ['--workspace' => $this->espace, '--duree-max' => 0])
        ->expectsOutputToContain('Durée maximale atteinte')->assertSuccessful();
    expect(Cache::has(CompaniesController::cleStats($this->espace)))->toBeFalse();
});
