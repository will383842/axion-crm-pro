<?php

namespace App\Exceptions;

use App\Support\CodeErreurSql;
use PDOException;
use RuntimeException;
use Throwable;

/**
 * Les oppositions n'ont pas pu être lues : on ne sait pas, donc on n'écrit rien. SEULE classe pour le dire, dans la cascade comme pour les
 * médias. Type à part pour que les `catch` larges de la cascade la laissent remonter. Message sans valeur liée, jamais d'exception
 * précédente (cf. `SansCoordonnees`).
 */
final class OppositionsIllisibles extends RuntimeException
{
    /** @param  ?string  $sqlstate  code de la base, quand c'est elle qui n'a pas répondu */
    public function __construct(string $message = '', public readonly ?string $sqlstate = null)
    {
        parent::__construct($message);
    }

    /** Le message d'une erreur SQL, qui porte les valeurs liées, n'est jamais répété ; son code (SQLSTATE) est gardé. */
    public static function depuis(Throwable $e): self
    {
        return new self('Oppositions illisibles (' . ($e instanceof PDOException ? class_basename($e) : $e->getMessage()) . ') : arrêt, rien n’est écrit sans ce contrôle.', CodeErreurSql::de($e));
    }
}
