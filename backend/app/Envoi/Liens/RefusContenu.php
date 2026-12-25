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
     * @param  bool  $attente  vrai : rien à corriger dans le message (hôte suspendu, muet ou pas encore contrôlé), on réessaie bientôt
     * @param  list<string>  $hotesAVerifier  hôtes à inscrire à la surveillance, HORS de la transaction que ce refus défait
     * @param  list<string>  $hotesEnPanne  hôtes que la surveillance aurait déjà dû contrôler : les envois attendent à cause d'elle
     * @param  array<string, string>  $hotesSansPassage  repère => hôte : hôtes anciens que la surveillance, peut-être tout juste allumée, n'a pas encore visités
     * @param  list<string>  $hotesInjoignables  hôtes muets (constat de la sonde) qui retiennent CE message
     */
    public function __construct(
        array $motifs,
        public readonly bool $attente = false,
        public readonly array $hotesAVerifier = [],
        public readonly array $hotesEnPanne = [],
        public readonly array $hotesSansPassage = [],
        public readonly array $hotesInjoignables = [],
    ) {
        parent::__construct($motifs);
    }
}
