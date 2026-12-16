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

test('chaque environnement démarre le superviseur de scrape:sites avec exactement 1 processus', function () {
    $nom = array_key_first(superviseurDeLaFile('scrape:sites'));
    $environnements = (array) config('horizon.environments');

    expect($environnements)->not->toBeEmpty();
    foreach ($environnements as $env => $superviseurs) {
        // Pas de message en 2e argument : `toHaveKey($cle, $valeur)` le prendrait pour une valeur à égaler.
        expect(array_key_exists($nom, $superviseurs))->toBeTrue("environnement {$env} : superviseur absent, Horizon ne le démarrerait pas");
        expect($superviseurs[$nom]['maxProcesses'] ?? null)->toBe(1, "environnement {$env}");
    }
});

test('le service horizon de docker-compose.yml a une limite mémoire au-dessus de 192 Mo', function () {
    $fichier = dirname(__DIR__, 4) . '/docker-compose.yml';
    $texte = (string) file_get_contents($fichier);

    expect($texte)->toMatch('/^  horizon:.*?^    mem_limit: (\d+)([mg])\s*$/ms');
    preg_match('/^  horizon:.*?^    mem_limit: (\d+)([mg])\s*$/ms', $texte, $m);
    $mo = (int) $m[1] * ($m[2] === 'g' ? 1024 : 1);
    expect($mo)->toBeGreaterThan(192 + 256)->and($mo)->toBeLessThanOrEqual(3072);
});
