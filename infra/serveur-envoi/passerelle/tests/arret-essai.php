<?php

declare(strict_types=1);

// Pour ../../tests/arret_test.lua : écrit (« ecrire <dossier> [espace…] ») ou juge (« juger <dossier> <espace> ») avec le VRAI code.
require __DIR__.'/../src/Signature.php';
require __DIR__.'/../src/Arret.php';
[, $geste, $dossier] = $argv;
$arret = new Passerelle\Arret($dossier);
if ($geste === 'ecrire') {
    $arret->ecrire(array_slice($argv, 3));
} else {
    echo $arret->ferme($argv[3]) ? 'ferme' : 'ouvert';
}
