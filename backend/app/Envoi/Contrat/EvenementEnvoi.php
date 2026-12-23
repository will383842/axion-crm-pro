<?php

namespace App\Envoi\Contrat;

/** Événement de retour (livré, rebond, plainte…). Jamais d'ouverture. */
final class EvenementEnvoi
{
    public function __construct(
        public readonly string $id,
        public readonly string $type,
        public readonly string $idInjection,
        public readonly string $adresse,
        /** K7 : rebond en mode observation (50 premiers par espace) : non compté par `CompteurRetours`. Le tirage du serveur ne le pose pas : ses rebonds comptent dès le premier (K7-D3). */
        public readonly bool $observation = false,
    ) {}
}
