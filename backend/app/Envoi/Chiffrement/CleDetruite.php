<?php

namespace App\Envoi\Chiffrement;

use RuntimeException;

/** La clé de la personne a été détruite sur décision écrite : le texte chiffré est définitivement illisible. */
final class CleDetruite extends RuntimeException
{
    public static function pour(): self
    {
        return new self('Clé de la personne détruite : lecture impossible.');
    }
}
