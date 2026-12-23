<?php

/**
 * CAPACITÉ DE LA CI — ne pas rejouer sur `main` ce que la PR a déjà prouvé.
 *
 * - `demo.yml` et `a11y.yml` (qui appelle `e2e.yml`) : `pull_request` seulement.
 * - `deploy-direct-ssh.yml` : la documentation seule ne redéploie pas, des tests
 *   seuls OUI (un correctif de test débloque un déploiement refusé par la CI) ;
 *   un déploiement en cours n'est JAMAIS annulé.
 */

use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

uses(TestCase::class);

function workflowCapacite(string $nom): array
{
    return Yaml::parseFile(base_path('../.github/workflows/' . $nom . '.yml'));
}

function declencheursCapacite(string $nom): array
{
    $wf = workflowCapacite($nom);

    return $wf['on'] ?? $wf[true];
}

/** Motif `paths-ignore` de GitHub : `**` traverse les dossiers, `*` non. */
function ignoreParLeDeploiement(string $fichier): bool
{
    foreach (declencheursCapacite('deploy-direct-ssh')['push']['paths-ignore'] as $motif) {
        $regex = strtr(preg_quote($motif, '#'), ['\*\*/' => '(?:.*/)?', '\*\*' => '.*', '\*' => '[^/]*']);
        if (preg_match('#^' . $regex . '$#', $fichier) === 1) {
            return true;
        }
    }

    return false;
}

it('la démo et l\'accessibilité tournent sur pull_request, et sur rien d\'autre', function () {
    foreach (['demo', 'a11y'] as $nom) {
        expect(array_keys(declencheursCapacite($nom)))->toBe(['pull_request'], $nom);
    }
});

it('la documentation seule ne redéploie pas', function () {
    foreach (['README.md', 'docs/envoi/plan.md', 'docs/maquettes/ecran.html', 'backend/AGENTS.md'] as $fichier) {
        expect(ignoreParLeDeploiement($fichier))->toBeTrue($fichier);
    }
});

// `ci.yml` ne tourne sur `main` que par ce workflow (`needs: [ci]`) : ignorer les
// tests laisserait du code non déployé après leur correctif, et sans vérification.
it('des tests seuls redéploient, y compris un instantané lu par l\'application', function () {
    foreach ([
        'backend/tests/Feature/ExempleTest.php', 'frontend/tests/lib/exemple.test.ts',
        'frontend/src/features/exemple/Page.test.tsx', 'workers/tests/exemple.test.ts',
        // Lu par `crm:droits:verifier`, copié dans l'image.
        'backend/tests/Feature/Droits/instantanes/matrice-droits.json',
    ] as $fichier) {
        expect(ignoreParLeDeploiement($fichier))->toBeFalse($fichier);
    }
});

it('TÉMOIN : tout ce qui part en production redéploie encore', function () {
    foreach ([
        'backend/app/Models/User.php', 'backend/composer.lock', 'backend/database/migrations/x.php',
        'frontend/src/features/exemple/Page.tsx', 'frontend/src/lib/test.ts', 'frontend/pnpm-lock.yaml',
        'workers/src/main.ts', 'Dockerfile.laravel', 'docker-compose.prod.yml', 'infra/caddy/Caddyfile',
    ] as $fichier) {
        expect(ignoreParLeDeploiement($fichier))->toBeFalse($fichier);
    }
});

it('un déploiement en cours n\'est jamais annulé', function () {
    expect(workflowCapacite('deploy-direct-ssh')['concurrency'])
        ->toBe(['group' => 'deploy-direct-ssh', 'cancel-in-progress' => false]);
});
