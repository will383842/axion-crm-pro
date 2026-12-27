<?php

namespace App\Envoi\Temoins;

/** Un lecteur qui sait demander au serveur si son dossier existe : la SEULE façon de passer au nom suivant sans compter une panne. */
interface DossierVerifiable
{
    /** Faux SEULEMENT si le serveur a répondu à la liste des dossiers sans nommer celui-ci. Toute panne est une exception. */
    public function dossierExiste(): bool;
}
