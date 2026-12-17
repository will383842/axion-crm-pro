<?php

/**
 * V2-15 — passage réel : refus avant lecture, plafond par site, détection de casse par tranche, aucun SQL dans le cœur.
 * Réseau : `Http::fake`. Aucune donnée réelle (domaine d'exemple, fiches inventées).
 */

use App\Jobs\PassageRecetteJob;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Carbon::setTestNow('2026-12-16 10:00:00');
    config(['app.timezone' => 'UTC']);
});
afterEach(fn () => Carbon::setTestNow());

function recettePassage(): array
{
    return [
        'format' => 'recette.v2', 'site' => 'exemple.test', 'moteur' => 'http',
        'decouverte' => ['mode' => 'pagination', 'filtre_url' => '/fiche/\d+$', 'pagination' => ['modele' => 'https://exemple.test/liste?p={n}', 'max_pages' => 50, 'arret_si_vide' => true]],
        'fiche' => ['champs' => [
            'nom' => [['css' => 'h1']],
            'telephone' => [['regex' => '0[1-9](?:[ .]?\d{2}){4}']],
            'email' => [['attr' => 'a.mel@href']],
        ]],
        'controle' => ['champs_attendus' => ['nom', 'telephone'], 'seuil_casse_pct' => 50],
    ];
}

function pagePassage(int $n, bool $avecMail): string
{
    return '<html><body><h1>Cabinet ' . $n . '</h1><p>Tél 04 00 00 00 0' . ($n % 10) . '</p>'
        . ($avecMail ? '<a class="mel" href="mailto:c' . $n . '@exemple.test">mail</a>' : '') . '</body></html>';
}

/** @param  callable(int): bool  $avecMail */
function fauxSite(int $nb, callable $avecMail): void
{
    Http::swap(new Factory); // un second Http::fake s'ajoute au premier, qui gagne : repartir de zéro
    $liens = '';
    $faux = ['https://exemple.test/robots.txt' => Http::response('', 404), 'https://exemple.test/liste?p=2' => Http::response('', 200, ['Content-Type' => 'text/html'])];
    for ($i = 1; $i <= $nb; $i++) {
        $liens .= '<a href="/fiche/' . $i . '">f</a>';
        $faux['https://exemple.test/fiche/' . $i] = Http::response(pagePassage($i, $avecMail($i)), 200, ['Content-Type' => 'text/html']);
    }
    $faux['https://exemple.test/liste?p=1'] = Http::response($liens, 200, ['Content-Type' => 'text/html']);
    Http::fake($faux);
}

function lancerPassage(int $tranche, ?array $reference, int $plafond = 100, ?array &$recus = null): array
{
    $recus = [];

    return PassageRecetteJob::passer(
        'exemple.test',
        recettePassage(),
        ['delai_ms' => 500],
        $reference,
        $tranche,
        $plafond,
        0,
        function (array $lot) use (&$recus): void {
            $recus[] = $lot;
        },
        static function (int $ms): void {},
    );
}

test('refus avant toute lecture : interrupteur fermé, site absent ou non actif', function () {
    config(['collecte.sites_reel_enabled' => false]);
    expect(PassageRecetteJob::refus((object) ['statut' => 'actif']))->toBe('interrupteur_ferme');

    config(['collecte.sites_reel_enabled' => true]);
    expect(PassageRecetteJob::refus(null))->toBe('site_inconnu')
        ->and(PassageRecetteJob::refus((object) ['statut' => 'essai']))->toBe('site_non_actif')
        ->and(PassageRecetteJob::refus((object) ['statut' => 'actif']))->toBeNull(); // notice (route) et registre (fichier) présents
});

test('la notice et le registre sont des conditions du passage', function () {
    $source = (string) file_get_contents(app_path('Jobs/PassageRecetteJob.php'));
    expect($source)->toContain("Route::has('notice.collecte')")->and($source)->toContain('registre-traitements-collecte.md')
        ->and(is_file(base_path('../docs/crm/registre-traitements-collecte.md')))->toBeTrue();
});

test('plafond par site : le passage s\'arrête au plafond, sans lire plus de pages', function () {
    fauxSite(8, fn () => true);

    $r = lancerPassage(50, null, 4);

    expect($r['issue'])->toBe('arrete_plafond_passage')->and($r['arret'])->toBe('plafond_passage')
        ->and($r['compteurs']['requetes'])->toBeLessThanOrEqual(4);
    Http::assertNotSent(fn (Request $q): bool => str_ends_with($q->url(), '/fiche/6'));
});

test('tranche saine : ingérée, passage réussi, aucune requête SQL dans le cœur', function () {
    fauxSite(6, fn () => true);
    $sql = [];
    DB::listen(function ($q) use (&$sql) {
        $sql[] = $q->sql;
    });

    $r = lancerPassage(3, ['nom' => 1.0, 'telephone' => 1.0, 'email' => 1.0], 100, $recus);

    expect($sql)->toBe([])->and($r['issue'])->toBe('reussi')->and($recus)->toHaveCount(2)
        ->and($r['compteurs']['fiches_gardees'])->toBe(6)
        ->and($recus[0][0])->toHaveKeys(['url', 'nom', 'telephone'])
        ->and($recus[0][0]['url'])->toBe('https://exemple.test/fiche/1');
});

test('casse : un champ qui s\'effondre sous la référence arrête le passage « recette à réparer », tranche non ingérée', function () {
    // Les 3 premières fiches sont saines, les 3 suivantes n'ont plus d'e-mail (référence : 100 %).
    fauxSite(6, fn (int $i): bool => $i <= 3);

    $r = lancerPassage(3, ['nom' => 1.0, 'telephone' => 1.0, 'email' => 1.0], 100, $recus);

    expect($r['issue'])->toBe('arrete_recette_cassee')->and($r['arret'])->toBe('recette_a_reparer')
        ->and($recus)->toHaveCount(1)->and($recus[0])->toHaveCount(3)
        ->and($r['compteurs']['fiches_gardees'])->toBe(3);
});

test('sans référence, pas de contrôle de casse ; une baisse modérée ne casse rien', function () {
    fauxSite(6, fn (int $i): bool => $i % 2 === 0); // e-mail sur la moitié des fiches
    expect(lancerPassage(3, null)['issue'])->toBe('reussi');

    fauxSite(6, fn (int $i): bool => $i % 3 !== 0); // 2 sur 3 : au-dessus de la moitié de la référence 1,0
    expect(lancerPassage(3, ['email' => 1.0])['issue'])->toBe('reussi');
});

test('trancheCassee : champ absent de la référence ignoré, seuil à la moitié', function () {
    $ligne = static fn (?string $mel): array => ['_champs' => ['email' => $mel, 'nom' => 'A']];
    $lot = [$ligne('a'), $ligne(null)]; // 50 %

    expect(PassageRecetteJob::trancheCassee($lot, ['email' => 1.0]))->toBeFalse()   // 0,5 >= 0,5 × 1,0
        ->and(PassageRecetteJob::trancheCassee([$ligne(null), $ligne(null)], ['email' => 1.0]))->toBeTrue()
        ->and(PassageRecetteJob::trancheCassee([$ligne(null)], ['telephone' => 1.0]))->toBeTrue() // téléphone attendu, absent de la fiche
        ->and(PassageRecetteJob::trancheCassee([$ligne(null)], ['email' => 0.0]))->toBeFalse();
});

test('moteur navigateur : refusé, rien de lu', function () {
    Http::fake();
    $recette = recettePassage();
    $recette['moteur'] = 'navigateur';

    $r = PassageRecetteJob::passer('exemple.test', $recette, [], null, 50, 100, 0, static function (array $lot): void {});

    expect($r['arret'])->toBe('moteur_navigateur');
    Http::assertNothingSent();
});

test('planification fermée par drapeau : le passage est sauté tant que COLLECTE_SITES_PLANIFIEE est absent', function () {
    expect(config('collecte.sites_planifiee'))->toBeFalse();
    $console = (string) file_get_contents(base_path('routes/console.php'));
    expect($console)->toContain("config('collecte.sites_planifiee') !== true")->and($console)->toContain('PassageRecetteJob');
});

test('budget de durée : au-delà, arrêt propre « duree_max » (pause), et le timeout reste sous le retry_after de la file', function () {
    fauxSite(4, fn () => true);

    $r = PassageRecetteJob::passer(
        'exemple.test',
        recettePassage(),
        ['delai_ms' => 500],
        null,
        50,
        100,
        0,
        static function (array $lot): void {},
        static function (int $ms): void {},
        null,
        false,
        $faites,
        -1,
    );

    expect($r['issue'])->toBe('pause')->and($r['arret'])->toBe('duree_max')->and($r['compteurs']['fiches'])->toBe(0);
    expect((new PassageRecetteJob('s'))->timeout)->toBeLessThan((int) config('queue.connections.redis.retry_after'))
        ->and(PassageRecetteJob::DUREE_MAX)->toBeLessThan((new PassageRecetteJob('s'))->timeout);
});
