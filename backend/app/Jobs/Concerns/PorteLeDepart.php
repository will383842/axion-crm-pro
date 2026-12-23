<?php

namespace App\Jobs\Concerns;

/**
 * Jeton de départ d'une collecte (`ScrapingCampaign::jetonDepart()`), porté par la charge de la tâche.
 *
 * Propriété DÉCLARÉE, jamais un paramètre promu : une tâche mise en file avant ce lot se relit sans erreur, avec un jeton nul
 * (même raison que `RunsInWorkspace::$espaceCible`).
 */
trait PorteLeDepart
{
    public ?string $depart = null;

    public function auDepart(?string $jeton): static
    {
        $this->depart = $jeton;

        return $this;
    }
}
