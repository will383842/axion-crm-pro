<?php

namespace App\Envoi\Pool;

/**
 * Un couple (domaine, IP) candidat au tour. `etat` : actif|pause|retire (même vocabulaire que envoi_pool_membres).
 * Plafonds et compteurs du jour : par domaine et par IP ; un plafond NULL = « non défini » => couple non éligible
 * (pas de marge connue, donc aucune marge supposée).
 */
final class CoupleEnvoi
{
    public function __construct(
        public readonly string $domaine,
        public readonly string $ipId,
        public readonly string $etat = 'actif',
        public readonly ?int $plafondDomaine = null,
        public readonly ?int $plafondIp = null,
        public readonly int $envoyesDomaine = 0,
        public readonly int $envoyesIp = 0,
    ) {}

    /** Marge restante du jour = la plus petite des deux marges (domaine, IP) ; 0 si inconnue. */
    public function marge(): int
    {
        if ($this->plafondDomaine === null || $this->plafondIp === null) {
            return 0;
        }

        return max(0, min($this->plafondDomaine - $this->envoyesDomaine, $this->plafondIp - $this->envoyesIp));
    }

    public function dansLeTour(): bool
    {
        return $this->etat === 'actif' && $this->marge() > 0;
    }
}
