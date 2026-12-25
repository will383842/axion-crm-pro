<?php

use App\Crm\Collecte\AgentCollecte;
use App\Crm\Presse\LecturePageAccueil;
use App\Envoi\Dns\ResolveurDns;
use App\Envoi\Liens\SondeLiens;
use Illuminate\Support\Facades\Http;

/** V1-17 — un seul robot, au nom honnête, jamais un faux navigateur. */
const ROBOT_ATTENDU = 'AxionCRM/1.0 (+https://axion-ia.com; contact@axion-ia.com)';

/** @return array<string, string> chemin relatif → code source de `backend/app` */
function agentSourcesApp(): array
{
    $sources = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path(), FilesystemIterator::SKIP_DOTS)) as $f) {
        if ($f->getExtension() === 'php') {
            $sources[str_replace(app_path() . '/', '', $f->getPathname())] = (string) file_get_contents($f->getPathname());
        }
    }

    return $sources;
}

it('GARDE : aucun faux navigateur (« Mozilla/ ») dans backend/app, sans exception', function () {
    $sources = agentSourcesApp();

    expect(count($sources))->toBeGreaterThan(300) // témoin : le balayage lit bien le dossier
        ->and(array_keys(array_filter($sources, fn (string $s): bool => stripos($s, 'Mozilla/') !== false)))->toBe([]);
});

it('GARDE : une seule source, aucune constante USER_AGENT ailleurs', function () {
    expect(array_keys(array_filter(agentSourcesApp(), fn (string $s): bool => preg_match('/const\s+(?:string\s+|array\s+)?USER_AGENTS?\b/', $s) === 1)))->toBe([]);
});

it('par défaut, le robot dit son vrai nom, son site et son contact', function () {
    expect(AgentCollecte::userAgent())->toBe(ROBOT_ATTENDU)
        ->and(AgentCollecte::jetonRobots())->toBe('axioncrm');
});

it('l environnement peut poser une page dédiée au robot ; le jeton de robots.txt suit le nom', function () {
    config(['collecte.robot' => ['nom' => 'RobotEssai', 'version' => '2.1', 'url' => 'https://exemple.test/robot', 'contact' => 'robot@exemple.test']]);

    expect(AgentCollecte::userAgent())->toBe('RobotEssai/2.1 (+https://exemple.test/robot; robot@exemple.test)')
        ->and(AgentCollecte::jetonRobots())->toBe('robotessai');
});

it('une valeur vide, piégée ou un nom de navigateur rend la valeur honnête par défaut', function (string $cle, mixed $valeur) {
    config(["collecte.robot.{$cle}" => $valeur]);

    expect(AgentCollecte::userAgent())->toBe(ROBOT_ATTENDU);
})->with([
    'nom vide' => ['nom', ''],
    'nom absent' => ['nom', null],
    'navigateur' => ['nom', 'Mozilla'],
    'autre robot' => ['nom', 'Googlebot'],
    'nom à espaces' => ['nom', 'Un Robot'],
    'version vide' => ['version', ''],
    'url sans https' => ['url', 'exemple.test'],
    'retour à la ligne' => ['contact', "a@exemple.test\r\nX-Piege: 1"],
    'retour final' => ['url', "https://exemple.test\n"],
]);

it('le lecteur commun envoie ce nom et juge robots.txt avec le même nom', function () {
    config(['collecte.robot.nom' => 'RobotEssai']);
    Http::fake([
        'refus.test/robots.txt' => Http::response("User-agent: RobotEssai\nDisallow: /\n\nUser-agent: *\nAllow: /", 200, ['Content-Type' => 'text/plain']),
        'accord.test/robots.txt' => Http::response("User-agent: AxionCRM\nDisallow: /", 200, ['Content-Type' => 'text/plain']),
        '*' => Http::response('<html><body>bonjour</body></html>', 200, ['Content-Type' => 'text/html']),
    ]);

    $lu = (new LecturePageAccueil(delaiMs: 0))->lire(['https://refus.test/', 'https://accord.test/']);

    expect($lu['https://refus.test/']['statut'])->toBe(LecturePageAccueil::STATUT_ROBOTS)
        ->and($lu['https://accord.test/']['statut'])->toBe(LecturePageAccueil::STATUT_LU);
    Http::assertSentCount(3);
    Http::assertNotSent(fn ($q): bool => $q->header('User-Agent') !== [AgentCollecte::userAgent()]);
});

it('la sonde de nos propres liens dit aussi le vrai nom', function () {
    Http::fake(['*' => Http::response('', 403)]);
    $dns = Mockery::mock(ResolveurDns::class);
    $dns->shouldReceive('a')->andReturn(['93.184.216.34'])->shouldReceive('aaaa')->andReturn([]);

    // Un refus du robot (403) prouve que l'hôte répond : le nom honnête ne crée pas de faux « lien injoignable ».
    expect((new SondeLiens($dns))->sonder('lien.test'))->toBe([true, 'https_403']);
    Http::assertSent(fn ($q): bool => $q->header('User-Agent') === [ROBOT_ATTENDU]);
});
