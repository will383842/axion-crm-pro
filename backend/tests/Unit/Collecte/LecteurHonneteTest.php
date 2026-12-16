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

test('ANTI-SSRF : une redirection vers une adresse interne n est jamais suivie', function (string $cible, string $statutAttendu) {
    Http::fake([
        'https://exemple.test/robots.txt' => Http::response('', 404),
        'https://exemple.test/sitemap.xml' => Http::response('', 302, ['Location' => $cible]),
        // Un VRAI sitemap pour tout le reste : si la cible etait suivie, le test verrait des urls.
        '*' => Http::response(SITEMAP, 200, ['Content-Type' => 'application/xml']),
    ]);

    $r = lecteurSansAttente()->lireSitemap('https://exemple.test/sitemap.xml');

    expect($r['statut'])->toBe($statutAttendu)->and($r['urls'])->toBe([]);
    Http::assertNotSent(fn (Request $q): bool => parse_url($q->url(), PHP_URL_HOST) !== 'exemple.test');
})->with([
    'metadonnees' => ['http://169.254.169.254/latest/meta-data/', 'injoignable'],
    'loopback' => ['http://127.0.0.1/admin', 'injoignable'],
    'reseau prive' => ['http://10.1.2.3/', 'injoignable'],
    // Un NOM d'hote interdit (liste noire) : refuse sans reseau ni DNS.
    'nom d hote interdit' => ['http://metadata.google.internal/', 'injoignable'],
    'v6 loopback' => ['http://[::1]/', 'illisible'],
    'v6 ULA' => ['http://[fd00::1]/', 'illisible'],
    'v6 mappee' => ['http://[::ffff:10.0.0.1]/', 'illisible'],
]);

test('urlValide refuse explicitement les IP decimale, octale, hexadecimale et courte', function (string $url) {
    expect(LecturePageAccueil::urlValide($url))->toBeFalse();

    Http::fake();
    lecteurSansAttente()->lirePage($url);
    lecteurSansAttente()->lireSitemap($url);
    Http::assertNothingSent();
})->with([
    'octale' => 'http://0177.0.0.1/',
    'hexa' => 'http://0x7f.0.0.1/',
    'courte' => 'http://127.1/',
    'decimale' => 'http://2130706433/',
    'hexa entiere' => 'http://0x7f000001/',
]);

test('urlValide garde un nom de domaine et une IP canonique (la garde SSRF tranche)', function () {
    expect(LecturePageAccueil::urlValide('https://exemple.test/a'))->toBeTrue()
        ->and(LecturePageAccueil::urlValide('https://sous.exemple.fr/'))->toBeTrue();
});

test('XXE en UTF-16 : le filtre DOCTYPE ne se contourne pas', function () {
    $xxe = '<?xml version="1.0" encoding="UTF-16"?><!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]><urlset><url><loc>https://exemple.test/&e;</loc></url></urlset>';

    expect(LecteurHonnete::analyserSitemap(mb_convert_encoding($xxe, 'UTF-16'), 'https://exemple.test/s'))->toBeNull()
        ->and(LecteurHonnete::analyserSitemap(mb_convert_encoding($xxe, 'UTF-16LE'), 'https://exemple.test/s'))->toBeNull();
});

test('un corps qui ne commence pas par < est refuse ; un BOM UTF-8 est toleré', function () {
    expect(LecteurHonnete::analyserSitemap('x' . SITEMAP, 'https://exemple.test/s'))->toBeNull()
        ->and(LecteurHonnete::analyserSitemap("\xEF\xBB\xBF" . SITEMAP, 'https://exemple.test/sitemap.xml')['urls'] ?? null)
        ->toBe(['https://exemple.test/a', 'https://exemple.test/b']);
});

test('redirection 301 vers www. : le filtre meme site compare a l adresse d ARRIVEE', function () {
    $www = '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><url><loc>https://www.exemple.test/a</loc></url><url><loc>https://exemple.test/hors</loc></url></urlset>';
    Http::fake([
        'https://exemple.test/robots.txt' => Http::response('', 404),
        'https://www.exemple.test/robots.txt' => Http::response("User-agent: *\nAllow: /", 200, ['Content-Type' => 'text/plain']),
        'https://exemple.test/sitemap.xml' => Http::response('', 301, ['Location' => 'https://www.exemple.test/sitemap.xml']),
        'https://www.exemple.test/sitemap.xml' => Http::response($www, 200, ['Content-Type' => 'application/xml']),
    ]);

    $r = lecteurSansAttente()->lireSitemap('https://exemple.test/sitemap.xml');

    expect($r['statut'])->toBe('site')->and($r['urls'])->toBe(['https://www.exemple.test/a']);
});

test('image:loc et video:loc ne sont pas des adresses de pages', function () {
    $xml = '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:image="http://www.google.com/schemas/sitemap-image/1.1">'
        . '<url><loc>https://exemple.test/a</loc><image:image><image:loc>https://exemple.test/photo.jpg</image:loc></image:image></url></urlset>';
    $autreEspace = '<urlset xmlns="http://exemple.test/autre"><url><loc>https://exemple.test/x</loc></url></urlset>';

    expect(LecteurHonnete::analyserSitemap($xml, 'https://exemple.test/s')['urls'])->toBe(['https://exemple.test/a'])
        ->and(LecteurHonnete::analyserSitemap($autreEspace, 'https://exemple.test/s')['urls'] ?? [])->toBe([]);
});

test('redirection vers un AUTRE site : statut distinct, robots.txt du nouveau site lu avant tout', function () {
    Http::fake([
        'https://exemple.test/robots.txt' => Http::response('', 404),
        'https://exemple.test/page' => Http::response('', 301, ['Location' => 'https://autre.test/page']),
        'https://autre.test/robots.txt' => Http::response("User-agent: *\nDisallow: /", 200, ['Content-Type' => 'text/plain']),
        'https://autre.test/page' => Http::response('<html>SECRET</html>', 200, ['Content-Type' => 'text/html']),
    ]);

    $brut = (new LecturePageAccueil(4, 6, 0, static function (int $ms): void {}))->lire(['https://exemple.test/page'], true, false, true);
    expect($brut['https://exemple.test/page']['statut'])->toBe('redirige_autre_site')
        ->and($brut['https://exemple.test/page']['redirection'])->toBe('https://autre.test/page');
    Http::assertNotSent(fn (Request $q): bool => $q->url() === 'https://autre.test/page');

    $r = lecteurSansAttente()->lirePage('https://exemple.test/page');
    expect($r['statut'])->toBe('robots-interdit')->and($r['corps'])->toBe('');
    Http::assertNotSent(fn (Request $q): bool => $q->url() === 'https://autre.test/page');
});

test('sitemap .xml.gz (application/gzip, sans Content-Encoding) lu ; text/plain refuse', function () {
    Http::fake([
        'https://exemple.test/robots.txt' => Http::response('', 404),
        'https://exemple.test/sitemap.xml.gz' => Http::response(gzencode(SITEMAP), 200, ['Content-Type' => 'application/gzip']),
        'https://exemple.test/x-gzip.xml.gz' => Http::response(gzencode(SITEMAP), 200, ['Content-Type' => 'application/x-gzip']),
        'https://exemple.test/liste.txt' => Http::response("https://exemple.test/a\nhttps://exemple.test/b", 200, ['Content-Type' => 'text/plain']),
    ]);

    expect(lecteurSansAttente()->lireSitemap('https://exemple.test/sitemap.xml.gz')['urls'])->toBe(['https://exemple.test/a', 'https://exemple.test/b'])
        ->and(lecteurSansAttente()->lireSitemap('https://exemple.test/x-gzip.xml.gz')['urls'])->toBe(['https://exemple.test/a', 'https://exemple.test/b'])
        ->and(lecteurSansAttente()->lireSitemap('https://exemple.test/liste.txt')['statut'])->toBe('illisible');
});

test('sitemap : bombe gzip refusee, corps trop gros = statut trop-gros', function () {
    $enorme = '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . str_repeat(' ', LecturePageAccueil::CORPS_MAX + 10) . '</urlset>';
    Http::fake([
        'https://exemple.test/robots.txt' => Http::response('', 404),
        'https://exemple.test/bombe.xml.gz' => Http::response(gzencode($enorme), 200, ['Content-Type' => 'application/gzip']),
        'https://exemple.test/gros.xml' => Http::response($enorme, 200, ['Content-Type' => 'application/xml']),
    ]);

    expect(lecteurSansAttente()->lireSitemap('https://exemple.test/bombe.xml.gz')['statut'])->toBe('illisible')
        ->and(lecteurSansAttente()->lireSitemap('https://exemple.test/gros.xml')['statut'])->toBe('trop-gros');
});
