<?php

namespace App\Console\Commands;

use App\Crm\Referentiels\Communes;
use Illuminate\Console\Command;
use InvalidArgumentException;
use Throwable;

/**
 * Charge le référentiel des communes. Rejouable : met à jour, n'efface rien.
 */
class CrmCommunesCharger extends Command
{
    protected $signature = 'crm:communes:charger {--fichier= : fichier JSON des communes (défaut : resources/referentiels/communes.json)}';

    protected $description = 'Charge le référentiel des communes (critère « dans un rayon de … km »).';

    public function handle(): int
    {
        $chemin = (string) ($this->option('fichier') ?: resource_path('referentiels/communes.json'));
        try {
            $bilan = Communes::charger($chemin);
        } catch (InvalidArgumentException $e) {
            $this->error('Rien n\'a été chargé : ' . $e->getMessage() . '. Voir resources/referentiels/LISEZMOI.md.');

            return self::FAILURE;
        } catch (Throwable $e) {
            // La cause sans le message : il porterait la requête et ses valeurs.
            $this->error('Rien n\'a été chargé : la base a refusé (' . class_basename($e) . '). La commande peut être rejouée.');

            return self::FAILURE;
        }
        $this->info("{$bilan['chargees']} communes chargées, {$bilan['sans_centre']} sans coordonnées laissées de côté.");

        return self::SUCCESS;
    }
}
