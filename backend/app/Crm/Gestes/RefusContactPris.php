<?php

namespace App\Crm\Gestes;

use RuntimeException;

/** Refus de {@see ContactPris} : un code court et le statut HTTP, jamais de donnée de personne. */
final class RefusContactPris extends RuntimeException
{
    public const PHRASES = [
        'introuvable' => 'Fiche introuvable.',
        'contact_hors_fiche' => 'Cette personne n’appartient pas à cette fiche.',
        'opposition' => 'Cette fiche a refusé d’être contactée.',
        'opposition_illisible' => 'Impossible de vérifier les refus pour le moment. Réessayez.',
        'mise_a_jour_en_cours' => 'Mise à jour en cours. Réessayez dans un moment.',
    ];

    public function __construct(public readonly string $raison, public readonly int $statut)
    {
        parent::__construct($raison);
    }
}
