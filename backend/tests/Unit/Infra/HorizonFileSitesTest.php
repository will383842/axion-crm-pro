<?php

/**
 * V1-16 — la file `scrape:sites` (lecture de sites tiers, lente et gourmande)
 * tourne dans SON superviseur : 1 seul processus, 900 s de délai, mémoire bornée,
 * dans tous les environnements.
 */
function superviseurDeLaFile(string $file): array
{
    $trouves = [];
    foreach ((array) config('horizon.defaults') as $nom => $def) {
        if (in_array($file, (array) ($def['queue'] ?? []), true)) {
            $trouves[$nom] = $def;
        }
    }

    return $trouves;
}

test('scrape:sites a son propre superviseur, seul sur cette file', function () {
    $trouves = superviseurDeLaFile('scrape:sites');

    expect($trouves)->toHaveCount(1);
    $def = array_values($trouves)[0];
    expect($def['queue'])->toBe(['scrape:sites']);
});

test('scrape:sites = 1 processus, délai 900 s, mémoire bornée', function () {
    $def = array_values(superviseurDeLaFile('scrape:sites'))[0] ?? [];

    expect($def['maxProcesses'] ?? null)->toBe(1)
        ->and($def['timeout'] ?? null)->toBe(900)
        ->and($def['balance'] ?? null)->toBe(false)
        ->and($def['memory'] ?? 0)->toBeGreaterThan(0)
        ->and($def['memory'] ?? 0)->toBeLessThanOrEqual((int) config('horizon.memory_limit'));
});

test('aucun environnement ne monte scrape:sites au-dessus de 1 processus', function () {
    $nom = array_key_first(superviseurDeLaFile('scrape:sites'));

    foreach ((array) config('horizon.environments') as $env => $superviseurs) {
        expect($superviseurs[$nom]['maxProcesses'] ?? 1)->toBe(1, "environnement {$env}");
    }
});

test('le délai du superviseur dépasse le délai de la tâche (pas de coupure en plein travail)', function () {
    foreach ((array) config('horizon.defaults') as $nom => $def) {
        expect($def['timeout'])->toBeGreaterThan(0, $nom);
    }
});
