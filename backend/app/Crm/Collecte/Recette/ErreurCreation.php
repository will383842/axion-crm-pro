<?php

namespace App\Crm\Collecte\Recette;

use RuntimeException;

/** V1-43c — refus de la création assistée (adresse, page, masquage, recette invalide). Jamais de donnée de page dans le message. */
final class ErreurCreation extends RuntimeException
{
    /**
     * @param  list<array{chemin: string, code: string, message: string}>  $erreurs  erreurs du validateur
     * @param  int  $coutMicro  dépense déjà faite chez Claude (à compter même si la recette est refusée)
     */
    public function __construct(public readonly string $motif, public readonly array $erreurs = [], public readonly int $coutMicro = 0)
    {
        parent::__construct('Création assistée refusée : ' . $motif);
    }
}
