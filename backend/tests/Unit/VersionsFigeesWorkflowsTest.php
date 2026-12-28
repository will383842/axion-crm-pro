<?php

use Symfony\Component\Yaml\Yaml;

/**
 * GARDE : versions figées et valeurs passées par `env:` dans les ateliers GitHub.
 *
 * 1. Toute action tierce (hors `actions/*`, `github/*` et chemins locaux) est désignée
 *    par un sha complet de 40 caractères, suivi de sa version en commentaire.
 * 2. Aucun `run:` ne contient une valeur d'entrée, d'événement ou de nom de branche :
 *    elle passe par `env:` et se lit entre guillemets.
 *
 * Les exceptions sont écrites une par une ci-dessous. Elles sont vides aujourd'hui.
 */

/** @var list<string> au format « fichier.yml::action@version » */
const VERSIONS_FIGEES_EXCEPTIONS = [];

/** @var list<string> au format « fichier.yml::expression » */
const VALEURS_DIRECTES_EXCEPTIONS = [];

/** @return array<string, string> chemin relatif à .github => contenu */
function vfwFichiers(): array
{
    $racine = dirname(__DIR__, 3) . '/.github';
    $fichiers = [];
    foreach (['workflows', 'actions'] as $dossier) {
        if (! is_dir("{$racine}/{$dossier}")) {
            continue;
        }
        $parcours = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator("{$racine}/{$dossier}", FilesystemIterator::SKIP_DOTS),
        );
        foreach ($parcours as $fichier) {
            if (in_array($fichier->getExtension(), ['yml', 'yaml'], true)) {
                $chemin = $fichier->getPathname();
                $fichiers[substr($chemin, strlen($racine) + 1)] = (string) file_get_contents($chemin);
            }
        }
    }
    ksort($fichiers);

    return $fichiers;
}

/** @return list<string> toutes les valeurs texte portées par la clé donnée, à toute profondeur */
function vfwValeurs(mixed $noeud, string $cle): array
{
    if (! is_array($noeud)) {
        return [];
    }
    $trouvees = [];
    foreach ($noeud as $nom => $valeur) {
        if ($nom === $cle && is_string($valeur)) {
            $trouvees[] = $valeur;
        }
        array_push($trouvees, ...vfwValeurs($valeur, $cle));
    }

    return $trouvees;
}

/** @return list<string> */
function vfwActionsNonFigees(string $yaml): array
{
    return array_values(array_filter(
        vfwValeurs(Yaml::parse($yaml), 'uses'),
        fn (string $u) => preg_match('#^(\./|actions/|github/)#', $u) !== 1
            && preg_match('/@[0-9a-f]{40}$/', $u) !== 1,
    ));
}

/** @return list<string> */
function vfwValeursDirectes(string $yaml): array
{
    $trouvees = [];
    foreach (vfwValeurs(Yaml::parse($yaml), 'run') as $script) {
        preg_match_all('/\$\{\{.*?\}\}/s', $script, $expressions);
        foreach ($expressions[0] as $expression) {
            if (preg_match('/\binputs\b|\bgithub\s*(\.\s*|\[\s*\')(event|ref|ref_name|head_ref|base_ref)\b/', $expression) === 1) {
                $trouvees[] = $expression;
            }
        }
    }

    return $trouvees;
}

test('toute action tierce est figée par un sha complet', function () {
    $ecarts = [];
    foreach (vfwFichiers() as $fichier => $yaml) {
        foreach (vfwActionsNonFigees($yaml) as $action) {
            $ecarts[] = basename($fichier) . '::' . $action;
        }
    }

    expect(array_values(array_diff($ecarts, VERSIONS_FIGEES_EXCEPTIONS)))->toBe([]);
});

test('chaque sha est suivi de sa version en commentaire', function () {
    $sansVersion = [];
    $vus = 0;
    foreach (vfwFichiers() as $fichier => $yaml) {
        preg_match_all('/^\s*(?:-\s+)?uses:\s*\S+@[0-9a-f]{40}.*$/m', $yaml, $lignes);
        foreach ($lignes[0] as $ligne) {
            $vus++;
            if (preg_match('/@[0-9a-f]{40} # v?\d+(\.\d+)*\s*$/', $ligne) !== 1) {
                $sansVersion[] = $fichier . ' : ' . trim($ligne);
            }
        }
    }

    expect($sansVersion)->toBe([]);
    expect($vus)->toBeGreaterThan(50); // témoin : la recherche voit bien les actions
});

test('aucune valeur d’entrée n’est écrite directement dans un run', function () {
    $ecarts = [];
    foreach (vfwFichiers() as $fichier => $yaml) {
        foreach (vfwValeursDirectes($yaml) as $expression) {
            $ecarts[] = basename($fichier) . '::' . $expression;
        }
    }

    expect(array_values(array_diff($ecarts, VALEURS_DIRECTES_EXCEPTIONS)))->toBe([]);
});

test('témoin : les deux recherches voient un écart et acceptent la forme attendue', function () {
    $sha = str_repeat('a', 40);
    $etapes = fn (string $etape) => "jobs:\n  a:\n    steps:\n      - {$etape}\n";

    expect(vfwActionsNonFigees($etapes('uses: x/y@v1')))->toBe(['x/y@v1']);
    expect(vfwActionsNonFigees($etapes('uses: x/y@' . substr($sha, 1))))->toHaveCount(1);
    expect(vfwActionsNonFigees($etapes("uses: x/y@{$sha} # v1")))->toBe([]);
    expect(vfwActionsNonFigees($etapes('uses: actions/checkout@v4')))->toBe([]);
    expect(vfwActionsNonFigees($etapes('uses: ./.github/workflows/ci.yml')))->toBe([]);

    foreach (['inputs.a', 'github.event.inputs.a', "github['event'].b", 'github.ref_name', 'github.head_ref'] as $valeur) {
        expect(vfwValeursDirectes($etapes("run: echo \"\${{ {$valeur} }}\"")))->toHaveCount(1);
    }
    expect(vfwValeursDirectes($etapes('run: echo "${{ matrix.part }}" "$VALEUR"')))->toBe([]);
    expect(vfwValeursDirectes($etapes("env:\n          V: \${{ inputs.a }}\n        run: echo \"\$V\"")))->toBe([]);
});
