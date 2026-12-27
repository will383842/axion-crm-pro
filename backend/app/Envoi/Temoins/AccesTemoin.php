<?php

namespace App\Envoi\Temoins;

use SensitiveParameter;

/**
 * Accès d'un témoin, déchiffré EN MÉMOIRE seulement : jamais affiché, journalisé ni sérialisé. En lecture humaine
 * ({@see HotesTemoins::lectureHumaine}), le mot de passe est vide : l'adresse ne sert qu'à envoyer l'essai.
 */
final class AccesTemoin
{
    public function __construct(
        public readonly string $workspaceId,
        public readonly string $fournisseur,
        public readonly string $hote,
        public readonly string $adresse,
        #[SensitiveParameter]
        public readonly string $motDePasse,
        public readonly string $empreinteTemoin,
        /** Numéro de la ligne d'accès (`envoi_temoins_acces.id`) : la preuve de lecture porte sur CET accès. */
        public readonly int $numero = 0,
    ) {}

    /** Ne laisse rien filer dans un var_dump, un print_r ou une trace de pile. */
    public function __debugInfo(): array
    {
        return ['fournisseur' => $this->fournisseur, 'hote' => $this->hote];
    }
}
