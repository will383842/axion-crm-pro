<?php

namespace App\Support\Pannes;

use App\Exceptions\PanneSobre;
use Illuminate\Queue\Failed\DatabaseUuidFailedJobProvider;
use Throwable;

/**
 * `failed_jobs` : le repère de la panne, jamais son message. Si l'écriture échoue (table absente, base coupée), son erreur remplacerait la
 * panne d'origine et porterait la tâche entière : on journalise les deux, et la file continue.
 */
final class TachesEchoueesSobres extends DatabaseUuidFailedJobProvider
{
    public function log($connection, $queue, $payload, $exception)
    {
        try {
            return parent::log($connection, $queue, $payload, new PanneSobre($exception));
        } catch (Throwable $echec) {
            RapportPanne::journaliser($exception, 'Panne absente du registre des tâches échouées', ['registre' => RapportPanne::trace($echec)]);

            return null;
        }
    }
}
