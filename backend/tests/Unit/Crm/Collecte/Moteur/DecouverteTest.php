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

function decouvrir(array $d, array $reglages = []): array
{
    return (new Decouverte(new Transport('exemple.test'), new Rythme($reglages, 0, static function (int $ms): void {}), 'exemple.test'))->decouvrir($d);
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
