<?php

namespace App\Envoi\Serveur\Contrat;

/** Commande `reprise` datée : le contrôle « aucun arrêt depuis le repère » et l'écriture de l'intention sont faits sous un même verrou, juste avant l'envoi. */
interface CommandeurReprise extends CommandeurServeur
{
    /** @return bool faux : un arrêt est plus récent que `$repere`, RIEN n'a été envoyé */
    public function reprendre(string $workspaceId, string $source, string $commandeId, int $repere): bool;
}
