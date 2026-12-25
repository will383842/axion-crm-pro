<?php

/**
 * Sous-processus des tests simultanés d'EM-12 : démarre l'application, attend l'instant convenu, puis confirme un changement.
 * Sortie 0 = accepté, 3 = refusé.
 * Usage : php ip-domaine-concurrent.php <espace> <utilisateur> <demande> <code> <instant-unix-décimal> <geste> <saisie-json>
 */

require __DIR__ . '/garde_environnement_ouvrier.php'; // première instruction : hors APP_ENV=testing, arrêt code 3

use App\Envoi\Creation\ErreurCreation;
use App\Envoi\Serveur\Acces\ChangementIpDomaine;
use Illuminate\Contracts\Console\Kernel;

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $espace, $utilisateur, $demande, $code, $instant, $geste, $saisie] = $argv;
while (microtime(true) < (float) $instant) {
    usleep(200);
}
try {
    $app->make(ChangementIpDomaine::class)->confirmer($espace, $utilisateur, 'Compte Test', $demande, $code, $geste, json_decode($saisie, true, 4, JSON_THROW_ON_ERROR));
} catch (ErreurCreation $e) {
    fwrite(STDOUT, $e->erreur);
    exit(3);
}
exit(0);
