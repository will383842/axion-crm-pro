<?php

namespace App\Envoi\Serveur\Kumo;

use RuntimeException;

/**
 * Refus d'un garde-fou LOCAL du serveur d'envoi (ENV-L1B : plafond, domaine, lien, limites absentes) : rien n'est parti,
 * et ni le message ni le contact ne sont en cause (S8 : on attend, on n'écarte jamais).
 */
final class RefusGardeFou extends RuntimeException
{
    public const MOTIFS = ['from_interdit', 'lien_interdit', 'plafond', 'pause_abus', 'debit', 'limites_indisponibles'];

    public function __construct(public readonly string $motif)
    {
        parent::__construct('injection refusée par un garde-fou du serveur d’envoi (' . $motif . ')');
    }
}
