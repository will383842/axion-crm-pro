<?php

namespace App\Envoi\Restauration;

use RuntimeException;

/** Verrou du journal hors base tenu trop longtemps par un autre processus : rien n'a été écrit, l'appelant n'envoie pas. */
final class JournalOccupe extends RuntimeException
{
    public function __construct(int $secondes)
    {
        parent::__construct("Journal hors base occupé depuis plus de {$secondes} s par un autre processus (figé ?) : rien n'est noté, donc rien n'est envoyé.");
    }
}
