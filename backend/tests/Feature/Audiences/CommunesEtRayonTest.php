<?php

/**
 * Les communes (référentiel commun à tous les espaces), son chargement, et les
 * deux critères de segment qui s'en servent : `commune` et `autour_de`.
 *
 * Les communes d'essai sont FICTIVES (`tests/fixtures/communes-essai.json`), sauf dans l'essai du fichier public complet.
 */

use App\Crm\Referentiels\Communes;
use App\Http\Requests\StoreEmailAudienceRequest;
use App\Models\Company;
use App\Models\Workspace;
use App\Services\Audiences\AudienceBuilderService;
use App\Services\Audiences\CritereAudienceInvalide;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function communesFichierEssai(): string
{
    return base_path('tests/fixtures/communes-essai.json');
}

/** @param  list<array<string, mixed>>  $lignes */
function communesFichierTemporaire(array $lignes): string
{
    $chemin = (string) tempnam(sys_get_temp_dir(), 'communes');
    file_put_contents($chemin, json_encode($lignes, JSON_THROW_ON_ERROR));

    return $chemin;
}

/** @return array<string, mixed> */
function communeFictive(string $code, float $lat, float $lon): array
{
    return [
        'code' => $code, 'nom' => 'Essai ' . $code, 'codesPostaux' => ['99999'],
        'codeDepartement' => '99', 'codeRegion' => '99',
        'centre' => ['type' => 'Point', 'coordinates' => [$lon, $lat]],
    ];
}

/** @param  array<mixed>  $criteria */
function communesMembres(string $workspaceId, array $criteria): array
{
    $noms = app(AudienceBuilderService::class)->buildPublicQuery($workspaceId, $criteria)->pluck('denomination')->all();
    sort($noms);

    return $noms;
}

beforeEach(function () {
    $this->ws = Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'ws-communes', 'name' => 'WS communes', 'settings' => []])->id;
    // nom => [commune_code, insee]
    foreach ([
        'centre' => ['99001', null],
        'dix-par-insee' => [null, '99002'],
        'dix-code-vide' => ['', '99002'],
        'trente' => ['99003', '99001'],   // `commune_code` prime sur `insee`
        'lointaine' => ['99004', null],
        'sans-commune' => [null, null],
    ] as $nom => [$code, $insee]) {
        Company::create([
            'workspace_id' => $this->ws, 'siren' => (string) random_int(100000000, 999999999),
            'denomination' => $nom, 'commune_code' => $code, 'insee' => $insee, 'signals' => [], 'metadata' => [],
        ]);
    }
});

test('la commande charge le fichier, se rejoue sans doublon et ne supprime rien', function () {
    expect(Artisan::call('crm:communes:charger', ['--fichier' => communesFichierEssai()]))->toBe(0);
    expect(Artisan::call('crm:communes:charger', ['--fichier' => communesFichierEssai()]))->toBe(0);
    expect(DB::table('communes')->count())->toBe(4);

    $ligne = DB::table('communes')->where('code_insee', '99002')->first();
    expect($ligne->nom)->toBe('Essai-à-Dix')
        ->and($ligne->nom_sans_accents)->toBe('essai a dix')
        ->and($ligne->codes_postaux)->toBe('{99200,99210}')
        ->and($ligne->departement)->toBe('99')
        ->and((float) $ligne->latitude)->toBe(45.0899)
        ->and((float) $ligne->longitude)->toBe(3.0);

    // Un fichier plus court met à jour et laisse le reste en place.
    Artisan::call('crm:communes:charger', ['--fichier' => communesFichierTemporaire([communeFictive('99001', 44.0, 2.0)])]);
    expect(DB::table('communes')->count())->toBe(4)
        ->and((float) DB::table('communes')->where('code_insee', '99001')->value('latitude'))->toBe(44.0);
});

test('le rôle applicatif lit la table des communes', function () {
    expect((bool) DB::selectOne("SELECT has_table_privilege('axion_app', 'communes', 'SELECT') AS oui")->oui)->toBeTrue();
});

test('un fichier absent ou mal formé est refusé en entier', function () {
    expect(Artisan::call('crm:communes:charger', ['--fichier' => '/inexistant.json']))->toBe(1);
    expect(Artisan::output())->toContain('LISEZMOI');

    foreach ([
        [communeFictive('99001', 45.0, 3.0), communeFictive('9', 45.0, 3.0)],
        [communeFictive('99001', 45.0, 3.0), communeFictive('99002', 95.0, 3.0)],
        [['centre' => ['type' => 'Point', 'coordinates' => [3.0]]] + communeFictive('99001', 45.0, 3.0)],
        [],
    ] as $lignes) {
        expect(Artisan::call('crm:communes:charger', ['--fichier' => communesFichierTemporaire($lignes)]))->toBe(1);
    }
    expect(DB::table('communes')->count())->toBe(0);
});

test('une commune sans centre est laissée de côté, et la commande le dit', function () {
    $sansCentre = communeFictive('99002', 45.0, 3.0);
    unset($sansCentre['centre']);

    expect(Artisan::call('crm:communes:charger', ['--fichier' => communesFichierTemporaire([communeFictive('99001', 45.0, 3.0), $sansCentre])]))->toBe(0);
    expect(Artisan::output())->toContain('1 sans coordonnées');
    expect(DB::table('communes')->count())->toBe(1);
});

test('commune : la liste se compare à commune_code, sinon à insee', function () {
    expect(communesMembres($this->ws, ['all' => [['field' => 'commune', 'op' => 'in', 'value' => ['99001', '99002']]]]))
        ->toBe(['centre', 'dix-code-vide', 'dix-par-insee']);
    expect(communesMembres($this->ws, ['all' => [['field' => 'commune', 'op' => 'not_in', 'value' => ['99001', '99002']]]]))
        ->toBe(['lointaine', 'sans-commune', 'trente']);
    expect(communesMembres($this->ws, ['not' => [['field' => 'commune', 'op' => 'in', 'value' => ['99001', '99002']]]]))
        ->toBe(['lointaine', 'sans-commune', 'trente']);
});

test('autour_de : les communes dont le centre est dans le rayon', function () {
    Artisan::call('crm:communes:charger', ['--fichier' => communesFichierEssai()]);
    $autour = fn (int $km): array => communesMembres($this->ws, ['all' => [
        ['field' => 'autour_de', 'op' => 'eq', 'value' => ['commune' => '99001', 'km' => $km]],
    ]]);

    expect($autour(1))->toBe(['centre'])
        ->and($autour(15))->toBe(['centre', 'dix-code-vide', 'dix-par-insee'])
        ->and($autour(35))->toBe(['centre', 'dix-code-vide', 'dix-par-insee', 'trente']);
    expect(communesMembres($this->ws, ['not' => [['field' => 'autour_de', 'op' => 'eq', 'value' => ['commune' => '99001', 'km' => 35]]]]))
        ->toBe(['lointaine', 'sans-commune']);
});

test('arrondissements : la ville entière vaut ses arrondissements, chargés ou non', function () {
    Company::query()->where('denomination', 'centre')->update(['commune_code' => '75102']);
    Company::query()->where('denomination', 'lointaine')->update(['commune_code' => '69383']);

    expect(communesMembres($this->ws, ['all' => [['field' => 'commune', 'op' => 'in', 'value' => ['75056', '69123']]]]))
        ->toBe(['centre', 'lointaine']);

    // Fichier sans arrondissements : le rayon qui retient la ville les retient tous.
    Artisan::call('crm:communes:charger', ['--fichier' => communesFichierTemporaire([
        communeFictive('99001', 45.0, 3.0), communeFictive('75056', 45.05, 3.0),
    ])]);
    $autour = ['all' => [['field' => 'autour_de', 'op' => 'eq', 'value' => ['commune' => '99001', 'km' => 10]]]];
    expect(communesMembres($this->ws, $autour))->toContain('centre');

    // Arrondissements chargés : chacun est jugé sur son propre centre.
    Artisan::call('crm:communes:charger', ['--fichier' => communesFichierTemporaire([communeFictive('75102', 46.0, 3.0)])]);
    expect(communesMembres($this->ws, $autour))->not->toContain('centre');
    // … mais « autour de la ville » garde toujours la ville entière.
    expect(communesMembres($this->ws, ['all' => [['field' => 'autour_de', 'op' => 'eq', 'value' => ['commune' => '75056', 'km' => 1]]]]))
        ->toContain('centre');
    expect(Communes::avecArrondissements(['13055']))->toHaveCount(17);
});

test('un critère de lieu mal formé est refusé, jamais ignoré', function (string $champ, string $op, mixed $valeur) {
    Artisan::call('crm:communes:charger', ['--fichier' => communesFichierEssai()]);

    expect(fn () => AudienceBuilderService::validerCriteres(['not' => [['field' => $champ, 'op' => $op, 'value' => $valeur]]]))
        ->toThrow(CritereAudienceInvalide::class);
})->with([
    'liste vide' => ['commune', 'in', []],
    'valeur seule' => ['commune', 'in', '99001'],
    'code faux' => ['commune', 'in', ['Ville']],
    'code numérique' => ['commune', 'in', [99001]],
    'opérateur eq' => ['commune', 'eq', '99001'],
    'centre inconnu' => ['autour_de', 'eq', ['commune' => '98888', 'km' => 10]],
    'rayon nul' => ['autour_de', 'eq', ['commune' => '99001', 'km' => 0]],
    'rayon trop grand' => ['autour_de', 'eq', ['commune' => '99001', 'km' => 101]],
    'rayon en texte' => ['autour_de', 'eq', ['commune' => '99001', 'km' => '10']],
    'sans rayon' => ['autour_de', 'eq', ['commune' => '99001']],
    'clé en trop' => ['autour_de', 'eq', ['commune' => '99001', 'km' => 10, 'x' => 1]],
    'opérateur neq' => ['autour_de', 'neq', ['commune' => '99001', 'km' => 10]],
]);

test('l’aperçu reçu par la route garde la commune et le rayon', function () {
    Artisan::call('crm:communes:charger', ['--fichier' => communesFichierEssai()]);
    $critere = ['field' => 'autour_de', 'op' => 'eq', 'value' => ['commune' => '99001', 'km' => 15]];
    $regles = (new StoreEmailAudienceRequest)->rules();

    $valide = validator(['name' => 'essai', 'criteria' => ['all' => [$critere]]], $regles)->validated();

    expect($valide['criteria']['all'][0])->toEqual($critere);
    expect(app(AudienceBuilderService::class)->preview($this->ws, $valide['criteria'])['companies'])->toBe(3);
});

test('le fichier public versionné se charge en entier : métropole, outre-mer, arrondissements, et des rayons plausibles', function () {
    expect(Artisan::call('crm:communes:charger'))->toBe(0);
    expect(Artisan::output())->toContain('0 sans coordonnées');
    expect(DB::table('communes')->count())->toBeGreaterThan(34900)
        ->and(DB::table('communes')->whereIn('code_insee', ['38185', '2A004', '75056', '75101', '97105', '97209', '97302', '97411', '97608'])->count())->toBe(9)
        ->and(DB::table('communes')->whereBetween('code_insee', ['75101', '75120'])->count())->toBe(20)
        ->and(DB::table('communes')->whereBetween('code_insee', ['69381', '69389'])->count())->toBe(9)
        ->and(DB::table('communes')->whereBetween('code_insee', ['13201', '13216'])->count())->toBe(16);

    // Grenoble et 20 km : Échirolles et Voreppe, ni Voiron (hors rayon) ni Vienne. Lyon et 10 km : ses 9 arrondissements et Villeurbanne.
    $grenoble = Communes::autour('38185', 20);
    $lyon = Communes::autour('69123', 10);
    expect($grenoble)->toContain('38185', '38151', '38565')->not->toContain('38563')->not->toContain('38544')
        ->and($lyon)->toContain('69123', '69266', ...array_map(strval(...), range(69381, 69389)))->not->toContain('38185');
});
