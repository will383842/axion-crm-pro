<?php

/**
 * Sous-processus du test des essais simultanés d'un code d'accès au serveur d'envoi : démarre l'application, attend l'instant
 * convenu, puis essaie le code. Sortie 0 = accepté, 3 = refusé.
 * Usage : php acces-serveur-code-concurrent.php <espace> <utilisateur> <demande> <code> <instant-unix-décimal>
 */

require __DIR__ . '/garde_environnement_ouvrier.php'; // première instruction : hors APP_ENV=testing, arrêt code 3

use App\Envoi\Creation\ErreurCreation;
use App\Envoi\Serveur\Acces\ChangementAccesServeur;
use Illuminate\Contracts\Console\Kernel;

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $espace, $utilisateur, $demande, $code, $instant] = $argv;
while (microtime(true) < (float) $instant) {
    usleep(200);
}
try {
    $app->make(ChangementAccesServeur::class)->confirmer($espace, $utilisateur, 'Compte Test', $demande, $code);
} catch (ErreurCreation) {
    exit(3);
}
exit(0);
