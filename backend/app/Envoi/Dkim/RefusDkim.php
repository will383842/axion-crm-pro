<?php

namespace App\Envoi\Dkim;

use RuntimeException;

/** Refus d'une demande de clé : code stable, phrase française, statut HTTP. Jamais un extrait de la réponse du serveur. */
final class RefusDkim extends RuntimeException
{
    public function __construct(public readonly string $erreur, string $message, public readonly int $statut = 409)
    {
        parent::__construct($message);
    }
}
