<?php

/**
 * V1-41 — essai d'une recette sur 5 fiches au plus : AUCUNE requête SQL pendant l'essai (donc rien dans les tables
 * de personnes), fiches gardées en mémoire seulement, taux de remplissage par champ. Réseau : `Http::fake`.
 */

use App\Contracts\BanGeocoder;
use App\Data\Sources\GeocodeResult;
use App\Crm\Collecte\Moteur\NormaliseFiche;
use App\Jobs\EssaiRecetteJob;
use Illuminate\Support\Facades\Cache;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Carbon::setTestNow('2026-12-16 10:00:00');
    config(['app.timezone' => 'UTC']);
    app()->instance(BanGeocoder::class, new class implements BanGeocoder
    {
        public function geocode(string $address, ?string $postcode = null): ?GeocodeResult
        {
            throw new RuntimeException('Aucun appel BAN pendant un essai.');
        }
    });
});
afterEach(fn () => Carbon::setTestNow());

function recetteEssai(): array
{
    return [
        'format' => 'recette.v2', 'site' => 'exemple.test', 'moteur' => 'http',
        'decouverte' => ['mode' => 'pagination', 'filtre_url' => '/fiche/\d+$', 'pagination' => ['modele' => 'https://exemple.test/liste?p={n}', 'max_pages' => 50, 'arret_si_vide' => true]],
        'fiche' => ['champs' => [
            'nom' => [['css' => 'h1']],
            'telephone' => [['regex' => '0[1-9](?:[ .]?\d{2}){4}']],
            'email' => [['attr' => 'a.mel@href']],
            'code_postal' => [['css' => '.cp']],
        ]],
        'controle' => ['champs_attendus' => ['nom', 'telephone'], 'seuil_casse_pct' => 50],
    ];
}

function fichePage(int $n, bool $avecMail = true, bool $avecContact = true): string
{
    return '<html><body><h1>Cabinet ' . $n . '</h1>' . ($avecContact ? '<p>Tél 04 00 00 00 0' . ($n % 10) . '</p>' : '')
        . ($avecMail ? '<a class="mel" href="mailto:c' . $n . '@exemple.test">mail</a>' : '') . '<span class="cp">69003</span></body></html>';
}

function htmlOk(string $corps)
{
    return Http::response($corps, 200, ['Content-Type' => 'text/html']);
}

test('essai : 5 fiches au plus, taux de remplissage par champ, aucune requête SQL', function () {
    $liens = '';
    for ($i = 1; $i <= 8; $i++) {
        $liens .= '<a href="/fiche/' . $i . '">f</a>';
    }
    $faux = ['https://exemple.test/robots.txt' => Http::response('', 404), 'https://exemple.test/liste?p=1' => htmlOk($liens), 'https://exemple.test/liste?p=2' => htmlOk('')];
    for ($i = 1; $i <= 8; $i++) {
        $faux['https://exemple.test/fiche/' . $i] = htmlOk(fichePage($i, $i <= 4)); // e-mail sur 4 pages sur 5 lues
    }
    Http::fake($faux);
    $requetes = [];
    DB::listen(function ($q) use (&$requetes) {
        $requetes[] = $q->sql;
    });

    $r = EssaiRecetteJob::essayer('exemple.test', recetteEssai(), ['delai_ms' => 500], 0, static function (int $ms): void {});

    expect($requetes)->toBe([])
        ->and($r['fiches'])->toBe(5)
        ->and($r['pages'])->toBe(5)
        ->and($r['remplissage']['nom'])->toBe(1.0)
        ->and($r['remplissage']['telephone'])->toBe(1.0)
        ->and($r['remplissage']['email'])->toBe(0.8)
        ->and($r['remplissage']['code_postal'])->toBe(1.0)
        ->and($r['remplissage']['prenom'])->toBe(0.0)
        ->and($r['arret'])->toBeNull()
        ->and($r['issue'])->toBe('reussi')
        ->and(json_encode($r['compteurs']))->not->toContain('@');
    Http::assertNotSent(fn (Request $q): bool => str_ends_with($q->url(), '/fiche/6'));
});

test('essai : une page sans contact ne donne pas de fiche et fait baisser le taux', function () {
    Http::fake([
        'https://exemple.test/robots.txt' => Http::response('', 404),
        'https://exemple.test/liste?p=1' => htmlOk('<a href="/fiche/1">a</a><a href="/fiche/2">b</a>'),
        'https://exemple.test/liste?p=2' => htmlOk(''),
        'https://exemple.test/fiche/1' => htmlOk(fichePage(1)),
        'https://exemple.test/fiche/2' => htmlOk(fichePage(2, false, false)),
    ]);

    $r = EssaiRecetteJob::essayer('exemple.test', recetteEssai(), [], 0, static function (int $ms): void {});

    expect($r['pages'])->toBe(2)->and($r['fiches'])->toBe(1)
        ->and($r['compteurs']['sans_contact'])->toBe(1)
        ->and($r['remplissage']['nom'])->toBe(0.5);
});

test('essai : un 403 arrête l\'essai avec son motif, sans fiche, issue de refus du site', function () {
    Http::fake([
        'https://exemple.test/robots.txt' => Http::response('', 404),
        '*' => Http::response('interdit', 403),
    ]);

    $r = EssaiRecetteJob::essayer('exemple.test', recetteEssai(), [], 0, static function (int $ms): void {});

    expect($r['arret'])->toBe('http_403')->and($r['fiches'])->toBe(0)->and($r['issue'])->toBe('arrete_refus_site');
});

test('essai : hôte privé refusé par la garde anti-SSRF, aucune requête sortante', function () {
    Http::fake();
    $recette = recetteEssai();
    $recette['site'] = 'localhost.test';
    $recette['decouverte']['pagination']['modele'] = 'https://localhost.test/liste?p={n}';

    $r = EssaiRecetteJob::essayer('localhost.test', $recette, [], 0, static function (int $ms): void {}, static fn (string $u, array $p): array => ['ok' => false, 'reason' => 'ip privée', 'ip' => null]);

    expect($r['fiches'])->toBe(0);
    Http::assertNothingSent();
});

test('essai : moteur navigateur refusé (recette cassée), rien de lu', function () {
    Http::fake();
    $recette = recetteEssai();
    $recette['moteur'] = 'navigateur';

    $r = EssaiRecetteJob::essayer('exemple.test', $recette, [], 0, static function (int $ms): void {});

    expect($r['issue'])->toBe('arrete_recette_cassee')->and($r['arret'])->toBe('moteur_navigateur');
    Http::assertNothingSent();
});

test('le job ne nomme aucune table de personnes', function () {
    $source = (string) file_get_contents(app_path('Jobs/EssaiRecetteJob.php'));
    foreach (['personnes', 'contacts', 'companies', 'dirigeants', 'abonnements'] as $table) {
        expect($source)->not->toMatch('/(?:table\(|FROM|INTO|UPDATE)\s*[\'"]?\s*' . $table . '\b/i');
    }
});

test('B3 un essai n\'écrit rien dans le cache partagé collecte:ban-ville:* (ville seule, sans géocodage)', function () {
    Cache::flush();
    $recette = recetteEssai();
    $recette['fiche']['champs']['ville'] = [['css' => '.ville']];
    unset($recette['fiche']['champs']['code_postal']);
    Http::fake([
        'https://exemple.test/robots.txt' => Http::response('', 404),
        'https://exemple.test/liste?p=1' => htmlOk('<a href="/fiche/1">a</a>'),
        'https://exemple.test/liste?p=2' => htmlOk(''),
        'https://exemple.test/fiche/1' => htmlOk('<h1>Cabinet</h1><p>Tél 04 00 00 00 01</p><span class="ville">Lyon</span>'),
    ]);

    $r = EssaiRecetteJob::essayer('exemple.test', $recette, ['delai_ms' => 500], 0, static function (int $ms): void {});

    expect($r['fiches'])->toBe(1)
        ->and(Cache::has('collecte:ban-ville:' . sha1('lyon')))->toBeFalse();
});

test('B3 NormaliseFiche sans géocodage : ni cache, ni géocodeur, ville ambiguë comptée', function () {
    Cache::flush();
    $n = new NormaliseFiche(null, false);

    $f = $n->normaliser(['telephone' => '04 00 00 00 01', 'ville' => 'Lyon']);

    expect($f['departement'])->toBeNull()->and($n->compteurs()['ville_ambigue'])->toBe(1)
        ->and(Cache::has('collecte:ban-ville:' . sha1('lyon')))->toBeFalse();
});

test('m1 reglagesDuRythme garde la minute et les jours du site', function () {
    $site = (object) ['delai_ms' => 3000, 'concurrence' => 1, 'plage_horaire' => '09:30-18:15', 'jours' => '{1,2,3,4,5}', 'plafond_jour' => 50];

    $r = EssaiRecetteJob::reglagesDuRythme($site);

    expect($r)->toMatchArray(['debut_min' => 570, 'fin_min' => 1095, 'jours' => [1, 2, 3, 4, 5], 'plafond_jour' => 50]);
    expect(EssaiRecetteJob::reglagesDuRythme((object) ['delai_ms' => 3000, 'concurrence' => 1, 'plage_horaire' => '09:00-19:00', 'jours' => [6, 7], 'plafond_jour' => null]))
        ->toMatchArray(['debut_min' => 540, 'fin_min' => 1140, 'jours' => [6, 7]])->not->toHaveKey('plafond_jour');
});
