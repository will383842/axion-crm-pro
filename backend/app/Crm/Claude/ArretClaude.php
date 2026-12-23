<?php

namespace App\Crm\Claude;

use RuntimeException;

/** Les appels à Claude doivent s'arrêter (V3-17). Le code est celui de sortie de la commande. */
final class ArretClaude extends RuntimeException
{
    /** Sites illisibles en série : même code que l'étape gratuite. */
    public const PANNES = 1;

    public const BUDGET = 3;

    public const API = 5;

    public const PLUS_DE_CLE = ErreurClaude::CODE_SORTIE_TOUTES_EPUISEES;

    /** @param  bool  $ficheEnCause  l'arrêt a pu être provoqué par la fiche envoyée (coupure, erreur API) : son essai reste compté */
    public function __construct(string $message, int $code, public readonly bool $ficheEnCause = false)
    {
        parent::__construct($message, $code);
    }
}
