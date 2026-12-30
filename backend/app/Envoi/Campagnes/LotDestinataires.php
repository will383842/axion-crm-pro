<?php

namespace App\Envoi\Campagnes;

/**
 * X1-L2 — un lot de destinataires et ses compteurs (nombres seulement : le lot L4 les écrira dans une colonne numérique).
 * Invariant : `membres = retenus + somme(SelectionDestinataires::MOTIFS)`.
 */
final class LotDestinataires
{
    /**
     * @param  list<Destinataire>  $destinataires
     * @param  array<string, int>  $compteurs
     * @param  list<int>  $effetsExclusions  personnes écartées par chaque élément de « Exclure aussi », dans l'ordre saisi (une personne peut l'être par plusieurs)
     * @param  array<int, list<int>>  $entreprisesTouchees  entreprise => rangs des éléments qui y écartent une adresse ; elle peut rester contactée par une autre
     * @param  array<string, list<int>>  $entreprisesDoublons  empreinte d'un destinataire retenu => autres entreprises du lot qui portent cette même adresse
     * @param  list<array{string, int|null, int|null}>  $ecartes  une ligne par membre écarté : [motif, entreprise, contact], pour les exemples de l'aperçu
     */
    public function __construct(
        public readonly array $destinataires,
        public readonly array $compteurs,
        public readonly ?int $curseurSuivant,   // null = fin de la cible
        public readonly array $effetsExclusions = [],
        public readonly array $entreprisesTouchees = [],
        public readonly array $entreprisesDoublons = [],
        public readonly array $ecartes = [],
    ) {}
}
