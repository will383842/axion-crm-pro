<?php

namespace App\Exceptions;

use RuntimeException;

/** Les numéros sont fermés, seul le signalement des fiches entreprise reste à faire. Message fixe, sans exception précédente. */
final class ErreurDuSignalement extends RuntimeException
{
    public function __construct(public readonly ?string $sqlstate = null)
    {
        parent::__construct('Opposition du site : numéros fermés, fiches entreprise non signalées.');
    }
}
