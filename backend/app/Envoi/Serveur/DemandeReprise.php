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

    /**
     * @return 'repris'|'depassee'|'arretee'|'arret_non_confirme'|'remplacee'|'douteuse' dépassée : rien n'est parti ; arrêtée : pause renvoyée ET
     *                                                                                   confirmée ; remplacée : une reprise plus récente que l'arrêt a pris le relais ; douteuse : une autre commande brouille l'ordre
     */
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

        return $this->confirmerArret($ws, $source, $repere);
    }

    /** @return 'arretee'|'arret_non_confirme'|'remplacee'|'douteuse' */
    private function confirmerArret(string $ws, string $source, int $repere): string
    {
        $id = (string) Str::uuid();
        $suite = $this->registre->confirmerArret($ws, $source, $repere, $id);
        if ($suite !== 'a_envoyer') {
            return $suite === 'remplacee' ? 'remplacee' : 'douteuse';
        }
        try {
            $this->commandeur->commander($ws, $source, $id, 'pause');

            return 'arretee';
        } catch (ServeurEnvoiRefuse) {
            return 'arret_non_confirme'; // l'intention est au journal : le rejoueur la renverra, et l'état lu reste « inconnu »
        }
    }
}
