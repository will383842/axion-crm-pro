<?php

/**
 * Sous-processus de `ReponsesDepartConcurrentTest` : un geste RÉEL, sur sa connexion. Aucun envoi.
 * Usage : php reponse-depart-concurrent.php <espace> <départ à (secondes)> reserver <utilisateur> <réponse> <clé>
 *         php reponse-depart-concurrent.php <espace> <départ à (secondes)> stop <adresse> [<adresse>] (deux : dans une même transaction, comme la relève)
 *         php reponse-depart-concurrent.php <espace> <départ à (secondes)> lien <référence>
 */

require __DIR__ . '/garde_environnement_ouvrier.php'; // première instruction : hors APP_ENV=testing, arrêt code 3

use App\Envoi\Desinscription\EnregistrerOpposition;
use App\Envoi\Desinscription\OpposerAdresse;
use App\Envoi\Reponses\ServiceReponses;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $ws, $depart, $geste] = $argv;
$reste = array_slice($argv, 4);
try {
    DB::statement("SET lock_timeout = '10s'"); // une attente sans fin finit en échec
    usleep((int) max(0, ((float) $depart - microtime(true)) * 1e6));
    echo match ($geste) {
        'reserver' => $app->make(ServiceReponses::class)->reserverDepart($ws, $reste[0], (int) $reste[1], $reste[2], 'Texte')[0],
        'stop' => WorkspaceContext::run($ws, fn (): string => DB::transaction(function () use ($app, $ws, $reste): string {
            foreach ($reste as $adresse) {
                $app->make(OpposerAdresse::class)->executer($ws, ListeSuppression::empreinte($adresse), EnregistrerOpposition::CANAL_RELEVE);
            }

            return 'stop écrit';
        })),
        'lien' => $app->make(EnregistrerOpposition::class)->executer($ws, $reste[0], EnregistrerOpposition::CANAL_PAGE) ? 'stop écrit' : 'lien inconnu',
    };
} catch (Throwable $e) {
    echo get_class($e), ' ', $e->getMessage();
}
