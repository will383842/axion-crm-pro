<?php

namespace App\Exceptions;

use App\Crm\Outbound\OppositionSortante;
use Illuminate\Foundation\Exceptions\Handler;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Throwable;

/** L'écran d'une commande : une erreur de la base y montre son repère, pas ses valeurs. Les autres pannes gardent leur message, écrit pour l'opérateur. */
final class Gestionnaire extends Handler
{
    public function renderForConsole($output, Throwable $e)
    {
        // Une panne avant la configuration : pas de mode de mise au point à lire.
        if (($this->container->bound('config') && config('app.debug')) || ! OppositionSortante::porteUneRequete($e)) {
            parent::renderForConsole($output, $e);

            return;
        }
        $output->writeln('<error>' . OutputFormatter::escape('Panne : ' . new PanneSobre($e)) . '</error>');
    }
}
