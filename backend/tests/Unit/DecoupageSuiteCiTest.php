<?php

/**
 * GARDE : LE DECOUPAGE DE LA SUITE PEST EN PARTS NE PERD ET NE DOUBLONNE RIEN.
 *
 * La CI repartit les fichiers de test en 8 parts (`tests/ci/decouper-suite.php`).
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

    $parts = decoupageRepartir($fichiers, DECOUPAGE_PARTS_CI);

    expect($parts)->toHaveCount(DECOUPAGE_PARTS_CI);
    expect(decoupageVerifier($parts, array_keys($fichiers)))->toBe([]);

    $tous = array_merge(...array_values($parts));
    expect(count($tous))->toBe(count($fichiers));
    expect(count(array_unique($tous)))->toBe(count($tous));

    foreach ($parts as $numero => $part) {
        expect($part)->not->toBeEmpty("La part {$numero} est vide.");
    }
});

test('DECOUPAGE — par durees : les parts de la CI couvrent TOUT et sont equilibrees', function () {
    $fichiers = decoupageListerFichiers(racineBackendDecoupage());
    $durees = decoupageLireDurees(racineBackendDecoupage());
    expect(count($durees))->toBeGreaterThan(20); // temoin : un releve vide ferait decouper au nombre de fichiers sans le dire

    $poids = decoupagePoids($fichiers, $durees);
    expect(array_keys($poids))->toBe(array_keys($fichiers));
    $parts = decoupageRepartir($poids, DECOUPAGE_PARTS_CI, null, decoupageChargePart1($poids));
    expect($parts)->toHaveCount(DECOUPAGE_PARTS_CI)->and(decoupageVerifier($parts, array_keys($fichiers)))->toBe([]);

    $charges = array_map(fn (array $p): int => (int) array_sum(array_intersect_key($poids, array_flip($p))), $parts);
    $charges[1] += decoupageChargePart1($poids); // PHPStan, Pint et la liste des tests ne tournent que la
    expect(max($charges) / min($charges))->toBeLessThan(1.05);
});

test('DECOUPAGE — les fichiers les plus longs sont chacun dans une part differente', function () {
    $fichiers = decoupageListerFichiers(racineBackendDecoupage());
    $poids = decoupagePoids($fichiers, decoupageLireDurees(racineBackendDecoupage()));
    $parts = decoupageRepartir($poids, DECOUPAGE_PARTS_CI, null, decoupageChargePart1($poids));
    arsort($poids);
    // La part 1 porte deja PHPStan, Pint et la liste des tests (environ 3,5 min) : avec 8 parts, elle ne recoit aucun des plus longs.
    $plusLongs = array_slice(array_keys($poids), 0, DECOUPAGE_PARTS_CI - 1);

    // Un fichier tres long absent du releve compterait pour un fichier moyen et tomberait n'importe ou.
    expect(decoupageLireDurees(racineBackendDecoupage()))->toHaveKey('tests/Feature/Crm/RefusHomonymesFusionsTest.php');
    foreach ($parts as $numero => $liste) {
        expect(count(array_intersect($plusLongs, $liste)))->toBe($numero === 1 ? 0 : 1, "Part {$numero} : un des plus longs, et un seul (aucun dans la part 1).");
    }
});

test('DECOUPAGE — un fichier inconnu recoit la duree moyenne du releve, quelle que soit sa taille', function () {
    $durees = [DECOUPAGE_CLE_MOYENNE => 1.5, 'lent' => 40, 'disparu' => 900];

    expect(decoupagePoids(['lent' => 1, 'petit' => 10, 'enorme' => 900000], $durees))
        ->toBe(['lent' => 40000, 'petit' => 1500, 'enorme' => 1500]);
    // Le releve versionne porte bien cette moyenne, et elle n'est jamais prise pour un fichier.
    $releve = decoupageLireDurees(racineBackendDecoupage());
    expect($releve)->toHaveKey(DECOUPAGE_CLE_MOYENNE)
        ->and($releve[DECOUPAGE_CLE_MOYENNE])->toBeGreaterThan(0)->toBeLessThan(DECOUPAGE_SEUIL_SECONDES);
});

test('DECOUPAGE — la part 1 recoit moins de tests, pour absorber PHPStan', function () {
    $poids = array_fill_keys(range(1, 40), 10000);
    $charge = fn (array $parts): array => array_map(fn (array $p): int => count($p) * 10000, $parts);

    expect($charge(decoupageRepartir($poids, 4, [], 0)))->toBe([1 => 100000, 2 => 100000, 3 => 100000, 4 => 100000])
        ->and($charge(decoupageRepartir($poids, 4, [], 40000)))->toBe([1 => 70000, 2 => 110000, 3 => 110000, 4 => 110000]);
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
    expect($backend['strategy']['matrix']['part'] ?? null)->toBe(range(1, DECOUPAGE_PARTS_CI));
    expect($backend['strategy']['fail-fast'] ?? null)->toBeFalse();
    expect($backend['name'] ?? '')->not->toBe('Backend Laravel (install + PHPStan + Pint + Pest)');

    $verdict = (array) $jobs['backend-verdict'];
    expect($verdict['name'])->toBe('Backend Laravel (install + PHPStan + Pint + Pest)');
    expect($verdict['needs'])->toBe(['filet-non-regression', 'backend']);
    expect(trim((string) $verdict['if']))->toBe('always()');
    expect($verdict['timeout-minutes'])->toBe(10);

    // PHPStan et Pint tournent une fois et une seule : sur la part 1, qui existe toujours.
    $reservees = [];
    foreach ($backend['steps'] as $etape) {
        if (str_contains((string) ($etape['if'] ?? ''), 'matrix.part')) {
            expect($etape['if'])->toBe('matrix.part == 1');
            $reservees[] = strtok((string) ($etape['name'] ?? ''), ' ');
        }
    }
    expect($reservees)->toBe(['PHPStan', 'Pint']);

    // Le nombre de parts est le meme partout : nom du job, nom de l'etape, argument du decoupage.
    $brut = (string) file_get_contents(dirname(__DIR__, 3) . '/.github/workflows/ci.yml');
    preg_match_all('~matrix\.part \}\}"?[/ ](\d+)~', $brut, $totaux);
    expect($totaux[1])->toBe(array_fill(0, 3, (string) DECOUPAGE_PARTS_CI));
});

/**
 * JOUE le vrai script du verdict (lu dans ci.yml) sur de faux artefacts.
 *
 * @param  array<string, int>  $junits  « 1 » => nombre de tests dans junit-1.xml
 * @return array{0: int, 1: string} code de sortie, sortie
 */
function verdictJoue(array $junits, ?string $total, string $backend = 'success', string $filet = 'success'): array
{
    $ci = (array) Yaml::parseFile(dirname(__DIR__, 3) . '/.github/workflows/ci.yml');
    $etapes = array_filter((array) $ci['jobs']['backend-verdict']['steps'], fn ($e) => isset($e['env']['RESULTAT_BACKEND']));
    $dossier = sys_get_temp_dir() . '/verdict-' . bin2hex(random_bytes(6));
    mkdir($dossier . '/artefacts', 0777, true);
    foreach ($junits as $part => $nombre) {
        mkdir("{$dossier}/artefacts/pest-part-{$part}/parts", 0777, true);
        file_put_contents("{$dossier}/artefacts/pest-part-{$part}/junit-{$part}.xml", '<testsuites>' . str_repeat("<testcase name=\"t\"/>\n", $nombre) . '</testsuites>');
    }
    if ($total !== null) {
        file_put_contents($dossier . '/artefacts/pest-part-' . array_key_first($junits) . '/parts/total.txt', $total . "\n");
    }
    file_put_contents($dossier . '/verdict.sh', (string) (array_values($etapes)[0]['run'] ?? 'exit 99'));
    $commande = sprintf('cd %s && RESULTAT_BACKEND=%s RESULTAT_FILET=%s bash verdict.sh 2>&1', escapeshellarg($dossier), escapeshellarg($backend), escapeshellarg($filet));
    exec($commande, $sortie, $code);
    exec('rm -rf ' . escapeshellarg($dossier));

    return [$code, implode("\n", $sortie)];
}

test('VERDICT — TEMOIN : 8 parts pleines, total exact : vert', function () {
    [$code, $sortie] = verdictJoue([1 => 3, 2 => 4, 3 => 5, 4 => 6, 5 => 1, 6 => 1, 7 => 1, 8 => 1], '22');
    expect($code)->toBe(0, $sortie);
});

test('VERDICT — il refuse des que quelque chose manque', function (array $junits, ?string $total, string $backend, string $filet, string $motif) {
    [$code, $sortie] = verdictJoue($junits, $total, $backend, $filet);
    expect($code)->toBe(1, $sortie)->and($sortie)->toContain($motif);
})->with([
    // Le total est ajuste a la somme jouee : SEULE la part absente ou vide peut faire refuser.
    'une part manque' => [[1 => 3, 2 => 4, 3 => 5, 5 => 1, 6 => 1, 7 => 1, 8 => 1], '16', 'success', 'success', 'junit-4.xml'],
    'une part inattendue remplace la part 4' => [[1 => 3, 2 => 4, 3 => 5, 5 => 1, 6 => 1, 7 => 1, 8 => 1, 9 => 6], '22', 'success', 'success', 'junit-4.xml'],
    'une part en trop' => [[1 => 3, 2 => 4, 3 => 5, 4 => 6, 5 => 1, 6 => 1, 7 => 1, 8 => 1, 9 => 1], '23', 'success', 'success', 'exactement 8 attendus'],
    'une part vide' => [[1 => 3, 2 => 4, 3 => 5, 4 => 0, 5 => 1, 6 => 1, 7 => 1, 8 => 1], '16', 'success', 'success', 'ne contient aucun test'],
    'moins de tests que prevu' => [[1 => 3, 2 => 4, 3 => 5, 4 => 5, 5 => 1, 6 => 1, 7 => 1, 8 => 1], '22', 'success', 'success', 'Somme jouée (21) ≠ total listé (22)'],
    'plus de tests que prevu' => [[1 => 3, 2 => 4, 3 => 5, 4 => 7, 5 => 1, 6 => 1, 7 => 1, 8 => 1], '22', 'success', 'success', 'Somme jouée (23) ≠ total listé (22)'],
    'total absent' => [[1 => 3, 2 => 4, 3 => 5, 4 => 6, 5 => 1, 6 => 1, 7 => 1, 8 => 1], null, 'success', 'success', 'parts/total.txt introuvable'],
    'total vide' => [[1 => 3, 2 => 4, 3 => 5, 4 => 6, 5 => 1, 6 => 1, 7 => 1, 8 => 1], '', 'success', 'success', 'non numérique'],
    'une part annulee' => [[1 => 3, 2 => 4, 3 => 5, 4 => 6, 5 => 1, 6 => 1, 7 => 1, 8 => 1], '22', 'cancelled', 'success', 'cancelled'],
    'une part rouge' => [[1 => 3, 2 => 4, 3 => 5, 4 => 6, 5 => 1, 6 => 1, 7 => 1, 8 => 1], '22', 'failure', 'success', 'failure'],
    'parts sautees' => [[1 => 3, 2 => 4, 3 => 5, 4 => 6, 5 => 1, 6 => 1, 7 => 1, 8 => 1], '22', 'skipped', 'success', 'skipped'],
    'filet saute' => [[1 => 3, 2 => 4, 3 => 5, 4 => 6, 5 => 1, 6 => 1, 7 => 1, 8 => 1], '22', 'success', 'skipped', 'filet de non-régression'],
]);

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

    foreach ([2, 3, 4, 5, DECOUPAGE_PARTS_CI] as $total) {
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
