<?php

use App\Crm\Collecte\AgentCollecte;

/** V1-17 — un seul robot au nom honnête, jamais un faux navigateur. */
function fichiersPhp(string $dossier): array
{
    if (! is_dir($dossier)) {
        return [];
    }
    $sortie = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dossier, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if ($f->isFile() && in_array($f->getExtension(), ['php', 'ts', 'js', 'mjs', 'py'], true)) {
            $sortie[] = $f->getPathname();
        }
    }

    return $sortie;
}

it('GARDE : aucune chaîne « Mozilla/ » dans backend/app hors liste blanche, ni dans workers-recettes/', function () {
    // Liste blanche : fichiers qui ne FABRIQUENT pas de faux navigateur (vide aujourd'hui).
    $listeBlanche = [];
    $dossiers = [base_path('app'), dirname(base_path()) . '/workers-recettes'];
    $fautifs = [];
    foreach ($dossiers as $dossier) {
        foreach (fichiersPhp($dossier) as $chemin) {
            if (in_array(str_replace(base_path() . '/', '', $chemin), $listeBlanche, true)) {
                continue;
            }
            if (str_contains((string) file_get_contents($chemin), 'Mozilla/')) {
                $fautifs[] = $chemin;
            }
        }
    }

    expect($fautifs)->toBe([]);
});

it('GARDE : AgentCollecte.php ne contient aucun domaine réel (tout vient de la config)', function () {
    $source = (string) file_get_contents(base_path('app/Crm/Collecte/AgentCollecte.php'));
    preg_match_all('~(?:https?://|@)([a-z0-9.-]+\.[a-z]{2,})~i', $source, $m);

    expect(array_filter($m[1], fn ($d) => ! str_ends_with(strtolower($d), '.test')))->toBe([]);
});

it('le User-Agent est construit depuis la configuration', function () {
    config([
        'collecte.agent.nom' => 'RobotEssai',
        'collecte.agent.version' => '2.1',
        'collecte.agent.url' => 'https://exemple.test/info',
        'collecte.agent.contact' => 'contact@exemple.test',
    ]);

    expect(AgentCollecte::userAgent())->toBe('RobotEssai/2.1 (+https://exemple.test/info; contact@exemple.test)')
        ->and(AgentCollecte::jetonRobots())->toBe('robotessai')
        ->and(AgentCollecte::userAgent())->not->toContain('Mozilla');
});

it('une valeur vide ou avec retour à la ligne ne casse pas l\'en-tête', function () {
    config(['collecte.agent.nom' => '', 'collecte.agent.contact' => "a@exemple.test\r\nX: y"]);

    expect(AgentCollecte::userAgent())->not->toContain("\n")->and(AgentCollecte::userAgent())->toStartWith('RobotCollecte/');
});
