<?php

/**
 * Sous-processus du test de course de l'information donnée : rôle APPLICATIF, attend l'instant convenu, puis constate UN événement dans sa
 * propre transaction. Usage : php information-concurrente.php <espace> <id-injection> <livre|rebond> <instant-unix-décimal>
 */

require __DIR__ . '/garde_environnement_ouvrier.php'; // première instruction : hors APP_ENV=testing, arrêt code 3

use App\Envoi\Conformite\InformationDonnee;
use App\Support\WorkspaceContext;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $espace, $injection, $geste, $instant] = $argv;
DB::setDefaultConnection('pgsql_app');
WorkspaceContext::set($espace);
while (microtime(true) < (float) $instant) {
    usleep(200);
}
try {
    DB::transaction(fn () => $geste === 'rebond' ? (new InformationDonnee)->rebond($espace, $injection) : (new InformationDonnee)->livre($espace, $injection));
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e) . ' : ' . $e->getMessage());
    exit(1);
}
