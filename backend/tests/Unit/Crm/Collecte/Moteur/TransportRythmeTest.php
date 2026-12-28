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
use Illuminate\Support\Sleep;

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

test('délai = le plus long du réglage et du Crawl-delay ; sans Crawl-delay, concurrence = requêtes par fenêtre', function () {
    Carbon::setTestNow('2026-12-16 10:00:00');
    Http::fake([
        'https://exemple.test/robots.txt' => Http::response('', 404),
        '*' => Http::response('<p>ok</p>', 200, ['Content-Type' => 'text/html']),
    ]);
    $t = new Transport('exemple.test');
    $r = rythmeTest(['delai_ms' => 1000, 'concurrence' => 2], 0, $attentes);
    foreach (range(1, 5) as $i) {
        $r->lire($t, "https://exemple.test/p$i");
    }

    // robots.txt + 5 pages = 6 requêtes, par fenêtres de 2 : 2 attentes.
    expect($attentes)->toBe([1000, 1000])
        ->and(rythmeTest(['delai_ms' => 8000])->delaiMs(5.0))->toBe(8000);
});

/** Lit deux pages au rythme par défaut : aucune attente donnée, comme dans les jobs ; robots.txt absent. */
function rythmeParDefaut(int $delaiMs): void
{
    Carbon::setTestNow('2026-12-16 10:00:00');
    Http::fake([
        'https://exemple.test/robots.txt' => Http::response('', 404),
        '*' => Http::response('<p>ok</p>', 200, ['Content-Type' => 'text/html']),
    ]);
    $t = new Transport('exemple.test');
    $r = new Rythme(['delai_ms' => $delaiMs, 'concurrence' => 2]);
    foreach (['a', 'b'] as $page) {
        expect($r->lire($t, "https://exemple.test/$page")['corps'])->toBe('<p>ok</p>');
    }
}

test('sans attente donnée (les jobs), le site attend VRAIMENT le délai réglé', function () {
    $debut = hrtime(true);
    rythmeParDefaut(700); // robots.txt + 2 pages, par fenêtres de 2 : une attente

    expect((hrtime(true) - $debut) / 1e6)->toBeGreaterThanOrEqual(700.0);
});

test('sans attente donnée, l\'attente passe par `Sleep` : même durée demandée, remplaçable en test', function () {
    Sleep::fake();
    rythmeParDefaut(1500);

    Sleep::assertSequence([Sleep::for(1500)->milliseconds()]);
});

test('Crawl-delay : imposé entre DEUX requêtes (robots.txt compris), la concurrence ne fait pas de rafale', function () {
    Carbon::setTestNow('2026-12-16 10:00:00');
    Http::fake([
        'https://exemple.test/robots.txt' => Http::response("User-agent: *\nCrawl-delay: 5", 200, ['Content-Type' => 'text/plain']),
        '*' => Http::response('<p>ok</p>', 200, ['Content-Type' => 'text/html']),
    ]);
    $t = new Transport('exemple.test');
    $r = rythmeTest(['delai_ms' => 1000, 'concurrence' => 4], 0, $attentes);
    foreach (range(1, 3) as $i) {
        $r->lire($t, "https://exemple.test/p$i");
    }

    expect($attentes)->toBe([5000, 5000, 5000])->and($r->etat()['passage'])->toBe(4);
});

test('Crawl-delay au-delà de CRAWL_DELAY_MAX : arrêt robots_delai, aucune page demandée, aucune attente', function () {
    Carbon::setTestNow('2026-12-16 10:00:00');
    Http::fake([
        'https://exemple.test/robots.txt' => Http::response("User-agent: *\nCrawl-delay: 3600", 200, ['Content-Type' => 'text/plain']),
        '*' => Http::response('<p>ok</p>', 200, ['Content-Type' => 'text/html']),
    ]);
    $r = rythmeTest([], 0, $attentes);
    $t = new Transport('exemple.test');

    expect($r->lire($t, 'https://exemple.test/a')['refus'])->toBe('robots_delai')
        ->and($r->etat()['arret'])->toBe('robots_delai')
        ->and($r->lire($t, 'https://exemple.test/b')['refus'])->toBe('arret:robots_delai')
        ->and($attentes)->toBe([]);
    Http::assertNotSent(fn (Request $q): bool => $q->url() !== 'https://exemple.test/robots.txt');
});

test('jamais dormir au-delà du budget de temps restant : arrêt budget sans attente', function () {
    Carbon::setTestNow('2026-12-16 10:00:00');
    Http::fake([
        'https://exemple.test/robots.txt' => Http::response("User-agent: *\nCrawl-delay: 8", 200, ['Content-Type' => 'text/plain']),
        '*' => Http::response('<p>ok</p>', 200, ['Content-Type' => 'text/html']),
    ]);
    $r = rythmeTest([], 0, $attentes);
    $t = new Transport('exemple.test', 5);

    expect($r->lire($t, 'https://exemple.test/a')['refus'])->toBe('arret:budget')
        ->and($r->etat()['arret'])->toBe('budget')
        ->and($attentes)->toBe([]);
});

test('robots.txt en 401, 403 ou 429 : arrêt (robots_acces), pas « tout permis »', function (int $code) {
    Carbon::setTestNow('2026-12-16 10:00:00');
    Http::fake([
        'https://exemple.test/robots.txt' => Http::response('', $code),
        '*' => Http::response('<p>ok</p>', 200, ['Content-Type' => 'text/html']),
    ]);
    $r = rythmeTest();
    $t = new Transport('exemple.test');

    expect($r->lire($t, 'https://exemple.test/a')['refus'])->toBe('robots_acces')
        ->and($r->etat()['arret'])->toBe('robots_acces');
    Http::assertNotSent(fn (Request $q): bool => $q->url() === 'https://exemple.test/a');
})->with([401, 403, 429]);

test('robots.txt mis en cache PAR ORIGINE : sous-domaine et http/https ont chacun le leur', function () {
    Http::fake([
        'https://exemple.test/robots.txt' => Http::response('', 404),
        'https://www.exemple.test/robots.txt' => Http::response("User-agent: *\nDisallow: /prive", 200, ['Content-Type' => 'text/plain']),
        'http://exemple.test/robots.txt' => Http::response("User-agent: *\nDisallow: /", 200, ['Content-Type' => 'text/plain']),
        '*' => Http::response('<p>ok</p>', 200, ['Content-Type' => 'text/html']),
    ]);
    $t = new Transport('exemple.test');

    expect($t->obtenir('https://exemple.test/prive/a')['refus'])->toBeNull()
        ->and($t->obtenir('https://www.exemple.test/prive/a')['refus'])->toBe('robots')
        ->and($t->obtenir('https://www.exemple.test/ouvert')['refus'])->toBeNull()
        ->and($t->obtenir('http://exemple.test/ouvert')['refus'])->toBe('robots')
        ->and($t->obtenir('https://exemple.test/autre')['refus'])->toBeNull();
    Http::assertSentCount(3 + 3); // 3 robots.txt (un par origine) + 3 pages permises
});

test('redirection : robots.txt rejoué sur la cible (autre origine, ou chemin interdit)', function () {
    Http::fake([
        'https://exemple.test/robots.txt' => Http::response("User-agent: *\nDisallow: /interdit", 200, ['Content-Type' => 'text/plain']),
        'https://www.exemple.test/robots.txt' => Http::response("User-agent: *\nDisallow: /", 200, ['Content-Type' => 'text/plain']),
        'https://exemple.test/a' => Http::response('', 302, ['Location' => 'https://www.exemple.test/b']),
        'https://exemple.test/c' => Http::response('', 302, ['Location' => '/interdit/d']),
        '*' => Http::response('<p>secret</p>', 200, ['Content-Type' => 'text/html']),
    ]);
    $t = new Transport('exemple.test');

    expect($t->obtenir('https://exemple.test/a')['refus'])->toBe('robots')
        ->and($t->obtenir('https://exemple.test/c')['refus'])->toBe('robots');
    Http::assertNotSent(fn (Request $q): bool => in_array($q->url(), ['https://www.exemple.test/b', 'https://exemple.test/interdit/d'], true));
});

test('redirections et robots.txt comptent dans les plafonds et dans les délais', function () {
    Carbon::setTestNow('2026-12-16 10:00:00');
    Http::fake([
        'https://exemple.test/robots.txt' => Http::response('', 404),
        'https://exemple.test/a' => Http::response('', 302, ['Location' => '/b']),
        'https://exemple.test/b' => Http::response('', 302, ['Location' => '/c']),
        '*' => Http::response('<p>ok</p>', 200, ['Content-Type' => 'text/html']),
    ]);
    $r = rythmeTest(['delai_ms' => 1000, 'plafond_passage' => 4], 0, $attentes);
    $t = new Transport('exemple.test');

    // robots.txt, /a, /b, /c = 4 requêtes pour une seule page : le plafond est atteint, trois attentes ont eu lieu.
    expect($r->lire($t, 'https://exemple.test/a')['corps'])->toBe('<p>ok</p>')
        ->and($r->etat()['passage'])->toBe(4)
        ->and($attentes)->toBe([1000, 1000, 1000])
        ->and($r->lire($t, 'https://exemple.test/d')['refus'])->toBe('arret:plafond_passage');
});

test('sitemap .gz servi en application/octet-stream : accepté ; autre chemin en octet-stream : refusé', function () {
    Http::fake([
        'https://exemple.test/robots.txt' => Http::response('', 404),
        '*' => Http::response(gzencode('<urlset/>'), 200, ['Content-Type' => 'application/octet-stream']),
    ]);
    $t = new Transport('exemple.test');

    expect($t->obtenir('https://exemple.test/sitemap.xml.gz', 'xml')['refus'])->toBeNull()
        ->and($t->obtenir('https://exemple.test/autre.bin', 'xml')['refus'])->toBe('type');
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
    $passage = rythmeTest(['plafond_passage' => 2]); // robots.txt + 1 page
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

test('plage horaire qui passe minuit (22 h à 6 h)', function (string $heure, ?string $arret, ?string $reprise) {
    Carbon::setTestNow(Carbon::parse($heure, 'Europe/Paris'));
    $r = rythmeTest(['heure_debut' => 22, 'heure_fin' => 6]);

    expect($r->peutDemander())->toBe($arret === null)
        ->and($r->etat())->toMatchArray(['arret' => $arret, 'reprise' => $reprise]);
})->with([
    'soir, ouvert' => ['2026-12-16 23:30:00', null, null],
    'nuit, ouvert' => ['2026-12-17 03:00:00', null, null],
    'matin, fermé' => ['2026-12-16 10:00:00', 'hors_plage', '2026-12-16T21:00:00+00:00'],
    'fin de plage, fermé' => ['2026-12-16 06:00:00', 'hors_plage', '2026-12-16T21:00:00+00:00'],
]);

test('m1 plage horaire à la minute près', function (string $heure, bool $ouvert) {
    Carbon::setTestNow(Carbon::parse($heure, 'Europe/Paris'));
    $r = rythmeTest(['debut_min' => 9 * 60 + 30, 'fin_min' => 18 * 60 + 15]);

    expect($r->peutDemander())->toBe($ouvert)->and($r->etat()['arret'])->toBe($ouvert ? null : 'hors_plage');
})->with([
    'avant 9h30' => ['2026-12-16 09:29:59', false],
    '9h30' => ['2026-12-16 09:30:00', true],
    '18h14' => ['2026-12-16 18:14:59', true],
    '18h15' => ['2026-12-16 18:15:00', false],
]);

test('m1 jours autorisés (1 = lundi) : hors jour = hors_plage, reprise au prochain jour ouvert', function (string $heure, bool $ouvert, ?string $reprise) {
    Carbon::setTestNow(Carbon::parse($heure, 'Europe/Paris'));
    $r = rythmeTest(['debut_min' => 9 * 60, 'fin_min' => 19 * 60, 'jours' => [1, 2, 3, 4, 5]]);

    expect($r->peutDemander())->toBe($ouvert)->and($r->etat())->toMatchArray(['arret' => $ouvert ? null : 'hors_plage', 'reprise' => $reprise]);
})->with([
    'mercredi' => ['2026-12-16 10:00:00', true, null],
    'samedi' => ['2026-12-19 10:00:00', false, '2026-12-21T08:00:00+00:00'],
    'dimanche soir' => ['2026-12-20 20:00:00', false, '2026-12-21T08:00:00+00:00'],
    'vendredi soir' => ['2026-12-18 20:00:00', false, '2026-12-21T08:00:00+00:00'],
]);

test('le délai d\'une requête suit le budget RESTANT après l\'attente, pas celui d\'avant', function (float $attente, int $attendu) {
    $t = 1000.0;
    $delais = [];
    Http::fake(function (Request $r, array $options) use (&$delais) {
        $delais[$r->url()] = $options['timeout'];

        return Http::response('', str_ends_with($r->url(), 'robots.txt') ? 404 : 200, ['Content-Type' => 'text/html']);
    });
    $transport = new Transport('exemple.test', 12, 10, function () use (&$t): float {
        return $t;
    }, static fn (): array => ['ok' => true, 'reason' => null, 'ip' => '93.184.216.34']);

    $transport->obtenir('https://exemple.test/a', 'html', function (string $u) use (&$t, $attente): ?string {
        str_ends_with($u, '/a') && $t += $attente; // le rythme attend ici

        return null;
    });

    expect($delais['https://exemple.test/a'])->toBe($attendu);
})->with([[9.0, 3], [11.5, 1], [0.0, 10]]);
