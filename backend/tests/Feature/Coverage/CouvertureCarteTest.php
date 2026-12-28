<?php

use App\Crm\Console\ScoresPerimes;
use App\Http\Controllers\Api\CoverageController;
use App\Http\Controllers\Api\DashboardController;
use App\Models\User;
use App\Models\Workspace;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * LA CARTE DE FRANCE AFFICHAIT 0 % SUR UNE BASE DE 4,3 M DE FICHES (audit
 * visuel du 2026-10-02, lot 3 « des chiffres justes »).
 *
 * `GET /coverage?level=department` répondait `{"level":"department","cells":[]}`
 * (33 octets) : le garde `Schema::hasTable('coverage_matrix_cells')` rend
 * FAUX pour une vue matérialisée. Et une fois ce garde levé, la Corse et
 * l'outre-mer (`LEFT(postcode, 2)` = `20`, `97`) ne rejoignaient aucun
 * département.
 *
 * Fixtures FICTIVES (dépôt public).
 */
beforeEach(function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    Cache::flush();

    DB::table('countries')->insertOrIgnore([
        'code_iso2' => 'FR', 'code_iso3' => 'FRA', 'name_fr' => 'France', 'name_en' => 'France',
    ]);
    DB::table('regions')->insertOrIgnore(['code' => '84', 'name' => 'Auvergne-Rhône-Alpes', 'country_code' => 'FR']);
    DB::table('regions')->insertOrIgnore(['code' => '94', 'name' => 'Corse', 'country_code' => 'FR']);
    DB::table('regions')->insertOrIgnore(['code' => '04', 'name' => 'La Réunion', 'country_code' => 'FR']);
    foreach ([['38', 'Isère', '84'], ['2A', 'Corse-du-Sud', '94'], ['2B', 'Haute-Corse', '94'], ['974', 'La Réunion', '04']] as [$code, $nom, $region]) {
        DB::table('departments')->insertOrIgnore(['code' => $code, 'name' => $nom, 'region_code' => $region]);
    }
});

/** @return array{0: User, 1: string} */
function l3CouvertureConsole(): array
{
    $espace = Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'cov-l3-' . Str::random(6), 'name' => 'Couverture L3']);
    $user = User::create([
        'id' => (string) Str::uuid(), 'email' => 'cov-l3-' . Str::random(6) . '@example.test', 'name' => 'Couverture',
        'password_hash' => Hash::make('SomePass!1234'), 'current_workspace_id' => $espace->id, 'first_login_completed_at' => now(),
    ]);
    setPermissionsTeamId($espace->id);
    $user->assignRole('admin');

    return [$user, (string) $espace->id];
}

function l3Fiche(string $espace, string $postcode): void
{
    DB::table('companies')->insert([
        'workspace_id' => $espace,
        'siren' => '9' . str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT),
        'denomination' => 'ZZ COUVERTURE ' . $postcode, 'postcode' => $postcode,
        'created_at' => now(), 'updated_at' => now(),
    ]);
}

test('le garde voit la vue materialisee la ou Schema::hasTable ne la voit pas', function () {
    // Le constat lui-même : si un jour Laravel voit les vues matérialisées,
    // ce test rougira et le garde maison pourra disparaître.
    expect(Schema::hasTable('coverage_matrix_cells'))->toBeFalse()
        ->and(CoverageController::matriceExiste())->toBeTrue();
});

test('la carte rend les vrais totaux par departement, Corse et outre-mer compris, en entiers', function () {
    [$user, $espace] = l3CouvertureConsole();
    l3Fiche($espace, '38000');
    l3Fiche($espace, '38100');
    l3Fiche($espace, '20000'); // Ajaccio → 2A
    l3Fiche($espace, '20200'); // Bastia → 2B
    l3Fiche($espace, '97400'); // Saint-Denis → 974
    DB::statement('REFRESH MATERIALIZED VIEW coverage_matrix_cells');

    $cellules = collect($this->actingAs($user)->getJson('/api/v1/coverage?level=department')
        ->assertOk()->json('cells'))->keyBy('code');

    // `keyBy` fait de « 38 » une clé ENTIÈRE (PHP) : on compare en chaînes.
    expect($cellules->keys()->map(fn ($k): string => (string) $k)->sort()->values()->all())->toBe(['2A', '2B', '38', '974'])
        ->and($cellules['38']['total'])->toBe(2)
        ->and($cellules['2A']['total'])->toBe(1)
        ->and($cellules['2B']['total'])->toBe(1)
        ->and($cellules['974']['total'])->toBe(1);
});

test('le niveau region agrege les memes cellules', function () {
    [$user, $espace] = l3CouvertureConsole();
    l3Fiche($espace, '20000');
    l3Fiche($espace, '20200');
    DB::statement('REFRESH MATERIALIZED VIEW coverage_matrix_cells');

    $cellules = collect($this->actingAs($user)->getJson('/api/v1/coverage?level=region')
        ->assertOk()->json('cells'))->keyBy('code');

    expect($cellules['94']['total'])->toBe(2);
});

test('la carte estime elle-meme les scores perimes, sans attendre l ouverture de l accueil', function () {
    // 🔴 2026-10-02 22 h : reprise des scores TERMINÉE, accueil pas rouvert
    // depuis 30 min → cache de l'accueil absent → la carte rendait null et
    // affichait « calcul en attente » sans fin.
    [$user, $espace] = l3CouvertureConsole();
    l3Fiche($espace, '38000');
    l3Fiche($espace, '38100');
    DB::statement('UPDATE companies c SET quality_score = company_quality_score_calcul(c) WHERE workspace_id = ?', [$espace]);
    DB::statement('REFRESH MATERIALIZED VIEW coverage_matrix_cells');

    $pct = $this->actingAs($user)->getJson('/api/v1/coverage?level=department')->assertOk()->json('quality_a_recalculer_pct');

    expect($pct)->not->toBeNull()
        ->and((float) $pct)->toBe(0.0)
        ->and(Cache::has(DashboardController::cle($espace)))->toBeFalse();
});

test('la carte signale des scores perimes quand ils divergent du bareme', function () {
    [$user, $espace] = l3CouvertureConsole();
    l3Fiche($espace, '38000');
    // `quality_score` n'est pas écouté par le déclencheur du barème : la
    // valeur reste telle quelle — et diverge du barème.
    DB::table('companies')->where('workspace_id', $espace)->update(['quality_score' => 97]);
    DB::statement('REFRESH MATERIALIZED VIEW coverage_matrix_cells');

    expect((float) $this->actingAs($user)->getJson('/api/v1/coverage?level=department')->json('quality_a_recalculer_pct'))
        ->toBeGreaterThan(0.0);
});

test('accueil et carte affichent la MEME part de scores perimes', function () {
    // Relecture A09 de #291 : deux échantillons dans deux caches pouvaient
    // se contredire de part et d'autre du seuil. Une seule valeur désormais.
    [$user, $espace] = l3CouvertureConsole();
    l3Fiche($espace, '38000');
    l3Fiche($espace, '38100');
    l3Fiche($espace, '38200');
    // Une fiche sur trois diverge du barème.
    DB::statement('UPDATE companies c SET quality_score = company_quality_score_calcul(c) WHERE workspace_id = ?', [$espace]);
    DB::table('companies')->where('workspace_id', $espace)->where('postcode', '38000')->update(['quality_score' => 97]);
    DB::statement('REFRESH MATERIALIZED VIEW coverage_matrix_cells');

    $carte = $this->actingAs($user)->getJson('/api/v1/coverage?level=department')->json('quality_a_recalculer_pct');
    $accueil = $this->getJson('/api/v1/dashboard/stats')->assertOk()->json('quality_a_recalculer_pct');

    expect($carte)->not->toBeNull()
        ->and((float) $carte)->toBeGreaterThan(0.0)
        ->and((float) $accueil)->toBe((float) $carte);
});

test('le cache des scores perimes ne fuit pas d un espace a l autre', function () {
    // Sur le modèle de CompteursHubTest : une clé sans identifiant d'espace
    // servirait à B la valeur calculée pour A.
    [, $a] = l3CouvertureConsole();
    [, $b] = l3CouvertureConsole();
    l3Fiche($a, '38000');
    l3Fiche($b, '38100');
    DB::statement('UPDATE companies c SET quality_score = company_quality_score_calcul(c) WHERE workspace_id = ?', [$a]);
    DB::table('companies')->where('workspace_id', $b)->update(['quality_score' => 97]);

    expect(ScoresPerimes::enCache($a))->toBe(0.0)
        ->and(ScoresPerimes::enCache($b))->toBe(100.0)
        // Et dans l'autre sens : A garde SA valeur, B la sienne.
        ->and(ScoresPerimes::enCache($a))->toBe(0.0)
        ->and(ScoresPerimes::enCache($b))->toBe(100.0)
        ->and(ScoresPerimes::cle($a))->not->toBe(ScoresPerimes::cle($b));
});

test('un echec de l estimation n est garde que 30 secondes', function () {
    // Relecture A09 de #291 : un `null` (erreur, délai) restait en cache
    // jusqu'à une heure et figeait « calcul en attente ».
    [, $espace] = l3CouvertureConsole();
    l3Fiche($espace, '38000');
    DB::statement('UPDATE companies c SET quality_score = company_quality_score_calcul(c) WHERE workspace_id = ?', [$espace]);

    // Barème momentanément introuvable → estimation impossible.
    DB::statement('ALTER FUNCTION company_quality_score_calcul(companies) RENAME TO company_quality_score_calcul_absent');
    expect(ScoresPerimes::enCache($espace))->toBeNull();
    DB::statement('ALTER FUNCTION company_quality_score_calcul_absent(companies) RENAME TO company_quality_score_calcul');

    // Dans les 30 s, l'échec est encore servi (pas de recalcul en rafale)…
    expect(ScoresPerimes::enCache($espace))->toBeNull();

    // …au-delà, il a disparu : la valeur réelle revient.
    $this->travel(ScoresPerimes::ECHEC_SECONDES + 1)->seconds();
    expect(ScoresPerimes::enCache($espace))->toBe(0.0);
});

test('un departement ou une region sans entreprise est rendu a zero, avec son nom', function () {
    // Recette du 28/12/2026 : absent des cellules, un département ne se choisissait pas sur la carte.
    [$user, $espace] = l3CouvertureConsole();
    l3Fiche($espace, '38000');
    DB::statement('REFRESH MATERIALIZED VIEW coverage_matrix_cells');

    $cellules = collect($this->actingAs($user)->getJson('/api/v1/coverage?level=department')->assertOk()->json('cells'))->keyBy('code');
    expect($cellules)->toHaveCount(4)
        ->and($cellules['974'])->toMatchArray(['name' => 'La Réunion', 'total' => 0, 'complete' => 0, 'partial' => 0])
        ->and($cellules->keys()->first())->toBe(38);

    $regions = collect($this->getJson('/api/v1/coverage?level=region')->assertOk()->json('cells'))->pluck('total', 'code');
    expect($regions->all())->toEqual(['84' => 1, '94' => 0, '04' => 0]);
});

test('le niveau ville ne rend plus le total du departement', function () {
    [$user, $espace] = l3CouvertureConsole();
    l3Fiche($espace, '38000');
    DB::table('cities')->insert(['code_insee' => '38185', 'department' => '38', 'name' => 'Grenoble', 'slug' => 'grenoble']);
    DB::table('cities')->insert(['code_insee' => '38421', 'department' => '38', 'name' => 'Saint-Martin-d\'Hères', 'slug' => 'smh']);
    DB::statement('REFRESH MATERIALIZED VIEW coverage_matrix_cells');

    expect($this->actingAs($user)->getJson('/api/v1/coverage?level=city')->assertOk()->json('cells'))->toBe([]);
});
