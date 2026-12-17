<?php

/**
 * V1-43b — détection automatique : robots.txt, sitemaps, JSON-LD (Person, RealEstateAgent, LocalBusiness), liens
 * tel: et mailto: en clair, brouillon de recette. Aucun réseau (`Http::fake`), site inventé `exemple.test`.
 * Le rapport ne contient que des NOMBRES et des types : jamais un téléphone ni une adresse e-mail lus.
 */

use App\Crm\Collecte\Recette\DetectionAuto;
use App\Crm\Collecte\Recette\ValidateurRecette;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\ResponseSequence;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

beforeEach(fn () => Carbon::setTestNow('2026-12-16 10:00:00'));
afterEach(fn () => Carbon::setTestNow());

const DA_NS = 'xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"';

function daAnalyser(?Closure $garde = null): array
{
    return (new DetectionAuto)->analyser('exemple.test', ['delai_ms' => 500], static function (int $ms): void {}, $garde);
}

function daPage(string $corps): ResponseSequence|PromiseInterface
{
    return Http::response('<html><head>' . $corps . '</head><body></body></html>', 200, ['Content-Type' => 'text/html']);
}

function daSite(): void
{
    $ld = '<script type="application/ld+json">{"@context":"https://schema.org","@graph":[{"@type":"RealEstateAgent","name":"Agence Exemple","telephone":"04 00 00 00 01"},{"@type":"Person","name":"Alex Exemple"}]}</script>';
    Http::fake([
        'https://exemple.test/robots.txt' => Http::response("User-agent: *\nDisallow: /prive/\nCrawl-delay: 2\nSitemap: https://exemple.test/sitemap.xml\nSitemap: https://autre.test/s.xml\n", 200, ['Content-Type' => 'text/plain']),
        'https://exemple.test/sitemap.xml' => Http::response('<urlset ' . DA_NS . '><url><loc>https://exemple.test/agence/1</loc></url><url><loc>https://exemple.test/agence/2</loc></url><url><loc>https://exemple.test/agence/3</loc></url><url><loc>https://exemple.test/contact</loc></url></urlset>', 200, ['Content-Type' => 'application/xml']),
        'https://exemple.test/' => daPage('<a href="tel:+33400000001">t</a><a href="mailto:a@exemple.test">m</a>'),
        'https://exemple.test/agence/1' => daPage($ld . '<a href="tel:0400000002">t</a>'),
        'https://exemple.test/agence/2' => daPage('<a href="mailto:b@exemple.test">m</a>'),
        'https://exemple.test/agence/3' => daPage(''),
        '*' => Http::response('', 404),
    ]);
}

test('détecte robots.txt, sitemap, types JSON-LD et liens tel:/mailto: en clair, en nombres seulement', function () {
    daSite();

    $r = daAnalyser();

    expect($r['robots'])->toMatchArray(['statut' => 'lu', 'sitemaps_declares' => 1, 'crawl_delay' => 2.0])
        ->and($r['sitemaps'])->toBe([['url' => 'https://exemple.test/sitemap.xml', 'index' => false, 'urls' => 4]])
        ->and($r['jsonld'])->toMatchArray(['RealEstateAgent' => 1, 'Person' => 1, 'LocalBusiness' => 0])
        ->and($r['liens'])->toBe(['tel' => 2, 'mailto' => 2, 'pages' => 4])
        ->and($r['arret'])->toBeNull()
        ->and(json_encode($r))->not->toContain('@exemple.test')->not->toContain('0400000');
    Http::assertNotSent(fn (Request $q): bool => str_contains($q->url(), 'autre.test'));
});

test('brouillon de recette : valide pour le validateur, sans valeur lue, champs d\'après ce qui a été vu', function () {
    daSite();

    $r = daAnalyser();

    expect($r['erreurs'])->toBe([])
        ->and($r['brouillon'])->toMatchArray(['format' => 'recette.v2', 'site' => 'exemple.test', 'moteur' => 'http'])
        ->and($r['brouillon']['decouverte'])->toMatchArray(['mode' => 'sitemap', 'depart' => 'https://exemple.test/sitemap.xml', 'filtre_url' => '/agence/[^/]+$'])
        ->and(array_keys($r['brouillon']['fiche']['champs']))->toBe(['nom', 'telephone', 'email'])
        ->and((new ValidateurRecette)->valider($r['brouillon'], 'exemple.test', false))->toBe([]);
});

test('sans sitemap déclaré : /sitemap.xml essayé ; rien trouvé = pas de brouillon, jamais de plantage', function () {
    Http::fake(['https://exemple.test/robots.txt' => Http::response('', 404), '*' => Http::response('', 404)]);

    $r = daAnalyser();

    expect($r['robots']['statut'])->toBe('absent')->and($r['sitemaps'])->toBe([])->and($r['brouillon'])->toBeNull();
    Http::assertSent(fn (Request $q): bool => $q->url() === 'https://exemple.test/sitemap.xml');
});

test('robots.txt qui interdit tout : rien n\'est lu hors robots.txt', function () {
    Http::fake(['https://exemple.test/robots.txt' => Http::response("User-agent: *\nDisallow: /\n", 200, ['Content-Type' => 'text/plain']), '*' => Http::response('x', 200)]);

    $r = daAnalyser();

    expect($r['robots'])->toMatchArray(['statut' => 'lu', 'interdit_racine' => true])->and($r['brouillon'])->toBeNull();
    Http::assertNotSent(fn (Request $q): bool => ! str_ends_with($q->url(), '/robots.txt'));
});

test('garde anti-SSRF : hôte refusé, aucune requête sortante', function () {
    Http::fake();

    $r = daAnalyser(static fn (string $u, array $p): array => ['ok' => false, 'reason' => 'ip privée', 'ip' => null]);

    expect($r['brouillon'])->toBeNull()->and($r['robots']['statut'])->toBe('illisible');
    Http::assertNothingSent();
});
