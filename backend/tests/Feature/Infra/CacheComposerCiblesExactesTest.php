<?php

/*
 * La recherche de sites répartie ne reprend que le cache de sa clé exacte : celle du fichier de verrouillage en cours.
 */
test('la recherche de sites repartie ne reprend aucun cache Composer approchant', function () {
    $atelier = (string) file_get_contents(dirname(__DIR__, 4) . '/.github/workflows/prospection-find-websites-distributed.yml');

    expect($atelier)->toContain("key: composer-\${{ hashFiles('backend/composer.lock') }}")->not->toContain('restore-keys');
});
