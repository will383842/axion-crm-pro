<?php

/**
 * La population des communes : chargée avec le référentiel, elle classe les
 * propositions de ville (les grandes d'abord à début de nom égal), et
 * `crm:communes:etat` dit ce qui est chargé.
 *
 * Communes FICTIVES, sauf le dernier essai, joué sur le fichier public du dépôt.
 */

use App\Crm\Referentiels\Communes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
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

test('avec le vrai fichier : « gren » trouve Grenoble et « ch » propose les plus grandes', function () {
    Communes::charger(resource_path('referentiels/communes.json'));
    expect(populationNoms('gren')[0])->toBe('Grenoble');

    $attendues = DB::table('communes')->where('nom_sans_accents', 'like', 'ch%')
        ->whereRaw("code_insee !~ '^(751|6938|132)'")->orderByRaw('population DESC NULLS LAST')->limit(5)->pluck('nom')->all();
    expect(array_slice(populationNoms('ch'), 0, 5))->toBe($attendues)
        ->and((int) DB::table('communes')->whereIn('nom', $attendues)->max('population'))->toBeGreaterThan(50_000);
    expect(DB::table('communes')->whereNull('population')->count())->toBeLessThan(10);
});
