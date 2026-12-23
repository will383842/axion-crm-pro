<?php

namespace App\Envoi\Campagnes;

/**
 * V2-36 — un lot d'apporteurs retenus et ses compteurs. Invariant : `membres = retenus + somme(SelectionApporteurs::MOTIFS)`.
 */
final class LotApporteurs
{
    /**
     * @param  list<DestinataireReseau>  $destinataires
     * @param  array<string, int>  $compteurs
     */
    public function __construct(
        public readonly array $destinataires,
        public readonly array $compteurs,
        public readonly ?string $curseurSuivant, // null = fin
    ) {}
}
