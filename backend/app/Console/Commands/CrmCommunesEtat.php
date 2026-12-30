<?php

namespace App\Console\Commands;

use App\Crm\Referentiels\Communes;
use Illuminate\Console\Command;
use Throwable;

/**
 * Dit ce qui est chargé dans le référentiel des communes. LECTURE SEULE : la
 * mise en ligne l'appelle après le chargement pour le prouver dans son journal.
 */
class CrmCommunesEtat extends Command
{
    protected $signature = 'crm:communes:etat';

    protected $description = 'Dit le nombre de communes chargées et la date du dernier chargement (lecture seule).';

    public function handle(): int
    {
        try {
            $etat = Communes::etat();
        } catch (Throwable $e) {
            // La cause sans le message : il porterait la requête.
            $this->error('Communes : lecture impossible (' . class_basename($e) . ').');

            return self::FAILURE;
        }
        if ($etat['chargees'] === 0) {
            $this->error('Communes : aucune commune chargée.');

            return self::FAILURE;
        }
        $date = $etat['dernier_chargement'] === null ? 'date du dernier chargement inconnue' : "dernier chargement le {$etat['dernier_chargement']} (UTC)";
        $this->line("Communes : {$etat['chargees']} chargées, dont {$etat['avec_population']} avec population ; {$date}.");

        return self::SUCCESS;
    }
}
