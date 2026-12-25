<?php

namespace App\Exceptions;

use App\Support\Pannes\RapportPanne;
use RuntimeException;
use Throwable;

/** Ce qu'on RANGE d'une panne à la place de l'exception (registre des tâches échouées, Horizon) : ils en écrivent le texte entier. */
final class PanneSobre extends RuntimeException
{
    private readonly string $texte;

    public function __construct(Throwable $e)
    {
        $trace = RapportPanne::trace($e);
        parent::__construct("{$trace['exception']} ({$trace['code']}), {$trace['lieu']}");
        $this->texte = $this->getMessage() . "\n" . json_encode($trace, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }

    public function __toString(): string
    {
        return $this->texte;
    }
}
