<?php

namespace App\Envoi\Serveur;

use RuntimeException;

/**
 * La passerelle ne peut plus servir la suite sans trou (410 `rejeu_hors_fenetre`, 500 `sequence_incoherente`) : des
 * retours (rebonds) sont perdus. L'appelant alerte, ARRÊTE LES ENVOIS de l'espace, puis bloque le tirage.
 */
final class SequenceServeurPerdue extends RuntimeException
{
    /** @param ?int $curseurMinimal premier curseur encore servi (410 seulement) */
    public function __construct(public readonly string $motif, public readonly ?int $curseurMinimal = null)
    {
        parent::__construct('séquence du serveur d’envoi perdue : ' . $motif . '.');
    }
}
