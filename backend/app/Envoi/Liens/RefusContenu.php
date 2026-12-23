<?php

namespace App\Envoi\Liens;

use App\Envoi\Message\MessageRefuse;

/**
 * ENV-L5B — le CONTENU du message (ou l'état d'un de ses liens) retient le départ. Ce n'est pas une panne : le séquenceur reporte,
 * sans compteur d'erreurs et sans jamais arrêter le contact.
 */
final class RefusContenu extends MessageRefuse
{
    /**
     * @param  list<string>  $motifs
     * @param  bool  $attente  vrai : rien à corriger dans le message (hôte suspendu ou pas encore contrôlé), on réessaie bientôt
     * @param  list<string>  $hotesAVerifier  hôtes à inscrire à la surveillance, HORS de la transaction que ce refus défait
     */
    public function __construct(array $motifs, public readonly bool $attente = false, public readonly array $hotesAVerifier = [])
    {
        parent::__construct($motifs);
    }
}
