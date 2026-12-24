<?php

namespace App\Exceptions;

use RuntimeException;

/** Une erreur de la base à message fixe (l'original cite ses valeurs liées), sans exception précédente : seul son code est gardé. */
final class ErreurDeLaBase extends RuntimeException
{
    public function __construct(string $message, public readonly ?string $sqlstate)
    {
        parent::__construct($message);
    }
}
