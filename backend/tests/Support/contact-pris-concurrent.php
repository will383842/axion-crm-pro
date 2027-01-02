<?php

/** Sous-processus de `ContactPrisConcurrentTest` : un « contact pris » réel, sur sa connexion. Usage : php … <espace> <entreprise> <auteur> */

require __DIR__ . '/garde_environnement_ouvrier.php'; // première instruction : hors APP_ENV=testing, arrêt code 3

use App\Crm\Gestes\ContactPris;
use Illuminate\Contracts\Console\Kernel;

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

try {
    echo (new ContactPris)->noter($argv[1], 'entreprise', (int) $argv[2], null, $argv[3])['deja_note'] ? 'DEJA' : 'NOTE';
} catch (Throwable $e) {
    echo get_class($e), ' ', $e->getCode();
}
