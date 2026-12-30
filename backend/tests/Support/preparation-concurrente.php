<?php

/**
 * Sous-processus de `CibleFigeeConcurrenceTest` : la préparation RÉELLE d'une campagne à l'instant convenu, sous le rôle applicatif (RLS).
 * Aucun envoi, aucun réseau. STDOUT : « prete » (la préparation a répondu) ou « concurrence » (un autre appel a avancé : elle serait rejouée).
 * Usage : php preparation-concurrente.php <espace> <campagne> <horloge> <instant-unix-décimal>
 */

require __DIR__ . '/garde_environnement_ouvrier.php'; // première instruction : hors APP_ENV=testing, arrêt code 3

use App\Envoi\Campagnes\MaterialisationCampagne;
use App\Envoi\Campagnes\MaterialisationRefusee;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $ws, $campagne, $horloge, $instant] = $argv;
DB::setDefaultConnection('pgsql_app');
config(['envoi.plafond_jour' => 20]);
try {
    DB::statement("SET lock_timeout = '10s'"); // une attente sans fin finit en échec
    $service = $app->make(MaterialisationCampagne::class);
    usleep((int) max(0, ((float) $instant - microtime(true)) * 1e6));
    $service->materialiser($ws, $campagne, new DateTimeImmutable($horloge));
    echo 'prete';
} catch (MaterialisationRefusee $e) {
    echo $e->motif === 'concurrence' ? 'concurrence' : 'refus:' . $e->motif;
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e) . ' : ' . $e->getMessage());
    exit(4);
}
