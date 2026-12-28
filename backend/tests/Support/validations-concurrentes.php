<?php

/**
 * Sous-processus de `SecondeTransmissionCourseTest` : UN clic « Créer la fiche », réel, sur sa connexion.
 * Usage : php validations-concurrentes.php <espace> <transmission> <empreinte affichée>. Écrit « FAIT », le motif du refus, ou l'erreur.
 */

require __DIR__ . '/garde_environnement_ouvrier.php'; // première instruction : hors APP_ENV=testing, arrêt code 3

use App\Crm\Ingest\AppliquerEnrichissement;
use App\Crm\Ingest\EnrichissementRefuse;
use Illuminate\Contracts\Console\Kernel;
use Tests\Support\BancMicroCrm;

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
BancMicroCrm::ouvrir();

[, $ws, $id, $empreinte] = $argv;
try {
    $app->make(AppliquerEnrichissement::class)->appliquer($ws, (int) $id, '00000000-0000-4000-8000-0000000000b1', ['creer_nouvelle' => true, 'empreinte' => $empreinte]);
    echo 'FAIT';
} catch (EnrichissementRefuse $e) {
    echo $e->motif;
} catch (Throwable $e) {
    echo get_class($e), ' ', $e->getMessage();
}
