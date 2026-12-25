<?php

namespace App\Crm\SuiviBoites;

use SensitiveParameter;

/** Une boîte prête à être lue, mot de passe déchiffré EN MÉMOIRE seulement : jamais affiché, journalisé, sérialisé ni mis en file. */
final class AccesSuivi
{
    public function __construct(
        public readonly string $ws,
        public readonly string $userId,
        public readonly string $boiteId,
        public readonly string $accesId,
        public readonly string $fournisseur,
        public readonly string $hote,
        public readonly string $adresse,
        public readonly bool $avecTexte,
        public readonly \DateTimeImmutable $lireDepuis,
        #[SensitiveParameter]
        public readonly string $motDePasse,
    ) {}

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return ['boite' => $this->boiteId, 'fournisseur' => $this->fournisseur];
    }

    /** @return array<string, mixed> */
    public function __serialize(): array
    {
        throw new \LogicException('Un accès de boîte ne se sérialise pas.');
    }
}
