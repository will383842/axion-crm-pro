<?php

namespace App\Services\Audiences;

/**
 * Le segment est vidé, sans date, et la file n'a pas pris le calcul. Son message est écrit pour la personne ; la cause est dans `previous`.
 */
final class CalculNonLance extends \RuntimeException
{
    public const MESSAGE = 'Le calcul n’a pas pu démarrer : la file des calculs ne répond pas. Le segment est vide pour l’instant, et aucune campagne ne l’utilisera tant qu’il n’est pas recalculé. Réessayez dans quelques minutes avec « Mettre à jour ».';

    public function __construct(\Throwable $cause)
    {
        parent::__construct(self::MESSAGE, 0, $cause);
    }
}
