<?php

namespace App\Envoi\Contrat;

/** Adaptateur dont la reprise ne lève que les pauses antérieures à un repère du journal. */
interface RepriseDatee
{
    /** Lève une exception si l'état repris n'est pas prouvé, ou si une pause a été posée depuis `$repere` (elle est alors confirmée au serveur). */
    public function reprendreDepuis(int $repere): void;
}
