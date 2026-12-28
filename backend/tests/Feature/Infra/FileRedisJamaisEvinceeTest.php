<?php

use Tests\TestCase;

uses(TestCase::class);

/**
 * Le même Redis porte le cache et les files. Une tâche en attente n'a pas de durée de vie : une politique `allkeys-*` peut l'effacer quand la mémoire est
 * pleine, sans erreur ni alerte. `volatile-*` n'écarte que les clés à durée limitée. Lit ce que le dépôt prescrit, pas le conteneur qui tourne.
 */
test('aucun Redis du dépôt ne peut effacer une tâche en attente', function () {
    $vus = 0;
    foreach (glob(base_path('../docker-compose*.yml')) ?: [] as $fichier) {
        // Sans les commentaires : ils expliquent justement la politique interdite.
        $texte = (string) preg_replace('/^\s*#.*$/m', '', (string) file_get_contents($fichier));
        preg_match_all('/--maxmemory-policy\s+([a-z-]+)/', $texte, $politiques);
        foreach ($politiques[1] as $politique) {
            $vus++;
            expect($politique)->toBeIn(['volatile-lru', 'noeviction']);
        }
    }
    expect($vus)->toBeGreaterThanOrEqual(2);
});
