<?php

namespace App\Envoi\Registre;

use Illuminate\Support\Facades\DB;

/**
 * Option « exclure_deja_recus » : qui a DÉJÀ reçu (ou est en train de recevoir) CE message, d'après le registre des départs.
 * Lecture seule : le registre est en ajout seul, rien n'y est écrit ici. « abandonne » n'a rien reçu : il ne compte pas.
 * Les empreintes sont celles que le séquenceur écrit (`Sequenceur::empreinteMessage`, `EmpreinteRegistre`) : l'appelant les calcule.
 */
final class DejaRecus
{
    /**
     * À appeler sous le contexte d'espace (RLS). Lecture par paquets bornés.
     *
     * @param  list<string>  $empreintesDestinataires
     * @return array<string, true> empreinte du destinataire => true
     */
    public static function parmi(string $ws, string $empreinteMessage, array $empreintesDestinataires): array
    {
        $trouves = [];
        foreach (array_chunk(array_values(array_unique($empreintesDestinataires)), 500) as $paquet) {
            $in = implode(',', array_fill(0, count($paquet), '?'));
            $lignes = DB::select(
                "SELECT DISTINCT empreinte_destinataire FROM envoi_departs WHERE workspace_id = ? AND empreinte_message = ? AND issue <> 'abandonne' AND empreinte_destinataire IN ({$in})",
                [$ws, $empreinteMessage, ...$paquet],
            );
            foreach ($lignes as $l) {
                $trouves[(string) $l->empreinte_destinataire] = true;
            }
        }

        return $trouves;
    }
}
