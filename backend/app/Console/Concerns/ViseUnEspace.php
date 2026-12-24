<?php

namespace App\Console\Concerns;

use App\Crm\EspaceProspection;

/** Pour une commande qui sert tous les espaces, ou un seul avec `--workspace`. */
trait ViseUnEspace
{
    /**
     * L'espace demandé par `--workspace` (identifiant ou slug) : null sans l'option (tous les espaces), false s'il est inconnu, inactif ou à
     * la corbeille. C'est alors DIT, et l'appelant sort en échec : il ne trouverait rien et finirait en succès.
     */
    protected function espaceDemande(): string|false|null
    {
        $demande = $this->option('workspace');
        if ($demande === null) {
            return null;
        }
        $espace = trim($demande) === '' ? null : EspaceProspection::resoudre($demande);
        if ($espace === null || ! EspaceProspection::estActif($espace)) {
            $this->error("Espace inconnu ou inactif : « {$demande} ». Rien n'a été fait.");

            return false;
        }

        return $espace;
    }
}
