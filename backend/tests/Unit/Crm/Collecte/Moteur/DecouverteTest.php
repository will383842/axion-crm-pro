<?php

/**
 * V1-37 — découverte : sitemap (index compris), pagination numérotée, listes par ville, api_json.
 * Aucun réseau : `Http::fake`, domaines en `.test`.
 */

use App\Crm\Collecte\Moteur\Decouverte;
use App\Crm\Collecte\Moteur\Rythme;
use App\Crm\Collecte\Moteur\Transport;
use Carbon\Carbon;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(fn () => Carbon::setTestNow('2026-12-16 10:00:00'));
afterEach(fn () => Carbon::setTestNow());

function decouvrir(array $d, array $reglages = [], ?Closure $horloge = null): array
{
    return (new Decouverte(new Transport('exemple.test'), new Rythme($reglages, 0, static function (int $ms): void {}), 'exemple.test', $horloge))->decouvrir($d);
}

function html(string $corps): PromiseInterface
{
    return Http::response('<html><body>' . $corps . '</body></html>', 200, ['Content-Type' => 'text/html; charset=utf-8']);
}

const NS = 'xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"';

test('sitemap : index suivi, filtre_url appliqué, hors site ignoré', function () {
    Http::fake([
        'https://exemple.test/robots.txt' => Http::response('', 404),
        'https://exemple.test/sitemap.xml' => Http::response('<sitemapindex ' . NS . '><sitemap><loc>https://exemple.test/s1.xml</loc></sitemap><sitemap><loc>https://autre.test/s.xml</loc></sitemap></sitemapindex>', 200, ['Content-Type' => 'application/xml']),
        'https://exemple.test/s1.xml' => Http::response('<urlset ' . NS . '><url><loc>https://exemple.test/fiche/1</loc></url><url><loc>https://exemple.test/blog/x</loc></url></urlset>', 200, ['Content-Type' => 'text/xml']),
    ]);

    expect(decouvrir(['mode' => 'sitemap', 'depart' => 'https://exemple.test/sitemap.xml', 'filtre_url' => '/fiche/\d+$']))
        ->toMatchArray(['urls' => ['https://exemple.test/fiche/1'], 'arret' => null]);
    Http::assertNotSent(fn (Request $q): bool => str_contains($q->url(), 'autre.test'));
});

test('pagination numérotée : arrêt sur la première page sans fiche nouvelle', function () {
    Http::fake([
        'https://exemple.test/robots.txt' => Http::response('', 404),
        'https://exemple.test/annuaire?page=1' => html('<a href="/fiche/1">1</a><a href="/fiche/2#haut">2</a><a href="https://autre.test/fiche/9">x</a>'),
        'https://exemple.test/annuaire?page=2' => html('<a href="fiche/3">3</a><a href="/fiche/1">1</a>'),
        'https://exemple.test/annuaire?page=3' => html('<a href="/fiche/1">déjà vue</a>'),
        '*' => html('ne doit pas être lue'),
    ]);

    $r = decouvrir(['mode' => 'pagination', 'filtre_url' => '/fiche/\d+$', 'pagination' => ['modele' => 'https://exemple.test/annuaire?page={n}', 'max_pages' => 10, 'arret_si_vide' => true]]);

    expect($r['urls'])->toBe(['https://exemple.test/fiche/1', 'https://exemple.test/fiche/2', 'https://exemple.test/fiche/3'])
        ->and($r['pages'])->toBe(3);
});

test('listes par ville : départ → pages de ville sous le même chemin → fiches', function () {
    Http::fake([
        'https://exemple.test/robots.txt' => Http::response('', 404),
        'https://exemple.test/villes' => html('<a href="/villes/lyon">Lyon</a><a href="/villes/nantes">Nantes</a><a href="/contact">c</a>'),
        'https://exemple.test/villes/lyon' => html('<a href="/fiche/10">a</a>'),
        'https://exemple.test/villes/nantes' => html('<a href="/fiche/11">b</a>'),
        '*' => html('ne doit pas être lue'),
    ]);

    expect(decouvrir(['mode' => 'listes', 'depart' => 'https://exemple.test/villes', 'filtre_url' => '/fiche/\d+$'])['urls'])
        ->toBe(['https://exemple.test/fiche/10', 'https://exemple.test/fiche/11']);
    Http::assertNotSent(fn (Request $q): bool => $q->url() === 'https://exemple.test/contact');
});

test('api_json paginé : éléments de la liste, arrêt sur page vide', function () {
    Http::fake([
        'https://exemple.test/robots.txt' => Http::response('', 404),
        'https://exemple.test/api?p=1' => Http::response(['data' => [['nom' => 'A'], ['nom' => 'B']]], 200),
        'https://exemple.test/api?p=2' => Http::response(['data' => []], 200),
    ]);

    $r = decouvrir(['mode' => 'api_json', 'depart' => 'https://exemple.test/api?p={n}', 'pagination' => ['max_pages' => 5]]);

    expect($r['elements'])->toBe([['nom' => 'A'], ['nom' => 'B']])->and($r['pages'])->toBe(2);
});

test('429 en cours de route : la découverte s’arrête avec le motif', function () {
    Http::fake([
        'https://exemple.test/robots.txt' => Http::response('', 404),
        'https://exemple.test/l?p=1' => html('<a href="/fiche/1">1</a>'),
        'https://exemple.test/l?p=2' => Http::response('', 429),
        '*' => html('<a href="/fiche/9">9</a>'),
    ]);

    $r = decouvrir(['mode' => 'pagination', 'pagination' => ['modele' => 'https://exemple.test/l?p={n}', 'max_pages' => 5, 'arret_si_vide' => false]]);

    expect($r)->toMatchArray(['urls' => ['https://exemple.test/fiche/1'], 'arret' => 'http_429', 'pages' => 2]);
});

test('sitemap : file dédoublonnée par clés, ajouts plafonnés à SITEMAPS_MAX', function () {
    $index = '<sitemapindex ' . NS . '>' . implode('', array_map(fn (int $i): string => "<sitemap><loc>https://exemple.test/s$i.xml</loc></sitemap>", array_merge(range(1, 40), [1, 1, 2]))) . '</sitemapindex>';
    Http::fake([
        'https://exemple.test/robots.txt' => Http::response('', 404),
        'https://exemple.test/sitemap.xml' => Http::response($index, 200, ['Content-Type' => 'application/xml']),
        '*' => Http::response('<urlset ' . NS . '><url><loc>https://exemple.test/fiche/1</loc></url></urlset>', 200, ['Content-Type' => 'application/xml']),
    ]);

    $r = decouvrir(['mode' => 'sitemap', 'depart' => 'https://exemple.test/sitemap.xml']);

    // départ + 19 sous-sitemaps = 20 au plus ; chacun lu UNE fois.
    expect($r['urls'])->toBe(['https://exemple.test/fiche/1']);
    Http::assertSentCount(1 + 20);
    Http::assertSent(fn (Request $q): bool => $q->url() === 'https://exemple.test/s19.xml');
    Http::assertNotSent(fn (Request $q): bool => $q->url() === 'https://exemple.test/s20.xml');
});

test('sitemap : les hôtes du même site (sous-domaines) sont acceptés, un autre site non', function () {
    Http::fake([
        'https://exemple.test/robots.txt' => Http::response('', 404),
        'https://www.exemple.test/robots.txt' => Http::response('', 404),
        'https://exemple.test/sitemap.xml' => Http::response('<sitemapindex ' . NS . '><sitemap><loc>https://www.exemple.test/s1.xml</loc></sitemap></sitemapindex>', 200, ['Content-Type' => 'application/xml']),
        'https://www.exemple.test/s1.xml' => Http::response('<urlset ' . NS . '><url><loc>https://www.exemple.test/fiche/1</loc></url><url><loc>https://exemple.test.evil.test/fiche/2</loc></url></urlset>', 200, ['Content-Type' => 'application/xml']),
    ]);

    expect(decouvrir(['mode' => 'sitemap', 'depart' => 'https://exemple.test/sitemap.xml'])['urls'])->toBe(['https://www.exemple.test/fiche/1']);
});

test('sitemap .xml.gz en application/octet-stream : lu', function () {
    Http::fake([
        'https://exemple.test/robots.txt' => Http::response('', 404),
        'https://exemple.test/sitemap.xml.gz' => Http::response(gzencode('<urlset ' . NS . '><url><loc>https://exemple.test/fiche/1</loc></url></urlset>'), 200, ['Content-Type' => 'application/octet-stream']),
    ]);

    expect(decouvrir(['mode' => 'sitemap', 'depart' => 'https://exemple.test/sitemap.xml.gz'])['urls'])->toBe(['https://exemple.test/fiche/1']);
});

test('budget de temps par page : les liens au-delà sont ignorés', function () {
    $liens = implode('', array_map(fn (int $i): string => "<a href=\"/fiche/$i\">x</a>", range(1, 50)));
    Http::fake([
        'https://exemple.test/robots.txt' => Http::response('', 404),
        'https://exemple.test/l?p=1' => html($liens),
    ]);
    $ns = 0;
    $horloge = function () use (&$ns): int {
        return $ns += 500_000_000; // 0,5 s par lecture de l'horloge
    };

    $r = decouvrir(['mode' => 'pagination', 'filtre_url' => '/fiche/\d+$', 'pagination' => ['modele' => 'https://exemple.test/l?p={n}', 'max_pages' => 1]], horloge: $horloge);

    expect(count($r['urls']))->toBeGreaterThan(0)->toBeLessThan(10);
});

test('reprise : une liste coupée repart de sa première page non lue, sans en relire une seule', function (array $d) {
    $loc = static fn (string ...$c): string => implode('', array_map(static fn (string $u): string => "<url><loc>https://exemple.test{$u}</loc></url>", $c));
    $xml = static fn (string $corps): PromiseInterface => Http::response($corps, 200, ['Content-Type' => 'text/xml']);
    Http::fake([
        'https://exemple.test/robots.txt' => Http::response('', 404),
        'https://exemple.test/sitemap.xml' => $xml('<sitemapindex ' . NS . '><sitemap><loc>https://exemple.test/s1.xml</loc></sitemap><sitemap><loc>https://exemple.test/s2.xml</loc></sitemap></sitemapindex>'),
        'https://exemple.test/s1.xml' => $xml('<urlset ' . NS . '>' . $loc('/fiche/1', '/fiche/2') . '</urlset>'),
        'https://exemple.test/s2.xml' => $xml('<urlset ' . NS . '>' . $loc('/fiche/3') . '</urlset>'),
        'https://exemple.test/villes' => html('<a href="/villes/a">a</a><a href="/villes/b">b</a>'),
        'https://exemple.test/villes/a' => html('<a href="/fiche/1">1</a><a href="/fiche/2">2</a>'),
        'https://exemple.test/villes/b' => html('<a href="/fiche/3">3</a>'),
    ]);
    [$etat, $lancements] = [null, 0];
    do {
        // Deux requêtes par lancement : robots.txt et une page de liste.
        $r = (new Decouverte(new Transport('exemple.test'), new Rythme(['plafond_passage' => 2], 0, static function (int $ms): void {}), 'exemple.test'))->decouvrir($d, $etat);
        $etat = $r['etat'];
    } while ($r['arret'] !== null && ++$lancements < 10);

    expect($r['urls'])->toBe(['https://exemple.test/fiche/1', 'https://exemple.test/fiche/2', 'https://exemple.test/fiche/3'])
        ->and($r['incomplet'])->toBeNull()->and($etat['fini'])->toBeTrue();
    $lues = Http::recorded(fn (Request $q): bool => ! str_ends_with($q->url(), '/robots.txt'))->map(fn (array $p): string => $p[0]->url())->all();
    expect($lues)->toHaveCount(3)->and(array_unique($lues))->toHaveCount(3);
})->with([
    'sitemap' => [['mode' => 'sitemap', 'depart' => 'https://exemple.test/sitemap.xml', 'filtre_url' => '/fiche/\d+$']],
    'listes' => [['mode' => 'listes', 'depart' => 'https://exemple.test/villes', 'filtre_url' => '/fiche/\d+$']],
]);
