<?php

/**
 * V1-37/39 — transport du moteur (SSRF à chaque saut, domaine, taille, budget, robots.txt) et rythme
 * (délai, plafonds, plage horaire, arrêts). Aucun réseau : `Http::fake`, domaines en `.test`.
 */

use App\Crm\Collecte\Moteur\Rythme;
use App\Crm\Collecte\Moteur\Transport;
use Carbon\Carbon;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

const ROBOTS_OK = "User-agent: *\nAllow: /";

afterEach(fn () => Carbon::setTestNow());

function rythmeTest(array $reglages = [], int $aujourdhui = 0, ?array &$attentes = null): Rythme
{
    $attentes = [];

    return new Rythme($reglages, $aujourdhui, function (int $ms) use (&$attentes): void {
        $attentes[] = $ms;
    });
}

test('redirection vers un autre domaine ou une IP interne : refusée, jamais suivie', function (string $cible) {
    Http::fake([
        'https://exemple.test/robots.txt' => Http::response(ROBOTS_OK, 200, ['Content-Type' => 'text/plain']),
        'https://exemple.test/a' => Http::response('', 302, ['Location' => $cible]),
        '*' => Http::response('<p>secret</p>', 200, ['Content-Type' => 'text/html']),
    ]);

    $r = (new Transport('exemple.test'))->obtenir('https://exemple.test/a');

    expect($r['refus'])->toBe('hors_site')->and($r['corps'])->toBe('');
    Http::assertSentCount(2);
})->with(['http://169.254.169.254/latest/meta-data/', 'http://[::1]/', 'https://autre.test/x', 'https://exemple.test.evil.test/']);

test('DNS vérifié à chaque saut : un sous-domaine qui résout vers une adresse privée est refusé', function () {
    Http::fake([
        'https://exemple.test/robots.txt' => Http::response(ROBOTS_OK, 200, ['Content-Type' => 'text/plain']),
        'https://exemple.test/a' => Http::response('', 301, ['Location' => 'https://interne.exemple.test/b']),
        '*' => Http::response('<p>secret</p>', 200, ['Content-Type' => 'text/html']),
    ]);
    $vus = [];
    $garde = function (string $url) use (&$vus): array {
        $vus[] = $url;

        return str_contains($url, 'interne.') ? ['ok' => false, 'reason' => 'deny_cidr:10.0.0.7', 'ip' => null] : ['ok' => true, 'reason' => null, 'ip' => '203.0.113.9'];
    };

    $r = (new Transport('exemple.test', garde: $garde))->obtenir('https://exemple.test/a');

    expect($r['refus'])->toBe('ssrf:deny_cidr:10.0.0.7')
        ->and($vus)->toBe(['https://exemple.test/robots.txt', 'https://exemple.test/a', 'https://interne.exemple.test/b']);
    Http::assertNotSent(fn (Request $q): bool => str_contains($q->url(), 'interne.'));
});

test('IP littérale interne même « dans le site » : la vraie garde SsrfGuard refuse', function () {
    Http::fake();
    expect((new Transport('127.0.0.1'))->obtenir('http://127.0.0.1/x')['refus'])->not->toBeNull();
    Http::assertNothingSent();
});

test('corps trop gros, type inattendu, robots.txt qui interdit, budget épuisé', function () {
    Http::fake([
        'https://exemple.test/robots.txt' => Http::response("User-agent: *\nDisallow: /prive", 200, ['Content-Type' => 'text/plain']),
        'https://exemple.test/gros' => Http::response('x', 200, ['Content-Type' => 'text/html', 'Content-Length' => (string) (Transport::CORPS_MAX + 1)]),
        'https://exemple.test/image' => Http::response('png', 200, ['Content-Type' => 'image/png']),
        '*' => Http::response('<p>ok</p>', 200, ['Content-Type' => 'text/html']),
    ]);
    $t = new Transport('exemple.test');
    $temps = 0.0;
    $court = new Transport('exemple.test', 5, horloge: function () use (&$temps): float {
        return $temps += 3.0;
    });

    expect($t->obtenir('https://exemple.test/gros')['refus'])->toBe('trop_gros')
        ->and($t->obtenir('https://exemple.test/image')['refus'])->toBe('type')
        ->and($t->obtenir('https://exemple.test/prive/x')['refus'])->toBe('robots')
        ->and($t->obtenir('https://exemple.test/ok')['corps'])->toBe('<p>ok</p>')
        ->and($court->obtenir('https://exemple.test/ok')['refus'])->toBe('budget');
});

test('robots.txt en 5xx : tout est interdit', function () {
    Http::fake(['https://exemple.test/robots.txt' => Http::response('', 503), '*' => Http::response('<p>ok</p>', 200)]);
    expect((new Transport('exemple.test'))->obtenir('https://exemple.test/a')['refus'])->toBe('robots');
    Http::assertNotSent(fn (Request $q): bool => $q->url() === 'https://exemple.test/a');
});

test('délai = le plus long du réglage et du Crawl-delay ; concurrence = requêtes par fenêtre', function () {
    Carbon::setTestNow('2026-12-16 10:00:00');
    Http::fake([
        'https://exemple.test/robots.txt' => Http::response("User-agent: *\nCrawl-delay: 5", 200, ['Content-Type' => 'text/plain']),
        '*' => Http::response('<p>ok</p>', 200, ['Content-Type' => 'text/html']),
    ]);
    $t = new Transport('exemple.test');
    $r = rythmeTest(['delai_ms' => 1000, 'concurrence' => 2], 0, $attentes);
    foreach (range(1, 5) as $i) {
        $r->lire($t, "https://exemple.test/p$i");
    }

    expect($attentes)->toBe([5000, 5000])
        ->and(rythmeTest(['delai_ms' => 8000])->delaiMs(5.0))->toBe(8000);
});

test('arrêt avec motif sur 403, 429 et page de défi ; plus aucune requête ensuite', function (int $code, string $corps, string $motif) {
    Carbon::setTestNow('2026-12-16 10:00:00');
    Http::fake([
        'https://exemple.test/robots.txt' => Http::response('', 404),
        'https://exemple.test/a' => Http::response($corps, $code, ['Content-Type' => 'text/html']),
        '*' => Http::response('<p>ok</p>', 200, ['Content-Type' => 'text/html']),
    ]);
    $t = new Transport('exemple.test');
    $r = rythmeTest();
    $r->lire($t, 'https://exemple.test/a');

    expect($r->lire($t, 'https://exemple.test/b')['refus'])->toBe('arret:' . $motif)
        ->and($r->etat()['arret'])->toBe($motif);
    Http::assertNotSent(fn (Request $q): bool => $q->url() === 'https://exemple.test/b');
})->with([
    [403, 'interdit', 'http_403'],
    [429, 'trop vite', 'http_429'],
    [503, '<html><title>Just a moment...</title><script>window._cf_chl_opt={}</script></html>', 'defi'],
    [200, '<iframe src="https://geo.captcha-delivery.com/captcha/"></iframe>', 'defi'],
]);

test('un captcha de formulaire de contact n’est pas un défi', function () {
    expect(Rythme::motifArret(200, '<form><div class="g-recaptcha"></div></form>'))->toBeNull();
});

test('plafond du jour atteint : arrêt, reprise le lendemain à l’ouverture ; plafond de passage', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-16 15:00:00', 'Europe/Paris'));
    Http::fake(['*' => Http::response('<p>ok</p>', 200, ['Content-Type' => 'text/html'])]);
    $jour = rythmeTest(['plafond_jour' => 10, 'heure_debut' => 8, 'heure_fin' => 20], 10);
    $passage = rythmeTest(['plafond_passage' => 1]);
    $t = new Transport('exemple.test');
    $passage->lire($t, 'https://exemple.test/a');

    expect($jour->peutDemander())->toBeFalse()
        ->and($jour->etat())->toMatchArray(['arret' => 'plafond_jour', 'reprise' => '2026-12-17T07:00:00+00:00'])
        ->and($passage->lire($t, 'https://exemple.test/b')['refus'])->toBe('arret:plafond_passage');
});

test('hors plage horaire : rien n’est demandé, reprise à l’ouverture', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-16 06:30:00', 'Europe/Paris'));
    Http::fake();
    $r = rythmeTest(['heure_debut' => 9, 'heure_fin' => 18]);

    expect($r->lire(new Transport('exemple.test'), 'https://exemple.test/a')['refus'])->toBe('arret:hors_plage')
        ->and($r->etat()['reprise'])->toBe('2026-12-16T08:00:00+00:00');
    Http::assertNothingSent();
});
