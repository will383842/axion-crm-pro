<?php

/**
 * V1-19 — la lecture des mentions légales respecte robots.txt et attend entre
 * deux requêtes. Banc local : `Http::fake`, domaines `.test`, horloge simulée
 * (le « sommeil » est enregistré, jamais vécu).
 */

use App\Crm\Presse\LecturePageAccueil;
use App\Services\Legal\MentionsLegalesScraperService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

function mlrServiceAvecHorloge(array &$attentes, int $delaiMs = 1000): MentionsLegalesScraperService
{
    return new MentionsLegalesScraperService(null, new LecturePageAccueil(4, 6, $delaiMs, static function (int $ms) use (&$attentes): void {
        $attentes[] = $ms;
    }));
}

function mlrPage(): string
{
    return str_repeat('Texte de mentions légales fictif. ', 30) . ' contact@exemple.test et 01 23 45 67 89 ';
}

test('robots.txt interdit : aucune page n est demandée', function () {
    Http::fake([
        'https://exemple.test/robots.txt' => Http::response("User-agent: *\nDisallow: /", 200, ['Content-Type' => 'text/plain']),
        '*' => Http::response(mlrPage(), 200),
    ]);
    $attentes = [];

    $texte = mlrServiceAvecHorloge($attentes)->fetchPagesText('https://exemple.test');

    expect($texte)->toBeNull();
    Http::assertSentCount(1); // robots.txt seul
    Http::assertNotSent(fn (Request $q): bool => $q->url() !== 'https://exemple.test/robots.txt');
});

test('un chemin interdit n est pas demandé, les autres le sont', function () {
    Http::fake([
        'https://exemple.test/robots.txt' => Http::response("User-agent: *\nDisallow: /contact", 200, ['Content-Type' => 'text/plain']),
        'https://exemple.test/mentions-legales' => Http::response(mlrPage(), 200),
        '*' => Http::response('', 404),
    ]);
    $attentes = [];

    $texte = mlrServiceAvecHorloge($attentes)->fetchPagesText('https://exemple.test');

    expect($texte)->toContain('contact@exemple.test');
    Http::assertNotSent(fn (Request $q): bool => str_contains($q->url(), '/contact'));
    Http::assertSent(fn (Request $q): bool => $q->url() === 'https://exemple.test/mentions-legales');
});

test('délai d au moins 1 s entre deux séries de requêtes (horloge simulée)', function () {
    Http::fake([
        'https://exemple.test/robots.txt' => Http::response('', 404),
        '*' => Http::response('', 404),
    ]);
    $attentes = [];

    mlrServiceAvecHorloge($attentes)->fetchPagesText('https://exemple.test');

    // 8 chemins, une page à la fois pour un même site : 8 attentes d'au moins ~1 s.
    expect(count($attentes))->toBeGreaterThanOrEqual(8)
        ->and(min($attentes))->toBeGreaterThanOrEqual(900);
});

test('le délai demandé par robots.txt (Crawl-delay) est respecté', function () {
    Http::fake([
        'https://exemple.test/robots.txt' => Http::response("User-agent: *\nCrawl-delay: 3", 200, ['Content-Type' => 'text/plain']),
        '*' => Http::response('', 404),
    ]);
    $attentes = [];

    mlrServiceAvecHorloge($attentes)->fetchPagesText('https://exemple.test');

    expect(min($attentes))->toBeGreaterThanOrEqual(2900);
});

test('une adresse interne reste refusée sans aucune requête', function () {
    Http::fake();
    $attentes = [];

    expect(mlrServiceAvecHorloge($attentes)->fetchPagesText('http://169.254.169.254'))->toBeNull();
    Http::assertNothingSent();
});
