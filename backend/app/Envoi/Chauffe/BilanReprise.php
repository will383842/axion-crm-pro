<?php

namespace App\Envoi\Chauffe;

use App\Envoi\Contrat\EtatReprise;

/** Compte rendu de `ToutArreter::reprendre()` : ce qui a été constaté, jamais ce qui était espéré. */
final class BilanReprise
{
    /** @param list<EtatReprise> $etats */
    public function __construct(
        /** « Tout arrêter » était armé pour cet espace, et vient d'être levé. */
        public readonly bool $arretLeve,
        /** Relu à la fin : armé de nouveau pendant la reprise (l'arrêt gagne). */
        public readonly bool $arretRearme,
        public readonly array $etats,
    ) {}

    public function rienAReprendre(): bool
    {
        return ! $this->arretLeve && ! $this->arretRearme && $this->etats === [];
    }

    /** @return list<EtatReprise> éléments en pause ou d'état inconnu */
    public function nonRepris(): array
    {
        return array_values(array_filter($this->etats, static fn (EtatReprise $e): bool => $e->bloque()));
    }

    public function complete(): bool
    {
        return ! $this->arretRearme && $this->nonRepris() === [];
    }
}
