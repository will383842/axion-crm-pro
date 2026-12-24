<?php

namespace App\Crm\Medias;

use PDOException;
use RuntimeException;
use Throwable;

/** Les oppositions n'ont pas pu être lues : on n'écrit rien. Le message d'une erreur SQL, qui porte les valeurs liées, n'est jamais répété. */
final class OppositionsIllisibles extends RuntimeException
{
    public static function depuis(Throwable $e): self
    {
        return new self('Oppositions illisibles (' . ($e instanceof PDOException ? class_basename($e) : $e->getMessage()) . ') : arrêt, rien n’est écrit sans ce contrôle.');
    }
}
