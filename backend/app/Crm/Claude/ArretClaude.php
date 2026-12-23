<?php

namespace App\Crm\Claude;

use RuntimeException;

/** Les appels à Claude doivent s'arrêter (V3-17). Le code est celui de sortie de la commande. */
final class ArretClaude extends RuntimeException
{
    public const BUDGET = 3;

    public const API = 5;

    public const PLUS_DE_CLE = ErreurClaude::CODE_SORTIE_TOUTES_EPUISEES;
}
