<?php

namespace App\Envoi\Serveur\Contrat;

/** Événement reçu avec son rang `seq` (par source) : permet de voir un trou. Jamais d'ouverture. */
final class EvenementSuivi
{
    public function __construct(
        public readonly string $id,
        public readonly int $seq,
        public readonly string $type,
        public readonly string $idInjection,
        /** K7 : rebond dur en observation : compté dans les freins, mise à l'écart en attente d'une validation humaine. */
        public readonly bool $observation = false,
    ) {}
}
