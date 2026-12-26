<?php

namespace App\Envoi\Imap;

use RuntimeException;

/** Conversation de plus de {@see InscriptionsDuRetour::CHAINE_MAX} réponses, ou en boucle : son origine reste inconnue. */
final class ConversationCoupee extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Conversation trop longue ou en boucle : origine introuvable.');
    }
}
