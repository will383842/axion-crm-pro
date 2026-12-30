<?php

/**
 * La population des communes : chargée avec le référentiel, elle classe les
 * propositions de ville (les grandes d'abord à début de nom égal), et
 * `crm:communes:etat` dit ce qui est chargé.
 *
 * Communes FICTIVES, sauf les derniers essais, joués sur le fichier public du dépôt.
 */

use App\Crm\Referentiels\Communes;
use App\Models\Company;
use App\Models\Workspace;
use App\Services\Audiences\AudienceBuilderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/** @return array<string, mixed> */
function populationCommune(string $code, string $nom, mixed $population = null, string $postal = '99100'): array
{
    $commune = [
        'code' => $code, 'nom' => $nom, 'codesPostaux' => [$postal], 'codeDepartement' => '99', 'codeRegion' => '99',
        'centre' => ['type' => 'Point', 'coordinates' => [3.0, 45.0]],
    ];

    return $population === null ? $commune : $commune + ['population' => $population];
}

/** @param  list<array<string, mixed>>  $communes */
function populationCharger(array $communes): void
{
    $fichier = (string) tempnam(sys_get_temp_dir(), 'communes-pop');
    file_put_contents($fichier, json_encode($communes));
    try {
        Communes::charger($fichier);
    } finally {
        unlink($fichier);
    }
}

/** @return list<string> */
function populationNoms(string $saisie): array
{
    return array_column(Communes::chercher($saisie), 'nom');
}

afterEach(fn () => Carbon::setTestNow());

test('la population est chargée ; absente, elle reste vide', function () {
    populationCharger([populationCommune('99001', 'Essai-Une', 1200), populationCommune('99002', 'Essai-Deux')]);

    expect(DB::table('communes')->orderBy('code_insee')->pluck('population')->all())->toBe([1200, null]);
});

test('une population mal formée refuse le fichier entier', function (mixed $population) {
    expect(fn () => populationCharger([populationCommune('99001', 'Essai-Une', 10), populationCommune('99002', 'Essai-Deux', $population)]))
        ->toThrow(InvalidArgumentException::class, 'population');
    expect(DB::table('communes')->count())->toBe(0);
})->with([-1, '1200', 12.5, 3_000_000_000]);

test('à début de nom égal, la plus peuplée vient d’abord, avant tout autre indice', function () {
    populationCharger([
        // Code postal en « 000 » et nom court : sans population, elle passerait devant.
        populationCommune('99001', 'Chou', 300, '99000'),
        populationCommune('99002', 'Chaumière-sur-Essai', 90000),
        populationCommune('99003', 'Chèvrefeuille', 4000),
        populationCommune('99004', 'Chardon'),
        // Plus peuplée, mais seul un mot au milieu du nom commence par « ch ».
        populationCommune('99005', 'Val-de-Chine', 500000),
    ]);

    expect(populationNoms('ch'))->toBe(['Chaumière-sur-Essai', 'Chèvrefeuille', 'Chou', 'Chardon', 'Val-de-Chine']);
    // Le nom exact reste en tête, même peu peuplé.
    expect(populationNoms('chou')[0])->toBe('Chou');
});

test('par code postal aussi, la plus peuplée d’abord', function () {
    populationCharger([populationCommune('99001', 'Essai-Petite', 100, '99000'), populationCommune('99002', 'Essai-Grande', 8000)]);

    expect(populationNoms('99'))->toBe(['Essai-Grande', 'Essai-Petite']);
});

test('l’état dit qu’aucune commune n’est chargée', function () {
    $code = Artisan::call('crm:communes:etat');

    expect($code)->toBe(1)->and(Artisan::output())->toContain('aucune commune chargée');
});

test('l’état dit le nombre et la date du dernier chargement, sans rien écrire', function () {
    Carbon::setTestNow(Carbon::parse('2026-03-01 08:00:00', 'UTC'));
    populationCharger([populationCommune('99001', 'Essai-Une', 1200)]);
    Carbon::setTestNow(Carbon::parse('2026-07-14 22:30:00', 'UTC'));
    populationCharger([populationCommune('99001', 'Essai-Une', 1300), populationCommune('99002', 'Essai-Deux')]);
    $avant = DB::table('communes')->orderBy('code_insee')->get()->toJson();

    $code = Artisan::call('crm:communes:etat');

    expect($code)->toBe(0)
        ->and(trim(Artisan::output()))->toBe('Communes : 2 chargées, dont 1 avec population ; dernier chargement le 14/07/2026 à 22:30 (UTC).')
        ->and(DB::table('communes')->orderBy('code_insee')->get()->toJson())->toBe($avant);
});

test('l’état dit une date inconnue quand rien n’a daté le chargement', function () {
    populationCharger([populationCommune('99001', 'Essai-Une')]);
    DB::table('communes')->update(['chargee_le' => null]);

    expect(Artisan::call('crm:communes:etat'))->toBe(0)
        ->and(trim(Artisan::output()))->toBe('Communes : 1 chargées, dont 0 avec population ; date du dernier chargement inconnue.');
});

test('avec le vrai fichier : « gren » trouve Grenoble et « ch » propose les plus grandes', function () {
    Communes::charger(resource_path('referentiels/communes.json'));
    expect(populationNoms('gren')[0])->toBe('Grenoble');

    $attendues = DB::table('communes')->where('nom_sans_accents', 'like', 'ch%')
        ->whereRaw("code_insee !~ '^(751|6938|132)'")->orderByRaw('population DESC NULLS LAST')->limit(5)->pluck('nom')->all();
    expect(array_slice(populationNoms('ch'), 0, 5))->toBe($attendues)
        ->and((int) DB::table('communes')->whereIn('nom', $attendues)->max('population'))->toBeGreaterThan(50_000);
    expect(DB::table('communes')->whereNull('population')->count())->toBeLessThan(10);
});

test('avec le vrai fichier : homonymes, « St », accents, tirets et arrondissements', function () {
    Communes::charger(resource_path('referentiels/communes.json'));
    $codes = static fn (string $saisie): array => array_column(Communes::chercher($saisie), 'code');

    // Homonymes : tous proposés, du plus peuplé au moins peuplé, avant les noms plus longs.
    expect(array_slice($codes('valence'), 0, 3))->toBe(['26362', '82186', '16392']);
    expect(array_slice($codes('Saint-Denis'), 0, 4))->toBe(['97411', '93066', '11339', '30247']);
    // La même ville quelle que soit l'écriture.
    foreach (['st denis', 'St-Denis', 'SAINT DENIS'] as $saisie) {
        expect($codes($saisie))->toBe($codes('Saint-Denis'));
    }
    expect($codes('ST-ETIENNE')[0])->toBe('42218')->and($codes('st')[0])->toBe('42218');
    expect($codes('Évry'))->toBe($codes('evry'))->toContain('91228');
    // Une ville à arrondissements se propose une fois, entière.
    expect($codes('paris')[0])->toBe('75056')->and($codes('75015'))->toBe(['75056'])
        ->and($codes('lyon')[0])->toBe('69123')->and($codes('13008'))->toBe(['13055']);
});

test('un segment existant garde les mêmes entreprises après l’arrivée de la population', function () {
    $ws = Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'ws-population', 'name' => 'WS population', 'settings' => []])->id;
    foreach (['38185', '38421', '38151', '73065', '69381', '75056', null] as $rang => $code) {
        Company::create([
            'workspace_id' => $ws, 'siren' => (string) (900000001 + $rang), 'denomination' => "Essai {$rang}",
            'commune_code' => $code, 'signals' => [], 'metadata' => [],
        ]);
    }
    $membres = static fn (int $km): array => app(AudienceBuilderService::class)->buildPublicQuery($ws, [
        'all' => [['field' => 'autour_de', 'op' => 'eq', 'value' => ['commune' => '38185', 'km' => $km]]],
    ])->orderBy('denomination')->pluck('denomination')->all();

    $complet = json_decode((string) file_get_contents(resource_path('referentiels/communes.json')), true);
    populationCharger(array_map(static fn (array $c): array => array_diff_key($c, ['population' => 0]), $complet));
    expect(DB::table('communes')->whereNotNull('population')->count())->toBe(0);
    $avant = [$membres(10), $membres(60), $membres(100)];

    Communes::charger(resource_path('referentiels/communes.json'));
    expect(DB::table('communes')->whereNotNull('population')->count())->toBeGreaterThan(35_000)
        ->and([$membres(10), $membres(60), $membres(100)])->toBe($avant)
        ->and($avant[0])->toContain('Essai 0')->not->toContain('Essai 3')
        ->and($avant[1])->toContain('Essai 3')->not->toContain('Essai 5');
});

test('le fichier complet se charge sans dépasser la mémoire ordinaire d’une commande (128 Mo)', function () {
    gc_collect_cycles();
    $avant = memory_get_usage();
    memory_reset_peak_usage();

    Communes::charger(resource_path('referentiels/communes.json'));

    // L'application démarrée prend une trentaine de Mo : il en reste moins de 100 au chargement.
    expect((memory_get_peak_usage() - $avant) / 1_048_576)->toBeLessThan(80.0);
});

test('une entrée mal formée en fin de grand fichier annule tout, même les paquets déjà écrits', function () {
    populationCharger([populationCommune('10001', 'Essai-Ancienne', 7)]);
    $fichier = array_map(static fn (int $n): array => populationCommune((string) (10000 + $n), "Essai {$n}", $n + 100), range(1, 2100));

    expect(fn () => populationCharger([...$fichier, populationCommune('99', 'Essai-Fausse')]))->toThrow(InvalidArgumentException::class, 'n° 2100');
    expect(DB::table('communes')->pluck('population', 'code_insee')->all())->toBe(['10001' => 7]);

    // Le même code deux fois, à deux paquets d'écart : la dernière entrée gagne, comptée une fois.
    populationCharger([...$fichier, populationCommune('10001', 'Essai-Dernière', 9)]);
    expect(DB::table('communes')->count())->toBe(2100)
        ->and(DB::table('communes')->where('code_insee', '10001')->value('population'))->toBe(9);
});
