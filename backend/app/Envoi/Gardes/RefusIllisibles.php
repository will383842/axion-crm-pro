<?php

namespace App\Envoi\Gardes;

use RuntimeException;
use Throwable;

/** Les refus des autres fiches d'une personne n'ont pas pu être lus : rien n'est parti, et tant que la panne dure rien ne partira ; sauf si l'erreur est propre à une inscription : elle seule est retenue. Sans le message d'origine, qui peut citer des numéros. */
final class RefusIllisibles extends RuntimeException
{
    public function __construct(Throwable $cause, public readonly bool $propreAUneInscription = false)
    {
        parent::__construct('Refus des autres fiches illisibles : envoi retenu.', 0, $cause);
    }
}
