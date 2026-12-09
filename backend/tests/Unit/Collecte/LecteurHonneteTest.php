<?php

/**
 * V1-18 — le lecteur commun honnête : sitemaps XML, robots.txt, anti-SSRF.
 * Aucun appel réseau : `Http::fake`, domaines en `.test`, adresses littérales
 * pour la garde (le banc ne résout pas de vrais noms).
 */

use App\Crm\Collecte\LecteurHonnete;
use App\Crm\Presse\LecturePageAccueil;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

function lecteurSansAttente(): LecteurHonnete
{
    return new LecteurHonnete(new LecturePageAccueil(4, 6, 0, static function (int $ms): void {}));
}

const SITEMAP = '<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'
    . '<url><loc>https://exemple.test/a</loc></url><url><loc>https://exemple.test/b</loc></url>'
    . '<url><loc>https://autre.test/hors-site</loc></url><url><loc>ftp://exemple.test/x</loc></url></urlset>';

test('un sitemap XML est lu (il était refusé : type non HTML)', function () {
    Http::fake([
        'https://exemple.test/robots.txt' => Http::response('User-agent: *' . "\n" . 'Allow: /', 200, ['Content-Type' => 'text/plain']),
        'https://exemple.test/sitemap.xml' => Http::response(SITEMAP, 200, ['Content-Type' => 'application/xml']),
    ]);

    $r = lecteurSansAttente()->lireSitemap('https://exemple.test/sitemap.xml');

    expect($r['statut'])->toBe('site')
        ->and($r['index'])->toBeFalse()
        ->and($r['urls'])->toBe(['https://exemple.test/a', 'https://exemple.test/b']);
});

test('l ancien chemin (page HTML) refuse toujours un type XML', function () {
    Http::fake([
        'https://exemple.test/robots.txt' => Http::response('', 404),
        'https://exemple.test/sitemap.xml' => Http::response(SITEMAP, 200, ['Content-Type' => 'application/xml']),
    ]);
    $lecteur = new LecturePageAccueil(4, 6, 0, static function (int $ms): void {});

    expect($lecteur->lire(['https://exemple.test/sitemap.xml'])['https://exemple.test/sitemap.xml']['statut'])->toBe('illisible');
});

test('un sitemapindex est reconnu ; un HTML pris pour un sitemap est refuse', function () {
    $index = '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><sitemap><loc>https://exemple.test/s1.xml</loc></sitemap></sitemapindex>';

    expect(LecteurHonnete::analyserSitemap($index, 'https://exemple.test/sitemap.xml'))
        ->toBe(['index' => true, 'urls' => ['https://exemple.test/s1.xml']])
        ->and(LecteurHonnete::analyserSitemap('<html><body>pas un sitemap</body></html>', 'https://exemple.test/s'))->toBeNull()
        ->and(LecteurHonnete::analyserSitemap('pas du xml', 'https://exemple.test/s'))->toBeNull();
});

test('un DOCTYPE ou une entité externe dans le sitemap est refuse (XXE)', function () {
    $xxe = '<?xml version="1.0"?><!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]><urlset><url><loc>https://exemple.test/&e;</loc></url></urlset>';

    expect(LecteurHonnete::analyserSitemap($xxe, 'https://exemple.test/s'))->toBeNull();
});

test('robots.txt interdit : le sitemap n est pas demande', function () {
    Http::fake([
        'https://exemple.test/robots.txt' => Http::response("User-agent: *\nDisallow: /", 200, ['Content-Type' => 'text/plain']),
        '*' => Http::response(SITEMAP, 200, ['Content-Type' => 'application/xml']),
    ]);

    $r = lecteurSansAttente()->lireSitemap('https://exemple.test/sitemap.xml');

    expect($r['statut'])->toBe('robots-interdit')->and($r['urls'])->toBe([]);
    Http::assertNotSent(fn (Request $q): bool => $q->url() === 'https://exemple.test/sitemap.xml');
});

test('ANTI-SSRF : adresses internes refusees, rien n est envoye', function (string $url) {
    Http::fake();

    expect(LecteurHonnete::refus($url))->not->toBeNull();
    lecteurSansAttente()->lirePage($url);
    lecteurSansAttente()->lireSitemap($url);

    Http::assertNothingSent();
})->with([
    'loopback v4' => 'http://127.0.0.1/sitemap.xml',
    'loopback v4 autre' => 'http://127.1.2.3/',
    '10/8' => 'http://10.0.0.5/',
    '172.16/12' => 'http://172.16.4.4/',
    '192.168/16' => 'http://192.168.1.10/',
    'link-local metadonnees' => 'http://169.254.169.254/latest/meta-data/',
    'CGNAT' => 'http://100.64.0.1/',
    'non specifiee' => 'http://0.0.0.0/',
    'loopback v6' => 'http://[::1]/',
    'ULA v6' => 'http://[fd00::1]/',
    'link-local v6' => 'http://[fe80::1]/',
    'v6 mappee loopback' => 'http://[::ffff:127.0.0.1]/',
    'v6 mappee metadonnees' => 'http://[::ffff:169.254.169.254]/',
    'localhost' => 'http://localhost/',
    'port interdit' => 'http://exemple.test:8080/',
]);

test('ANTI-SSRF : une adresse publique n est pas refusee (temoin)', function () {
    expect(LecteurHonnete::refus('https://exemple.test/'))->toBeNull()
        ->and(LecteurHonnete::refus('http://8.8.8.8/'))->toBeNull();
});

test('ANTI-SSRF : une redirection vers une adresse interne n est jamais suivie', function (string $cible) {
    Http::fake([
        'https://exemple.test/robots.txt' => Http::response('', 404),
        'https://exemple.test/sitemap.xml' => Http::response('', 302, ['Location' => $cible]),
        '*' => Http::response('SECRET', 200, ['Content-Type' => 'application/xml']),
    ]);

    $r = lecteurSansAttente()->lireSitemap('https://exemple.test/sitemap.xml');

    expect($r['statut'])->not->toBe('site')->and($r['urls'])->toBe([]);
    Http::assertNotSent(fn (Request $q): bool => $q->url() === $cible);
})->with([
    'metadonnees' => 'http://169.254.169.254/latest/meta-data/',
    'loopback' => 'http://127.0.0.1/admin',
    'reseau prive' => 'http://10.1.2.3/',
    'v6 loopback' => 'http://[::1]/',
    'v6 ULA' => 'http://[fd00::1]/',
    'v6 mappee' => 'http://[::ffff:10.0.0.1]/',
]);
