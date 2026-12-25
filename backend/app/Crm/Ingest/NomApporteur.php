<?php

namespace App\Crm\Ingest;

use App\Crm\ProvenanceTiers\ProvenanceTiers;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * MC-06, MC-07 — « Transmis par », réservé au rôle owner, jamais copié ni journalisé.
 *
 * Le CRM ne garde AUCUN nom d'apporteur (ADR V2-18 : référence, type, statut et dates de contrat seulement). Le nom n'est donc connu nulle part
 * ici, et l'écran dit « Apporteur inconnu » plutôt que la référence technique, qui ne dit rien à personne. Le jour où un nom sera reçu (décision et
 * migration à part), il se lira ICI, dans l'espace du réseau, au moment de l'affichage.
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
