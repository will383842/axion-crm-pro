<?php

namespace App\Crm\Collecte;

use RuntimeException;

/** Une décision sur une proposition n'a pas été appliquée : le message est montré tel quel à l'écran, `getCode()` = statut HTTP. */
final class DecisionRefusee extends RuntimeException
{
    /** SQLSTATE d'un interblocage : la base a annulé CE geste au profit de l'autre, rien n'est écrit. */
    public const INTERBLOCAGE = '40P01';

    public const GESTE_CONCURRENT = 'Un autre geste vient de passer sur cette fiche : rien n\'a été changé ici. Relisez-la, puis recommencez.';

    public function __construct(string $message, int $statut = 409)
    {
        parent::__construct($message, $statut);
    }
}
