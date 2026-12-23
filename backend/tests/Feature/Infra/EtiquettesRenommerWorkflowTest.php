<?php

/**
 * GARDE DU BOUTON « RENOMMER LES ÉTIQUETTES » : à la main, essai par défaut,
 * aucune saisie libre, journal public filtré. L'étape SSH est EXÉCUTÉE, `ssh`
 * étant remplacé par un simulacre local (aucun serveur touché).
 */

use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

uses(TestCase::class);

/** @return array<string, mixed> */
function etiqWorkflow(string $fichier = 'crm-etiquettes-renommer.yml'): array
{
    return (array) Yaml::parseFile(base_path('../.github/workflows/' . $fichier));
}

/** @return array{0: string, 1: int} journal et code de sortie */
function etiqLancerEtape(string $mode, string $sortieSsh, int $codeSsh = 0): array
{
    $etape = (string) collect(etiqWorkflow()['jobs']['etiquettes']['steps'])->last()['run'];
    // L'appel reçu part sur le descripteur 3, hors de la sortie que l'étape capture et filtre.
    $simulacre = 'ssh(){ printf "%s\n" ' . escapeshellarg($sortieSsh) . '; printf "APPEL %s\n" "$2" >&3; return ' . $codeSsh . "; }\n";
    exec('USER=u HOST=h MODE=' . escapeshellarg($mode) . ' bash -c ' . escapeshellarg($simulacre . $etape) . ' 3>&1 2>&1', $lignes, $code);

    return [implode("\n", $lignes), $code];
}

it('se lance à la main seulement, essai par défaut, sans aucune saisie libre', function () {
    $on = etiqWorkflow()['on'];
    expect(array_keys($on))->toBe(['workflow_dispatch'])
        ->and(array_keys($on['workflow_dispatch']['inputs']))->toBe(['mode'])
        ->and($on['workflow_dispatch']['inputs']['mode'])
        ->toMatchArray(['type' => 'choice', 'options' => ['essai', 'appliquer'], 'default' => 'essai']);
});

it('reprend les secrets, la connexion et le groupe de concurrence de finess-sante-enrichir', function () {
    $modele = etiqWorkflow('finess-sante-enrichir.yml');
    $etapes = collect(etiqWorkflow()['jobs']['etiquettes']['steps'])->keyBy('name');
    $etapesModele = collect($modele['jobs']['sante']['steps'])->keyBy('name');

    expect(etiqWorkflow()['concurrency'])->toBe($modele['concurrency'])
        ->and(etiqWorkflow()['permissions'])->toBe($modele['permissions']);
    foreach (['Setup SSH agent', 'Trust host key'] as $nom) {
        expect($etapes[$nom])->toBe($etapesModele[$nom]);
    }
    expect(array_diff($etapes['Lancer la commande sur la prod']['env'], $etapesModele['Lancer la commande sur la prod']['env']))->toBe([]);
});

it('n\'écrit que pour « appliquer » et refuse un mode inconnu avant toute connexion', function () {
    expect(etiqLancerEtape('essai', 'ESSAI')[0])->toContain('crm:etiquettes:renommer --essai')->not->toContain('--appliquer')
        ->and(etiqLancerEtape('appliquer', 'APPLIQUÉ')[0])->toContain('crm:etiquettes:renommer --appliquer');
    [$journal, $code] = etiqLancerEtape('autre', '');
    expect($code)->toBe(1)->and($journal)->not->toContain('APPEL');
});

it('n\'affiche que le bilan, et seulement le code en cas d\'échec', function () {
    $bilan = "ESSAI — rien n'a été écrit\n  rdv:diagnostic : Rendez-vous — Diagnostic IA → Rendez-vous — Premier échange : 2\n"
        . "Espaces examinés : 3\nÉtiquettes à renommer : 2\nNoms personnalisés conservés : 0";
    [$journal, $code] = etiqLancerEtape('essai', $bilan . "\nFUITE inventee@example.test");
    expect($code)->toBe(0)->and($journal)->toContain($bilan)->not->toContain('FUITE');

    [$journal, $code] = etiqLancerEtape('essai', 'SQLSTATE[42501] inventee@example.test', 7);
    expect($code)->toBe(7)->and($journal)->toContain('échec, code 7')->not->toContain('SQLSTATE');
});
