<?php

namespace App\Support\Partners;

use RuntimeException;

/** Réglage de canal inutilisable : la variable et la raison à part, pour que chaque canal écrive son propre message. */
final class ConfigurationCanalInvalide extends RuntimeException
{
    public function __construct(string $message, public readonly string $variable, public readonly string $raison)
    {
        parent::__construct($message);
    }
}
