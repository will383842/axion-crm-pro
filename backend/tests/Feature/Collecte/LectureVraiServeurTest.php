<?php

/*
 * B1 (recette du 25/12/2026) — les deux lecteurs qui écrivent dans `FluxBorne` (moteur de collecte et lecture des sites déjà en
 * service), contre un VRAI serveur HTTP local. Aucun réseau, site inventé.
 */

use App\Crm\Collecte\Moteur\Transport;
use App\Crm\Presse\FluxBorne;
use App\Crm\Presse\LecturePageAccueil;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\HandlerStack;
use Tests\Support\DnsFictif;
use Tests\Support\SiteLocal;
use Tests\TestCase;

uses(TestCase::class);

const LVS = 'http://exemple.test';
const LVS_WWW = 'http://www.exemple.test';
const LVS_PAGE = '<html><body><h1>Zoé Fictive</h1><p>contenu exact</p></body></html>';

beforeEach(function () {
    DnsFictif::muet();
    $this->site = SiteLocal::demarrer();
    $this->site->page('exemple.test/robots.txt', "User-agent: *\nDisallow: /interdit", 'text/plain')->page('exemple.test/fiche', LVS_PAGE);
});
afterEach(function () {
    $this->site->arreter();
    DnsFictif::reel();
});

/** Lit une page par l'un des deux lecteurs. @return array{0: ?string, 1: string} [motif de refus, corps] */
function lvsLire(string $lecteur, string $url): array
{
    if ($lecteur === 'moteur') {
        $r = (new Transport('exemple.test'))->obtenir($url);

        return [$r['refus'], $r['corps']];
    }
    $r = (new LecturePageAccueil(delaiMs: 0))->lire([$url], true)[$url];

    return [$r['statut'] === LecturePageAccueil::STATUT_LU ? null : $r['statut'], $r['corps'] ?? ''];
}
dataset('lecteurs', ['moteur' => ['moteur'], 'lecture des sites' => ['sites']]);

test('contenu exact lu : simple, compressé, découpé, découpé et compressé, vide', function (string $lecteur) {
    $gz = (string) gzencode(LVS_PAGE);
    $decoupe = static fn (string $c): array => [...array_map(static fn (string $m): string => dechex(strlen($m)) . "\r\n{$m}\r\n", str_split($c, 20)), "0\r\n\r\n"];
    $this->site->page('exemple.test/gz', $gz, 'text/html', ['Content-Encoding' => 'gzip'])
        ->brute('exemple.test/decoupe', [SiteLocal::tete('200 OK', ['Content-Type' => 'text/html', 'Transfer-Encoding' => 'chunked']), ...$decoupe(LVS_PAGE)])
        ->brute('exemple.test/decoupe-gz', [SiteLocal::tete('200 OK', ['Content-Type' => 'text/html', 'Transfer-Encoding' => 'chunked', 'Content-Encoding' => 'gzip']), ...$decoupe($gz)])
        ->page('exemple.test/vide', '');

    foreach (['/fiche', '/gz', '/decoupe', '/decoupe-gz'] as $chemin) {
        expect(lvsLire($lecteur, LVS . $chemin))->toBe([null, LVS_PAGE], $chemin);
    }
    expect(lvsLire($lecteur, LVS . '/vide'))->toBe([null, '']);
})->with('lecteurs');

test('robots.txt interdit une page : elle n\'est jamais demandée', function (string $lecteur) {
    $this->site->page('exemple.test/interdit/a', LVS_PAGE);

    expect(lvsLire($lecteur, LVS . '/interdit/a')[0])->toStartWith('robots')
        ->and($this->site->demandes())->toBe(['exemple.test/robots.txt']);
})->with('lecteurs');

test('robots.txt illisible, coupé ou vide sans raison : jamais une autorisation, la page n\'est pas demandée', function (string $lecteur, array $morceaux) {
    $this->site->brute('exemple.test/robots.txt', $morceaux, true);

    expect(lvsLire($lecteur, LVS . '/fiche')[0])->not->toBeNull()
        ->and($this->site->demandes())->toBe(['exemple.test/robots.txt']);
})->with('lecteurs')->with([
    'coupé en route' => [[SiteLocal::tete('200 OK', ['Content-Length' => '500']) . "User-agent: *\n"]],
    'vide, taille annoncée' => [[SiteLocal::tete('200 OK', ['Content-Length' => '40'])]],
    'vide, aucune fin annoncée' => [[SiteLocal::tete('200 OK', ['Connection' => 'close'])]],
    'découpé, coupé en route' => [[SiteLocal::tete('200 OK', ['Transfer-Encoding' => 'chunked']) . "e\r\nUser-agent: *\n\r\n"]],
    'compressé, coupé en route' => [[SiteLocal::tete('200 OK', ['Content-Encoding' => 'gzip', 'Connection' => 'close']) . substr((string) gzencode("User-agent: *\nDisallow: /"), 0, -14)]],
    'partiel (206)' => [[SiteLocal::tete('206 Partial Content', ['Content-Length' => '13', 'Content-Range' => 'bytes 0-12/90']) . 'User-agent: *']],
    'compressé en deux membres' => [[SiteLocal::tete('200 OK', ['Content-Encoding' => 'gzip', 'Connection' => 'close']) . gzencode("User-agent: *\n") . gzencode('Disallow: /')]],
    'compressé en deux membres, gros' => [[SiteLocal::tete('200 OK', ['Content-Encoding' => 'gzip', 'Connection' => 'close']) . gzencode(bin2hex(random_bytes(1500))) . gzencode("User-agent: *\nDisallow: /")]],
    'compression inconnue' => [[SiteLocal::tete('200 OK', ['Content-Encoding' => 'br', 'Content-Length' => '3']) . 'abc']],
]);

test('robots.txt bien compris : la page interdite n\'est jamais demandée, la page permise est lue', function (string $lecteur, string $robots, string $chemin, bool $permis) {
    $this->site->page('exemple.test/robots.txt', $robots, 'text/plain')->defaut(LVS_PAGE);

    [$refus, $corps] = lvsLire($lecteur, LVS . $chemin);
    if ($permis) {
        expect([$refus, $corps])->toBe([null, LVS_PAGE])->and($this->site->demandes())->toHaveCount(2);
    } else {
        expect($refus)->toStartWith('robots')->and($this->site->demandes())->toBe(['exemple.test/robots.txt']);
    }
})->with('lecteurs')->with(static function (): Generator {
    // Les mêmes cas jugent le lecteur des workers (`workers/tests/regle-robots.test.ts`).
    foreach (json_decode((string) file_get_contents(__DIR__ . '/../../fixtures/robots-cas.json'), true, 8, JSON_THROW_ON_ERROR) as $c) {
        yield $c['cas'] => [$c['robots'] ?? (string) base64_decode($c['robots_base64'], true), $c['chemin'], $c['permis']];
    }
});

test('robots.txt vide et annoncé vide : tout est permis, comme un 404', function (string $lecteur) {
    $this->site->page('exemple.test/robots.txt', '', 'text/plain');

    expect(lvsLire($lecteur, LVS . '/fiche'))->toBe([null, LVS_PAGE]);
})->with('lecteurs');

test('page plus grande que la limite, ou coupée en route : refusée, rien n\'est rendu', function (string $lecteur) {
    $gros = str_repeat('a', Transport::CORPS_MAX + 1);
    $html = ['Content-Type' => 'text/html'];
    $this->site->page('exemple.test/gros-annonce', $gros)
        ->brute('exemple.test/gros-sans-taille', [SiteLocal::tete('200 OK', $html), ...str_split($gros, 500_000)], true)
        ->page('exemple.test/bombe', (string) gzencode($gros), 'text/html', ['Content-Encoding' => 'gzip'])
        ->brute('exemple.test/coupee', [SiteLocal::tete('200 OK', $html + ['Content-Length' => '5000']) . '<p>debut'], true)
        ->brute('exemple.test/coupee-gz', [SiteLocal::tete('200 OK', $html + ['Content-Encoding' => 'gzip']) . substr((string) gzencode(LVS_PAGE), 0, -14)], true);

    // La lecture des sites garde le début d'une page coupée (comportement en service, inchangé) ; le moteur la refuse.
    foreach (['/gros-annonce', '/gros-sans-taille', '/bombe', ...($lecteur === 'moteur' ? ['/coupee', '/coupee-gz'] : [])] as $chemin) {
        [$refus, $corps] = lvsLire($lecteur, LVS . $chemin);
        expect($refus)->not->toBeNull($chemin)->and($corps)->toBe('', $chemin);
    }
    if ($lecteur === 'moteur') {
        expect(lvsLire($lecteur, LVS . '/gros-sans-taille')[0])->toBe('trop_gros')->and(lvsLire($lecteur, LVS . '/bombe')[0])->toBe('trop_gros');
    }
})->with('lecteurs');

test('redirection : suivie dans le site ; vers une page interdite ou une adresse interne, jamais demandée', function () {
    foreach (['/a' => '/fiche', '/b' => '/interdit/x', '/c' => 'http://169.254.169.254/latest', '/d' => 'http://127.0.0.1/x'] as $de => $vers) {
        $this->site->page('exemple.test' . $de, 'déplacé', 'text/html', ['Location' => $vers], '302 Found');
    }
    $t = new Transport('exemple.test');

    expect($t->obtenir(LVS . '/a'))->toMatchArray(['corps' => LVS_PAGE, 'finale' => LVS . '/fiche'])
        ->and($t->obtenir(LVS . '/b')['refus'])->toBe('robots')
        ->and($t->obtenir(LVS . '/c')['refus'])->toBe('hors_site')
        ->and($t->obtenir(LVS . '/d')['refus'])->toBe('hors_site')
        ->and((new Transport('127.0.0.1'))->obtenir('http://127.0.0.1/x')['refus'])->not->toBeNull()
        ->and($this->site->demandes())->toBe(array_map(static fn (string $c): string => 'exemple.test' . $c, ['/robots.txt', '/a', '/fiche', '/b', '/c', '/d']));
});

test('redirection : le robots.txt de l\'arrivée est jugé avant chaque saut', function (string $lecteur) {
    $vers = fn (string $de, string $a) => $this->site->page('exemple.test' . $de, 'déplacé', 'text/html', ['Location' => $a], '302 Found');
    $vers('/a', '/interdit/a');
    $vers('/b', LVS_WWW . '/x');
    $vers('/c', '/d');
    $vers('/d', '/interdit/d');
    $vers('/e', LVS_WWW . '/ouvert');
    $this->site->page('www.exemple.test/robots.txt', "User-agent: *\nDisallow: /\nAllow: /ouvert", 'text/plain')->defaut(LVS_PAGE);

    foreach (['/a', '/b', '/c'] as $chemin) {
        expect(lvsLire($lecteur, LVS . $chemin)[0])->toStartWith('robots');
    }
    expect(lvsLire($lecteur, LVS . '/e'))->toBe([null, LVS_PAGE])
        ->and(array_values(array_filter($this->site->demandes(), static fn (string $d): bool => ! str_ends_with($d, '/robots.txt'))))
        ->toBe(['exemple.test/a', 'exemple.test/b', 'exemple.test/c', 'exemple.test/d', 'exemple.test/e', 'www.exemple.test/ouvert']);
})->with('lecteurs');

test('redirection vers un hôte au robots.txt illisible : la page d\'arrivée n\'est pas demandée', function (string $lecteur) {
    $this->site->page('exemple.test/a', '', 'text/html', ['Location' => LVS_WWW . '/x'], '302 Found')
        ->page('www.exemple.test/robots.txt', '', 'text/plain', [], '503 Service Unavailable')->defaut(LVS_PAGE);

    expect(lvsLire($lecteur, LVS . '/a')[0])->toStartWith('robots')
        ->and($this->site->demandes())->not->toContain('www.exemple.test/x');
})->with('lecteurs');

test('aucun tampon ne reste en mémoire, que la page soit lue, refusée ou redirigée', function (string $lecteur) {
    $this->site->page('exemple.test/a', '', 'text/html', ['Location' => '/a'], '302 Found')->page('exemple.test/gros', str_repeat('a', Transport::CORPS_MAX + 1));
    foreach (['/fiche', '/a', '/gros', '/absente'] as $chemin) {
        lvsLire($lecteur, LVS . $chemin);
    }

    expect((new ReflectionClass(FluxBorne::class))->getStaticPropertyValue('etats'))->toBe([]);
})->with('lecteurs');

test('connexion réutilisée : chaque page rend son propre contenu', function () {
    $this->site->arreter();
    $this->site = SiteLocal::demarrer(['handler' => HandlerStack::create(new CurlHandler)])
        ->page('exemple.test/1', 'une page longue, lue en premier')->page('exemple.test/2', 'courte')->page('exemple.test/3', '');
    $t = new Transport('exemple.test');

    expect(array_map(static fn (int $n): string => $t->obtenir(LVS . "/{$n}")['corps'], [1, 2, 3, 1]))
        ->toBe(['une page longue, lue en premier', 'courte', '', 'une page longue, lue en premier'])
        ->and($this->site->connexions())->toBe(1)->and($this->site->demandes())->toHaveCount(5);
});

test('un tampon lu après sa libération est une erreur, jamais une page vide', function () {
    [$flux, $id] = FluxBorne::ouvrir(100);
    fwrite($flux, 'abc');
    rewind($flux);
    FluxBorne::liberer($id);

    expect(fn () => fread($flux, 10))->toThrow(LogicException::class);
});

test('tout nouveau lecteur qui écrit dans `FluxBorne` doit être essayé ici, contre le vrai serveur', function () {
    $lecteurs = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path(), FilesystemIterator::SKIP_DOTS)) as $f) {
        if ($f->getBasename() !== 'FluxBorne.php' && preg_match('/= FluxBorne::ouvrir\(/', (string) file_get_contents($f->getPathname())) === 1) {
            $lecteurs[] = $f->getBasename();
        }
    }
    sort($lecteurs);

    expect($lecteurs)->toBe(['LecturePageAccueil.php', 'Transport.php']);
});
