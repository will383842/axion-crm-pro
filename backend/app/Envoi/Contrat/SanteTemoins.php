<?php

namespace App\Envoi\Contrat;

/** Santé pendant les journées de témoins, avant tout feu vert. `ServeurEnvoi::sante()`, elle, n'interroge aucun serveur réel sans feu vert accordé. */
interface SanteTemoins
{
    public function santeAvantFeuVert(): SanteServeur;
}
