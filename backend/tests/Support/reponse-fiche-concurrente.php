<?php

/**
 * Sous-processus de `ReponsesFicheConcurrenteTest` : un geste « relier à une fiche » RÉEL, sur sa connexion.
 * Usage : php reponse-fiche-concurrente.php <espace> <utilisateur> <réponse> <lever le doute : 0|1>
 * Écrit l'état rendu, la fiche liée et si le doute est levé, ou l'erreur.
 */

require __DIR__ . '/garde_environnement_ouvrier.php'; // première instruction : hors APP_ENV=testing, arrêt code 3

use App\Envoi\Reponses\ServiceReponses;
use Illuminate\Contracts\Console\Kernel;

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $ws, $utilisateur, $reponse, $lever] = $argv;
try {
    [$etat, $resume] = $app->make(ServiceReponses::class)->creerFiche($ws, $utilisateur, (int) $reponse, 'Alex', 'ZZRELIE', 'ZZ Course', 'test', $lever === '1');
    echo $etat, ' ', $resume['destinataire_id'] ?? 'aucune', ' ', match ($resume['doute_leve'] ?? null) {
        true => 'levé', false => 'non levé', default => 'non dit',
    };
} catch (Throwable $e) {
    echo get_class($e), ' ', $e->getMessage();
}
