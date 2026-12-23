<?php

/**
 * GARDE : lot E1 — la mise en ligne ne rejoue pas une CI COMPLÈTE déjà verte sur le
 * MÊME arbre git, et la rejoue dans tous les autres cas.
 *
 * - `ci.yml` / `preuve-ci-complete` publie `ci-complete-<arbre>` : jamais en brouillon,
 *   sur un fork, avec un job rouge ou sauté, ni avec des tests workers allégés.
 * - `deploy-direct-ssh.yml` : `decision` (« non » dans le doute) → `ci-complete`
 *   (sautée si « oui ») → `ci`, la porte → `deploy`.
 * Les scripts sont EXÉCUTÉS tels qu'écrits dans le YAML, avec un faux `gh`.
 */

use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

const ARBRE_E1 = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
const TETE_E1 = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
const COMMIT_E1 = 'cccccccccccccccccccccccccccccccccccccccc';
const DEPOT_E1 = 'proprietaire/depot';

function workflowE1(string $nom): array
{
    return (array) Yaml::parseFile(dirname(__DIR__, 4) . '/.github/workflows/' . $nom);
}

/** Exécute un script du YAML ; rend [code, sortie, contenu de GITHUB_OUTPUT]. */
function executerE1(string $script, array $env, array $reponses = []): array
{
    $dossier = sys_get_temp_dir() . '/e1-' . bin2hex(random_bytes(6));
    mkdir($dossier);
    foreach ($reponses as $nom => $corps) {
        file_put_contents("{$dossier}/{$nom}.json", is_string($corps) ? $corps : json_encode($corps));
    }
    // Faux `gh` : une réponse absente = API en panne (code 1). `artefacts` ne répond que pour le run demandé.
    file_put_contents($dossier . '/gh', <<<'SH'
    #!/usr/bin/env bash
    case "$2" in
      */git/commits/*) f=commit ;;
      */commits/*/pulls) f=pulls ;;
      */actions/workflows/ci.yml/runs*) f=runs ;;
      */actions/runs/77/artifacts*) f=artefacts ;;
      *) exit 1 ;;
    esac
    cat "$(dirname "$0")/$f.json"
    SH);
    chmod($dossier . '/gh', 0755);
    touch($dossier . '/sortie');

    $processus = new Process(['bash', '-e', '-c', $script], $dossier, $env + [
        'PATH' => $dossier . ':' . getenv('PATH'),
        'GITHUB_OUTPUT' => $dossier . '/sortie',
        'GITHUB_STEP_SUMMARY' => $dossier . '/resume',
    ], null, 30);
    $code = $processus->run();
    $sortie = (string) file_get_contents($dossier . '/sortie');
    array_map('unlink', glob($dossier . '/*') ?: []);
    rmdir($dossier);

    return [$code, $processus->getOutput() . $processus->getErrorOutput(), $sortie];
}

/** Le cas où TOUT est prouvé ; chaque ligne de la table n'en change qu'une chose. */
function casSainE1(): array
{
    return [
        'env' => ['DEPOT' => DEPOT_E1, 'SHA' => COMMIT_E1, 'EVENEMENT' => 'push', 'REF' => 'refs/heads/main', 'DESACTIVEE' => '', 'ATTENTE' => '0'],
        'commit' => ['tree' => ['sha' => ARBRE_E1]],
        'pulls' => [[
            'merged_at' => '2026-12-23T00:00:00Z', 'merge_commit_sha' => COMMIT_E1, 'base' => ['ref' => 'main'],
            'head' => ['sha' => TETE_E1, 'repo' => ['full_name' => DEPOT_E1]],
        ]],
        'runs' => ['workflow_runs' => [[
            'id' => 77, 'run_number' => 5, 'status' => 'completed', 'conclusion' => 'success', 'event' => 'pull_request',
            'path' => '.github/workflows/ci.yml', 'head_sha' => TETE_E1,
            'repository' => ['full_name' => DEPOT_E1], 'head_repository' => ['full_name' => DEPOT_E1],
        ]]],
        'artefacts' => ['artifacts' => [['name' => 'ci-complete-' . ARBRE_E1, 'expired' => false]]],
    ];
}

dataset('decisions E1', [
    'arbre identique, tout est prouvé' => [[], 'oui'],
    'variable à false = réutilisation active' => [['env.DESACTIVEE' => 'false'], 'oui'],
    'arbre différent' => [['commit.tree.sha' => str_repeat('d', 40)], 'non'],
    'arbre illisible' => [['commit.tree.sha' => null], 'non'],
    'run rouge' => [['runs.workflow_runs.0.conclusion' => 'failure'], 'non'],
    'run annulé' => [['runs.workflow_runs.0.conclusion' => 'cancelled'], 'non'],
    'run sauté' => [['runs.workflow_runs.0.conclusion' => 'skipped'], 'non'],
    'run jamais terminé' => [['runs.workflow_runs.0.status' => 'in_progress', 'runs.workflow_runs.0.conclusion' => null], 'non'],
    'run plus récent rouge' => [['runs.workflow_runs.1' => ['id' => 78, 'run_number' => 6, 'status' => 'completed', 'conclusion' => 'failure']], 'non'],
    'aucun run' => [['runs.workflow_runs' => []], 'non'],
    'autre workflow' => [['runs.workflow_runs.0.path' => '.github/workflows/demo.yml'], 'non'],
    'autre événement' => [['runs.workflow_runs.0.event' => 'workflow_dispatch'], 'non'],
    'run venu d\'un fork' => [['runs.workflow_runs.0.head_repository.full_name' => 'tiers/depot'], 'non'],
    'PR venue d\'un fork' => [['pulls.0.head.repo.full_name' => 'tiers/depot'], 'non'],
    'PR non fusionnée' => [['pulls.0.merged_at' => null], 'non'],
    'PR d\'un autre commit' => [['pulls.0.merge_commit_sha' => TETE_E1], 'non'],
    'aucune PR (poussée directe)' => [['pulls' => []], 'non'],
    // Brouillon ou CI allégée : `preuve-ci-complete` n'a rien publié (ancien nom ignoré).
    'brouillon ou CI allégée : pas de preuve' => [['artefacts.artifacts' => []], 'non'],
    'ancien artefact d\'observation' => [['artefacts.artifacts.0.name' => 'ci-arbre-' . ARBRE_E1], 'non'],
    'artefact expiré' => [['artefacts.artifacts.0.expired' => true], 'non'],
    'API en panne : commit' => [['commit' => null], 'non'],
    'API en panne : PR' => [['pulls' => null], 'non'],
    'API en panne : runs' => [['runs' => null], 'non'],
    'API en panne : artefacts' => [['artefacts' => null], 'non'],
    'API : réponse qui n\'est pas du JSON' => [['artefacts' => '<html>'], 'non'],
    'variable de retour arrière' => [['env.DESACTIVEE' => 'true'], 'non'],
    'variable à valeur inattendue' => [['env.DESACTIVEE' => 'oui'], 'non'],
    'lancement manuel' => [['env.EVENEMENT' => 'workflow_dispatch'], 'non'],
    'autre branche' => [['env.REF' => 'refs/heads/autre'], 'non'],
]);

test('E1 — table de décision', function (array $changements, string $attendu) {
    $cas = casSainE1();
    foreach ($changements as $chemin => $valeur) {
        data_set($cas, $chemin, $valeur);
    }
    $env = $cas['env'];
    unset($cas['env']);

    $script = (string) workflowE1('deploy-direct-ssh.yml')['jobs']['decision']['steps'][0]['run'];
    [$code, $texte, $sortie] = executerE1($script, $env, array_filter($cas, fn ($r) => $r !== null));

    expect($code)->toBe(0, $texte)
        ->and($sortie)->toBe("reutilisable={$attendu}\n", $texte);
})->with('decisions E1');

test('E1 — la porte : CI verte OU réutilisation prouvée, jamais un simple « skipped »', function (string $ci, string $decision, string $reponse, bool $passe) {
    $porte = workflowE1('deploy-direct-ssh.yml')['jobs']['ci'];
    [$code] = executerE1((string) $porte['steps'][0]['run'], [
        'RESULTAT_CI' => $ci, 'RESULTAT_DECISION' => $decision, 'REUTILISABLE' => $reponse,
    ]);

    expect($code === 0)->toBe($passe);
})->with([
    'CI verte' => ['success', 'success', 'non', true],
    'CI verte, décision en panne' => ['success', 'failure', '', true],
    'réutilisation prouvée' => ['skipped', 'success', 'oui', true],
    'sautée, réponse non' => ['skipped', 'success', 'non', false],
    'sautée, réponse vide' => ['skipped', 'success', '', false],
    'sautée, décision en échec' => ['skipped', 'failure', 'oui', false],
    'sautée, décision sautée' => ['skipped', 'skipped', '', false],
    'CI rouge' => ['failure', 'success', 'non', false],
    'CI rouge malgré un oui' => ['failure', 'success', 'oui', false],
    'CI annulée' => ['cancelled', 'success', 'oui', false],
]);

test('E1 — câblage de la mise en ligne : décision → CI → porte → deploy', function () {
    $jobs = workflowE1('deploy-direct-ssh.yml')['jobs'];

    expect(array_keys($jobs))->toBe(['decision', 'ci-complete', 'ci', 'deploy'])
        ->and($jobs['ci-complete']['uses'])->toBe('./.github/workflows/ci.yml')
        ->and($jobs['ci-complete']['needs'])->toBe(['decision'])
        ->and($jobs['ci-complete']['if'])->toBe("\${{ !cancelled() && (needs.decision.result != 'success' || needs.decision.outputs.reutilisable != 'oui') }}")
        ->and($jobs['ci']['needs'])->toBe(['decision', 'ci-complete'])
        ->and($jobs['ci']['if'])->toBe('always()')
        ->and($jobs['ci']['steps'])->toHaveCount(1)
        ->and($jobs['ci']['steps'][0])->not->toHaveKeys(['if'])
        ->and($jobs['ci']['steps'][0]['env'])->toBe([
            'RESULTAT_CI' => '${{ needs.ci-complete.result }}',
            'RESULTAT_DECISION' => '${{ needs.decision.result }}',
            'REUTILISABLE' => '${{ needs.decision.outputs.reutilisable }}',
        ])
        ->and($jobs['deploy']['needs'])->toBe(['ci'])
        ->and($jobs['deploy']['if'])->toBe("\${{ !cancelled() && needs.ci.result == 'success' }}")
        ->and($jobs['deploy']['permissions'])->toBe(['contents' => 'read']);
    foreach (['decision', 'ci'] as $nom) {
        expect(Yaml::dump($jobs[$nom], 10))->not->toContain('continue-on-error');
    }
});

test('E1 — la décision : aucun secret, lecture seule, variable de retour arrière', function () {
    $decision = workflowE1('deploy-direct-ssh.yml')['jobs']['decision'];
    $texte = Yaml::dump($decision, 10);

    expect($decision['permissions'])->toBe(['contents' => 'read', 'actions' => 'read', 'pull-requests' => 'read'])
        ->and($decision['steps'])->toHaveCount(1)
        ->and($decision['steps'][0]['env']['DESACTIVEE'])->toBe('${{ vars.CI_REUTILISATION_DESACTIVEE }}')
        ->and($texte)->not->toContain('secrets.')
        ->and($texte)->not->toMatch('/-X\s+(POST|PUT|PATCH|DELETE)/i');
});

test('E1 — la preuve n est publiée que par une CI de PR COMPLÈTE', function () {
    $jobs = workflowE1('ci.yml')['jobs'];
    $preuve = $jobs['preuve-ci-complete'];

    // Elle attend TOUS les autres jobs : un job ajouté demain doit y entrer. Pas de `if` de
    // job : le `success()` implicite de GitHub la saute dès qu'un seul est rouge ou sauté.
    $autres = array_values(array_diff(array_keys($jobs), ['preuve-ci-complete']));
    expect($preuve['needs'])->toEqualCanonicalizing($autres)->and($preuve)->not->toHaveKey('if');

    [$complete, $checkout, $arbre, $envoi] = $preuve['steps'];
    expect($complete['if'])->toBe("github.event_name == 'pull_request' && github.event.pull_request.draft == false "
        . "&& github.event.pull_request.head.repo.full_name == github.repository && needs.changements.outputs.workers == 'true'");
    foreach ([$checkout, $arbre, $envoi] as $etape) {
        expect($etape['if'])->toStartWith("steps.complete.outputs.oui == 'true'")
            ->and($etape['continue-on-error'])->toBeTrue(); // sans preuve = CI complète, jamais un rouge
    }
    expect($checkout)->not->toHaveKey('with') // l'arbre du commit testé, pas une autre référence
        ->and($arbre['run'])->toContain("git rev-parse 'HEAD^{tree}'")
        ->and($envoi['uses'])->toStartWith('actions/upload-artifact@')
        ->and($envoi['with']['name'])->toBe('ci-complete-${{ steps.arbre.outputs.arbre }}')
        ->and($envoi['with']['retention-days'])->toBeLessThanOrEqual(14);

    // Aucun autre job, d'aucun workflow, ne publie sous ce nom.
    $publications = 0;
    foreach (glob(dirname(__DIR__, 4) . '/.github/workflows/*.yml') ?: [] as $fichier) {
        $publications += preg_match_all('/^\s*name:\s*ci-(?:complete|arbre)-/m', (string) file_get_contents($fichier));
    }
    expect($publications)->toBe(1);
});

test('E1 — sur PR, les workers sont joués même sans fichier workers, sauf réutilisation désactivée', function (string $variable, string $attendu) {
    $script = (string) workflowE1('ci.yml')['jobs']['changements']['steps'][0]['run'];
    $script = "gh() { echo backend/app/Foo.php; }\n" . $script;
    [$code, $texte, $sortie] = executerE1($script, [
        'EVENEMENT' => 'pull_request', 'DEPOT' => DEPOT_E1, 'PR' => '1', 'REUTILISATION_DESACTIVEE' => $variable,
    ]);

    expect($code)->toBe(0, $texte)->and($sortie)->toBe("workers={$attendu}\n");
})->with([['', 'true'], ['false', 'true'], ['true', 'false']]);

test('E1 — le verdict garde if always() et ses contrôles (rien n est affaibli)', function () {
    $ci = workflowE1('ci.yml');

    expect($ci['jobs']['backend-verdict']['if'])->toBe('always()')
        ->and($ci['jobs']['backend-verdict']['name'])->toBe('Backend Laravel (install + PHPStan + Pint + Pest)')
        ->and(Yaml::dump($ci['jobs']['backend-verdict'], 10))->toContain('Somme jouée (${somme}) ≠ total listé (${total})');
    // Aucun filtre de chemins sur ci.yml (un contrôle exigé resterait « en attente »).
    expect($ci['on']['pull_request'])->not->toHaveKey('paths');
});

test('E1 — le garde de NR-18 et H44-003 reste vrai sur les deux workflows de mise en ligne', function () {
    foreach (['deploy-direct-ssh.yml', 'deploy-staging.yml'] as $f) {
        $texte = (string) file_get_contents(dirname(__DIR__, 4) . '/.github/workflows/' . $f);
        expect(preg_match('/^\s+needs:\s*\[ci\]\s*$/m', $texte))->toBe(1, "{$f} doit garder « needs: [ci] ».");
    }
});
