<?php

/**
 * AUDIT VITESSE DE LIVRAISON (2026-12-17) — correctifs sûrs et réversibles.
 *
 * 1. Un brouillon reçoit un retour PHPStan + Pint RAPIDE (job non exigé),
 *    au lieu de le découvrir au passage « prêt pour relecture ».
 * 2. Les navigateurs Playwright sont mis en cache et leur installation est
 *    rejouée en cas de panne d'infra (dépôt apt tiers non signé, réseau).
 *
 * Rapport : docs/AUDIT-VITESSE-LIVRAISON-2026-12-17.md
 */

use Symfony\Component\Yaml\Yaml;

/** @return array<string, mixed> */
function workflowVitesse(string $nom): array
{
    return Yaml::parseFile(dirname(__DIR__, 3) . '/.github/workflows/' . $nom . '.yml');
}

/** @param array<string, mixed> $job */
function scriptsVitesse(array $job): string
{
    return implode("\n", array_filter(array_map(fn ($e) => (string) ($e['run'] ?? ''), $job['steps'] ?? [])));
}

it('un brouillon reçoit PHPStan + Pint par un job rapide, non exigé', function () {
    $jobs = workflowVitesse('ci')['jobs'];
    expect($jobs)->toHaveKey('qualite-php-brouillon');
    $job = $jobs['qualite-php-brouillon'];

    expect((string) $job['if'])->toContain('github.event.pull_request.draft == true')
        ->and($job['timeout-minutes'] ?? null)->toBeInt()->toBeLessThanOrEqual(15);

    $script = scriptsVitesse($job);
    expect($script)->toContain('composer analyse')->toContain('pint --test');

    // Jamais un contrôle exigé ni une dépendance du verdict : il n'informe que le brouillon.
    foreach ($jobs as $nom => $autre) {
        expect((array) ($autre['needs'] ?? []))->not->toContain('qualite-php-brouillon', $nom);
    }
    expect($job['name'])->not->toBe('Backend Laravel (install + PHPStan + Pint + Pest)');
});

it('les navigateurs Playwright sont en cache et leur installation est rejouée', function (string $nom, string $jobId) {
    $job = workflowVitesse($nom)['jobs'][$jobId];
    /** @var list<array<string, mixed>> $etapes */
    $etapes = $job['steps'];
    $trouver = function (callable $critere) use ($etapes): ?array {
        foreach ($etapes as $etape) {
            if ($critere($etape)) {
                return $etape;
            }
        }

        return null;
    };

    $cache = $trouver(fn ($e) => str_starts_with((string) ($e['uses'] ?? ''), 'actions/cache@')
        && str_contains((string) ($e['with']['path'] ?? ''), 'ms-playwright'));
    expect($cache)->not->toBeNull("$nom : aucun cache des navigateurs Playwright");

    $install = $trouver(fn ($e) => str_contains((string) ($e['run'] ?? ''), 'playwright install'));
    expect($install)->not->toBeNull();
    expect((string) ($install['run'] ?? ''))
        ->toContain('for essai in 1 2 3')
        ->toContain('microsoft-prod')
        ->toContain('install-deps chromium');
})->with([
    ['a11y', 'axe-playwright'],
    ['demo', 'demo'],
    ['e2e', 'suites-cablees'],
]);
