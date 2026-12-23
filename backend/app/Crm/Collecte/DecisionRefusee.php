<?php

namespace App\Crm\Collecte;

use RuntimeException;

/** Une décision sur une proposition n'a pas été appliquée : le message est montré tel quel à l'écran, `getCode()` = statut HTTP. */
final class DecisionRefusee extends RuntimeException
{
    public function __construct(string $message, int $statut = 409)
    {
        parent::__construct($message, $statut);
    }
}
