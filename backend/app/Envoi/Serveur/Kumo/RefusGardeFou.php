<?php

namespace App\Envoi\Serveur\Kumo;

use RuntimeException;

/**
 * Refus d'un garde-fou LOCAL du serveur d'envoi (ENV-L1B : plafond, domaine, lien, limites absentes) : rien n'est parti,
 * et ni le message ni le contact ne sont en cause (S8 : on attend, on n'écarte jamais).
 */
final class RefusGardeFou extends RuntimeException
{
    /** Freinage à la minute, sans pause : le seul motif qui se lève seul en quelques instants. */
    public const DEBIT = 'debit';

    public const MOTIFS = ['from_interdit', 'lien_interdit', 'plafond', 'pause_abus', self::DEBIT, 'limites_indisponibles'];

    /** @param  ?int  $reessayerDansSecondes  `Retry-After` du serveur, brut ; null s'il est absent ou illisible */
    public function __construct(public readonly string $motif, public readonly ?int $reessayerDansSecondes = null)
    {
        parent::__construct('injection refusée par un garde-fou du serveur d’envoi (' . $motif . ')');
    }
}
