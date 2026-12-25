<?php

/**
 * Sous-processus du test simultané du code des clés DKIM : démarre l'application, attend l'instant convenu, puis vérifie un code.
 * Écrit « accepte » ou « refuse ».
 * Usage : php dkim-code-concurrent.php <espace> <utilisateur> <geste> <code> <instant-unix-décimal>
 */

require __DIR__ . '/garde_environnement_ouvrier.php'; // première instruction : hors APP_ENV=testing, arrêt code 3

use App\Envoi\Dkim\CodeProprietaireUsageUnique;
use Illuminate\Contracts\Console\Kernel;

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $espace, $utilisateur, $geste, $code, $instant] = $argv;
$service = $app->make(CodeProprietaireUsageUnique::class);
while (microtime(true) < (float) $instant) {
    usleep(200);
}
fwrite(STDOUT, $service->verifier($espace, $utilisateur, $geste, $code) ? 'accepte' : 'refuse');
