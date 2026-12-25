<?php

namespace App\Envoi\Serveur;

use App\Envoi\Serveur\Contrat\CommandeurReprise;
use App\Envoi\Serveur\Contrat\CommandeurServeur;
use App\Envoi\Serveur\Kumo\RegistreInjections;
use Illuminate\Support\Str;

/**
 * Une demande de reprise vers UN serveur, la même pour la commande et pour le rejoueur : envoi, puis levée du registre local, seulement
 * si aucune pause n'est postérieure à la demande. Si un arrêt est arrivé alors que la reprise était partie, l'ordre dans lequel le serveur
 * les a reçus est inconnu : une pause lui est renvoyée. Au moindre doute, l'envoi reste arrêté.
 */
final class DemandeReprise
{
    public function __construct(private readonly CommandeurServeur $commandeur, private readonly RegistreInjections $registre) {}

    /** @return 'repris'|'depassee'|'arretee'|'douteuse' dépassée : rien n'est parti ; arrêtée : pause renvoyée ; douteuse : une pause plus ancienne peut encore arriver */
    public function executer(string $ws, string $source, string $commandeId, int $repere): string
    {
        try {
            if ($this->commandeur instanceof CommandeurReprise) {
                if (! $this->commandeur->reprendre($ws, $source, $commandeId, $repere)) {
                    return 'depassee';
                }
            } else {
                $this->commandeur->commander($ws, $source, $commandeId, 'reprise');
            }
            if ($this->registre->leverPause($ws, $source, $repere)) {
                return 'repris';
            }
        } catch (ServeurEnvoiRefuse $e) {
            $this->confirmerArret($ws, $source, $repere); // réponse perdue : la reprise a pu être appliquée quand même

            throw $e;
        }

        return $this->confirmerArret($ws, $source, $repere) ? 'arretee' : 'douteuse';
    }

    private function confirmerArret(string $ws, string $source, int $repere): bool
    {
        if (! $this->registre->arretDepuis($ws, $repere)) {
            return false;
        }
        try {
            $this->commandeur->commander($ws, $source, (string) Str::uuid(), 'pause');
        } catch (ServeurEnvoiRefuse) {
            // Déjà au journal comme intention sans réponse (rejouée), ou lue comme état inconnu par la commande : jamais « repris ».
        }

        return true;
    }
}
