<?php

namespace App\Envoi\Serveur\Kumo;

use RuntimeException;

/** La passerelle attend (503 : espace en pause, source à préciser, liste des sources invalide) : rien n'est parti, rien n'est compté. */
final class InjectionEnAttente extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('injection en attente côté serveur d\'envoi, rien n\'est parti');
    }
}
