<?php

/**
 * GARDE : LE DECOUPAGE DE LA SUITE PEST EN PARTS NE PERD ET NE DOUBLONNE RIEN.
 *
 * La CI repartit les fichiers de test en 2 parts (`tests/ci/decouper-suite.php`).
 * Une part qui oublie un fichier = un test qui ne tourne plus nulle part, et la
 * CI reste verte : c'est le defaut meme que ce decoupage ne doit pas creer.
 * Les fonctions du script sont testees ici ; le script se verifie aussi lui-meme
 * a chaque execution (il sort en erreur si la partition est fausse).
 */

use Symfony\Component\Yaml\Yaml;

require_once dirname(__DIR__) . '/ci/decouper-suite.php';

function racineBackendDecoupage(): string
{
    return dirname(__DIR__, 2);
}

test('DECOUPAGE — les parts couvrent TOUS les fichiers de test, sans recouvrement', function () {
    $fichiers = decoupageListerFichiers(racineBackendDecoupage());

    // Temoin de non-vacuite : une liste vide verdirait sans rien mesurer.
    expect(count($fichiers))->toBeGreaterThan(100);

    $parts = decoupageRepartir($fichiers, 4);

    expect($parts)->toHaveCount(4);
    expect(decoupageVerifier($parts, array_keys($fichiers)))->toBe([]);

    $tous = array_merge(...array_values($parts));
    expect(count($tous))->toBe(count($fichiers));
    expect(count(array_unique($tous)))->toBe(count($tous));

    foreach ($parts as $numero => $part) {
        expect($part)->not->toBeEmpty("La part {$numero} est vide.");
    }
});

test('DECOUPAGE — par durees : les 2 parts de la CI couvrent TOUT et sont equilibrees', function () {
    $fichiers = decoupageListerFichiers(racineBackendDecoupage());
    $durees = decoupageLireDurees(racineBackendDecoupage());
    expect(count($durees))->toBeGreaterThan(20); // temoin : un releve vide ferait retomber sur la taille sans le dire

    $poids = decoupagePoids($fichiers, $durees);
    expect(array_keys($poids))->toBe(array_keys($fichiers));
    $parts = decoupageRepartir($poids, 2);
    expect(decoupageVerifier($parts, array_keys($fichiers)))->toBe([]);

    $charges = array_map(fn (array $p): int => (int) array_sum(array_intersect_key($poids, array_flip($p))), $parts);
    expect(max($charges) / min($charges))->toBeLessThan(1.05);
});

test('DECOUPAGE — TEMOIN : un fichier absent du releve est joue, un releve perime ou illisible n en perd aucun', function (array $durees) {
    $tailles = ['a/ATest.php' => 9000, 'b/BTest.php' => 50, 'c/NouveauTest.php' => 0];
    $poids = decoupagePoids($tailles, $durees);

    expect(array_keys($poids))->toBe(array_keys($tailles))->and(min($poids))->toBeGreaterThan(0)
        ->and(decoupageVerifier(decoupageRepartir($poids, 2), array_keys($tailles)))->toBe([]);
})->with([
    'releve vide' => [[]],
    'fichier supprime encore releve' => [['z/SupprimeTest.php' => 300, 'a/ATest.php' => 12.5]],
]);

test('DECOUPAGE — la duree relevee l emporte sur la taille', function () {
    // Trois petits fichiers lents et un gros rapide : a la taille, les trois lents iraient ensemble.
    $tailles = ['gros' => 90000, 'lent1' => 10, 'lent2' => 10, 'lent3' => 10];
    $durees = ['gros' => 1, 'lent1' => 100, 'lent2' => 100, 'lent3' => 100];

    expect(decoupageRepartir($tailles, 2, [])[2])->toBe(['lent1', 'lent2', 'lent3'])
        ->and(decoupageRepartir(decoupagePoids($tailles, $durees), 2, []))->toBe([1 => ['lent1', 'lent3'], 2 => ['gros', 'lent2']]);
});

test('DECOUPAGE — les fichiers couples restent dans la meme part', function () {
    $fichiers = decoupageListerFichiers(racineBackendDecoupage());
    $parts = decoupageRepartir($fichiers, 4);

    foreach (decoupageGroupesIndissociables() as $groupe) {
        $numeros = [];
        foreach ($groupe as $chemin) {
            expect($fichiers)->toHaveKey($chemin);
            foreach ($parts as $numero => $liste) {
                if (in_array($chemin, $liste, true)) {
                    $numeros[$numero] = true;
                }
            }
        }
        expect(array_keys($numeros))->toHaveCount(1, 'Groupe eclate sur plusieurs parts : ' . implode(', ', $groupe));
    }
});

test('DECOUPAGE — la repartition est deterministe', function () {
    $fichiers = decoupageListerFichiers(racineBackendDecoupage());

    expect(decoupageRepartir($fichiers, 4))->toBe(decoupageRepartir($fichiers, 4));
});

test('DECOUPAGE — TEMOIN : la verification rougit si un fichier manque, est en double ou est inconnu', function () {
    $fichiers = ['a/ATest.php' => 30, 'b/BTest.php' => 20, 'c/CTest.php' => 10, 'd/DTest.php' => 5];
    $parts = decoupageRepartir($fichiers, 2);
    $tous = array_keys($fichiers);

    expect(decoupageVerifier($parts, $tous))->toBe([]);

    // Un fichier disparait d'une part.
    $amputee = $parts;
    $amputee[1] = array_values(array_diff($amputee[1], ['a/ATest.php']));
    $amputee[2] = array_values(array_diff($amputee[2], ['a/ATest.php']));
    $erreurs = decoupageVerifier($amputee, $tous);
    expect($erreurs)->not->toBeEmpty();
    expect(implode("\n", $erreurs))->toContain('a/ATest.php');

    // Un fichier se retrouve dans deux parts.
    $double = $parts;
    $double[1][] = 'c/CTest.php';
    $double[2][] = 'c/CTest.php';
    expect(implode("\n", decoupageVerifier($double, $tous)))->toContain('c/CTest.php');

    // Une part reference un fichier qui n'existe pas.
    $inconnu = $parts;
    $inconnu[1][] = 'z/ZTest.php';
    expect(implode("\n", decoupageVerifier($inconnu, $tous)))->toContain('z/ZTest.php');
});

test('DECOUPAGE — le XML genere ne remplace que le bloc <testsuites>, le bloc <php> reste identique', function () {
    $ci = (string) file_get_contents(racineBackendDecoupage() . '/phpunit-ci.xml');
    $genere = decoupageGenererXml($ci, ['tests/Unit/ATest.php', 'tests/Feature/BTest.php']);

    expect($genere)->toContain('<file>tests/Unit/ATest.php</file>');
    expect($genere)->not->toContain('<directory>tests/Unit</directory>');

    preg_match('~<php>.*</php>~s', $ci, $avant);
    preg_match('~<php>.*</php>~s', $genere, $apres);
    expect($apres[0])->toBe($avant[0]);

    // Exactement un remplacement : sans bloc <testsuites>, le script refuse.
    expect(fn () => decoupageGenererXml('<phpunit></phpunit>', ['x']))->toThrow(RuntimeException::class);
});

test('DECOUPAGE — ci.yml : la matrice backend est sans needs, et le verdict porte le nom exige par la protection de branche', function () {
    $ci = (array) Yaml::parseFile(dirname(__DIR__, 3) . '/.github/workflows/ci.yml');
    $jobs = (array) $ci['jobs'];

    expect($jobs)->toHaveKeys(['backend', 'backend-verdict', 'filet-non-regression']);

    $backend = (array) $jobs['backend'];
    expect($backend)->not->toHaveKey('needs');
    expect($backend['strategy']['matrix']['part'] ?? null)->toBe([1, 2]);
    expect($backend['strategy']['fail-fast'] ?? null)->toBeFalse();
    expect($backend['name'] ?? '')->not->toBe('Backend Laravel (install + PHPStan + Pint + Pest)');

    $verdict = (array) $jobs['backend-verdict'];
    expect($verdict['name'])->toBe('Backend Laravel (install + PHPStan + Pint + Pest)');
    expect($verdict['needs'])->toBe(['filet-non-regression', 'backend']);
    expect(trim((string) $verdict['if']))->toBe('always()');
    expect($verdict['timeout-minutes'])->toBe(10);

    // PHPStan et Pint ne tournent que sur la part 1.
    foreach ($backend['steps'] as $etape) {
        $nom = (string) ($etape['name'] ?? '');
        if (str_starts_with($nom, 'PHPStan') || str_starts_with($nom, 'Pint')) {
            expect($etape['if'] ?? null)->toBe('matrix.part == 1');
        }
    }
});

test('DECOUPAGE — le verdict rend BLOQUANTE l egalite somme jouee = total, et un total absent ou non numerique', function () {
    $ci = (array) Yaml::parseFile(dirname(__DIR__, 3) . '/.github/workflows/ci.yml');
    $script = '';
    foreach ((array) $ci['jobs']['backend-verdict']['steps'] as $etape) {
        $script .= (string) ($etape['run'] ?? '');
    }

    expect($script)->toContain('"$somme" -ne "$total"');
    expect($script)->toMatch('~::error::Somme jouée[^\n]*\n?[^\n]*ko=1~u');
    expect($script)->not->toContain('::warning::Somme jouée');
    expect($script)->not->toContain('non bloquant');
    // Total absent ou non numerique : erreur + ko=1 (plus de simple avertissement).
    expect($script)->toMatch('~::error::[^\n]*total\.txt[^\n]*ko=1~u');
    expect($script)->not->toContain('::warning::parts/total.txt');
});

test('DECOUPAGE — un seul job porte le nom exige par la protection de branche, tous workflows confondus', function () {
    $nom = 'Backend Laravel (install + PHPStan + Pint + Pest)';
    $occurrences = 0;
    foreach (glob(dirname(__DIR__, 3) . '/.github/workflows/*.yml') ?: [] as $fichier) {
        $wf = (array) Yaml::parseFile($fichier);
        foreach ((array) ($wf['jobs'] ?? []) as $job) {
            if ((((array) $job)['name'] ?? null) === $nom) {
                $occurrences++;
            }
        }
    }
    expect($occurrences)->toBe(1);
});

test('DECOUPAGE — repli Pint : un merge-base egal a HEAD retombe sur HEAD^ ; parts backend bornees a 45 minutes', function () {
    $brut = (string) file_get_contents(dirname(__DIR__, 3) . '/.github/workflows/ci.yml');
    expect($brut)->toContain('git merge-base origin/main HEAD');
    expect($brut)->toContain('git rev-parse HEAD^');
    $ci = (array) Yaml::parseFile(dirname(__DIR__, 3) . '/.github/workflows/ci.yml');
    expect($ci['jobs']['backend']['timeout-minutes'])->toBe(45); // 30 min depassees deux fois sans test rouge (24/12/2026)
});

test('DECOUPAGE — les fichiers incompatibles ne sont JAMAIS dans la meme part', function () {
    $fichiers = decoupageListerFichiers(racineBackendDecoupage());

    expect(decoupageFichiersIncompatibles())->not->toBeEmpty();

    foreach ([2, 3, 4, 5] as $total) {
        $parts = decoupageRepartir(decoupagePoids($fichiers, decoupageLireDurees(racineBackendDecoupage())), $total);
        foreach (decoupageFichiersIncompatibles() as $couple) {
            foreach ($couple as $chemin) {
                expect($fichiers)->toHaveKey($chemin);
            }
            foreach ($parts as $numero => $liste) {
                expect(count(array_intersect($couple, $liste)))
                    ->toBeLessThan(2, "Part {$numero}/{$total} : fichiers incompatibles ensemble : " . implode(', ', $couple));
            }
        }
    }
});

test('DECOUPAGE — TEMOIN : l\'exclusion s\'applique meme quand la taille rapprocherait les deux fichiers', function () {
    $fichiers = ['a/ATest.php' => 10, 'b/BTest.php' => 10, 'c/CTest.php' => 1];
    $couple = ['a/ATest.php', 'c/CTest.php'];
    $ensemble = fn (array $parts): bool => collect($parts)
        ->contains(fn (array $liste) => count(array_intersect($couple, $liste)) === 2);

    // Preuve que le temoin peut rougir : SANS contrainte, A et C sont dans la meme part
    // (A=10 et B=10 se repartissent en premier, C=1 rejoint la part la moins chargee).
    $sans = decoupageRepartir($fichiers, 2, []);
    expect($ensemble($sans))->toBeTrue();

    // AVEC la contrainte, A et C sont separes et rien n'est perdu.
    $avec = decoupageRepartir($fichiers, 2, [$couple]);
    expect($ensemble($avec))->toBeFalse();
    expect(decoupageVerifier($avec, array_keys($fichiers)))->toBe([]);
});
