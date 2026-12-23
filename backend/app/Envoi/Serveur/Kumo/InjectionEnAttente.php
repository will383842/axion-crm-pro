<?php

namespace App\Envoi\Serveur\Kumo;

use RuntimeException;

/** La passerelle demande d'attendre (503) : rien n'est parti, rien n'est compté. `motif` = code d'erreur de la passerelle. */
final class InjectionEnAttente extends RuntimeException
{
    public function __construct(public readonly string $motif)
    {
        parent::__construct('injection en attente côté serveur d\'envoi, rien n\'est parti');
    }
}
