<?php

/**
 * Sous-processus de l'essai à deux connexions du signalement des fiches opposées : démarre l'application, puis signale l'adresse dans
 * l'espace donné. Code de sortie 0 = recherche faite. Usage : php signalement-concurrent.php <espace> <adresse> <numéro>
 */

require __DIR__ . '/garde_environnement_ouvrier.php'; // première instruction : hors APP_ENV=testing, arrêt code 3

use App\Crm\Rgpd\SignalementFichesOpposees;
use App\Support\WorkspaceContext;
use Illuminate\Contracts\Console\Kernel;

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $espace, $adresse, $numero] = $argv;
$fait = WorkspaceContext::run($espace, static fn (): bool => SignalementFichesOpposees::signaler($espace, $adresse, [$numero]));
exit($fait ? 0 : 3);
