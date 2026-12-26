<?php

/**
 * Sous-processus de `DureesTransmissionsCourseTest` : le vidage d'un espace, ou l'inscription d'un numéro opposé, RÉELS, sur leur connexion.
 * Usage : php durees-transmissions-concurrentes.php <espace> vider | <espace> opposer <numéro>
 * Écrit les comptes du passage, « FAIT », ou l'erreur.
 */

require __DIR__ . '/garde_environnement_ouvrier.php'; // première instruction : hors APP_ENV=testing, arrêt code 3

use App\Crm\Rgpd\DureesTransmissions;
use App\Services\Dedup\DeduplicationService;
use Illuminate\Contracts\Console\Kernel;

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
config(['crm.purges_enabled' => true]);

[, $ws, $geste] = $argv;
try {
    if ($geste === 'opposer') {
        $app->make(DeduplicationService::class)->addOptOut(null, $argv[3], 'test', 'gdpr_art21', marquer: false);
        echo 'FAIT';
    } else {
        echo json_encode($app->make(DureesTransmissions::class)->passer($ws, true));
    }
} catch (Throwable $e) {
    echo get_class($e), ' ', $e->getMessage();
}
