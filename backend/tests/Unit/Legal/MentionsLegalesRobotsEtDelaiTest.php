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

test('le délai de robots.txt court à partir de la fin de sa lecture, pour chaque tour', function () {
    // robots.txt est lent (150 ms réelles) : ce temps ne doit pas être
    // retranché de l'attente, et aucun tour ne doit attendre moins que demandé.
    Http::fake([
        'https://exemple.test/robots.txt' => function () {
            usleep(150_000);

            return Http::response("User-agent: *\nCrawl-delay: 3", 200, ['Content-Type' => 'text/plain']);
        },
        '*' => Http::response('', 404),
    ]);
    $attentes = [];

    mlrServiceAvecHorloge($attentes)->fetchPagesText('https://exemple.test');

    expect(count($attentes))->toBeGreaterThanOrEqual(2)
        ->and(min($attentes))->toBeGreaterThanOrEqual(3000);
});

test('une adresse interne reste refusée sans aucune requête', function () {
    Http::fake();
    $attentes = [];

    expect(mlrServiceAvecHorloge($attentes)->fetchPagesText('http://169.254.169.254'))->toBeNull();
    Http::assertNothingSent();
});

test('redirection vers un autre hôte interdit par son robots.txt : la page n est pas demandée', function () {
    Http::fake([
        'https://exemple.test/robots.txt' => Http::response('', 404),
        'https://exemple.test/contact' => Http::response('', 301, ['Location' => 'https://autre.test/page']),
        'https://autre.test/robots.txt' => Http::response("User-agent: *\nDisallow: /", 200, ['Content-Type' => 'text/plain']),
        '*' => Http::response('', 404),
    ]);
    $attentes = [];

    mlrServiceAvecHorloge($attentes)->fetchPagesText('https://exemple.test');

    Http::assertSent(fn (Request $q): bool => $q->url() === 'https://autre.test/robots.txt');
    Http::assertNotSent(fn (Request $q): bool => $q->url() === 'https://autre.test/page');
});

test('redirection vers un autre hôte autorisé : robots.txt lu, délai attendu, page lue', function () {
    Http::fake([
        'https://exemple.test/robots.txt' => Http::response('', 404),
        'https://exemple.test/contact' => Http::response('', 301, ['Location' => 'https://autre.test/page']),
        'https://autre.test/robots.txt' => Http::response("User-agent: *\nCrawl-delay: 3", 200, ['Content-Type' => 'text/plain']),
        'https://autre.test/page' => Http::response(mlrPage(), 200),
        '*' => Http::response('', 404),
    ]);
    $attentes = [];

    $texte = mlrServiceAvecHorloge($attentes)->fetchPagesText('https://exemple.test');

    expect($texte)->toContain('contact@exemple.test')
        ->and(max($attentes))->toBeGreaterThanOrEqual(2900);
    Http::assertSent(fn (Request $q): bool => $q->url() === 'https://autre.test/robots.txt');
});

test('des redirections en boucle entre deux hôtes sont bornées', function () {
    Http::fake([
        'https://exemple.test/robots.txt' => Http::response('', 404),
        'https://autre.test/robots.txt' => Http::response('', 404),
        'https://exemple.test/contact' => Http::response('', 301, ['Location' => 'https://autre.test/boucle']),
        'https://autre.test/boucle' => Http::response('', 301, ['Location' => 'https://exemple.test/contact']),
        '*' => Http::response('', 404),
    ]);
    $attentes = [];

    expect(mlrServiceAvecHorloge($attentes)->fetchPagesText('https://exemple.test'))->toBeNull();
    // Première lecture et 3 changements d'hôte : 2 requêtes par adresse.
    expect(Http::recorded(fn (Request $q): bool => $q->url() === 'https://exemple.test/contact'))->toHaveCount(2)
        ->and(Http::recorded(fn (Request $q): bool => $q->url() === 'https://autre.test/boucle'))->toHaveCount(2);
});

test('une redirection vers une adresse interne n est jamais demandée', function () {
    Http::fake([
        'https://exemple.test/robots.txt' => Http::response('', 404),
        'https://exemple.test/contact' => Http::response('', 301, ['Location' => 'http://169.254.169.254/latest']),
        '*' => Http::response('', 404),
    ]);
    $attentes = [];

    mlrServiceAvecHorloge($attentes)->fetchPagesText('https://exemple.test');

    Http::assertNotSent(fn (Request $q): bool => str_contains($q->url(), '169.254.169.254'));
});

test('robots.txt interdit tout : les téléphones sont vides, pas null', function () {
    Http::fake([
        'https://exemple.test/robots.txt' => Http::response("User-agent: *\nDisallow: /", 200, ['Content-Type' => 'text/plain']),
    ]);
    $attentes = [];

    expect(mlrServiceAvecHorloge($attentes)->harvestTelephones('https://exemple.test'))
        ->toBe(['phones' => [], 'hors_mentions' => []]);
});

test('aucune page ne répond : les téléphones restent null', function () {
    Http::fake(['*' => Http::response('', 404)]);
    $attentes = [];

    expect(mlrServiceAvecHorloge($attentes)->harvestTelephones('https://exemple.test'))->toBeNull();
});

test('une fois 10 000 caractères atteints, aucune autre page n est demandée', function () {
    Http::fake([
        'https://exemple.test/robots.txt' => Http::response('', 404),
        '*' => Http::response(str_repeat(mlrPage(), 12), 200),
    ]);
    $attentes = [];

    mlrServiceAvecHorloge($attentes)->fetchPagesText('https://exemple.test');

    Http::assertSentCount(2); // robots.txt puis /contact
});
