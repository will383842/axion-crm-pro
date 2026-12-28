<?php

namespace App\Crm\Ingest;

use App\Crm\ProvenanceTiers\ProvenanceTiers;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * MC-06, MC-07 — « Transmis par », réservé au rôle owner, jamais copié ni journalisé.
 *
 * L'écran dit « Apporteur inconnu » plutôt que la référence technique, qui ne dit rien à personne. Depuis l'ADR V2-61, l'écran « Apporteurs » connaît le nom ;
 * le montrer ICI (qui a transmis ce contact) est une autre décision, pas prise.
 */
final class NomApporteur
{
    public const INCONNU = 'Apporteur inconnu';

    /** @throws AuthorizationException tout autre rôle que owner */
    public function pour(User $lecteur): string
    {
        if (! ProvenanceTiers::lisiblePar($lecteur)) {
            throw new AuthorizationException('Lecture réservée au rôle owner.');
        }

        return self::INCONNU;
    }
}
