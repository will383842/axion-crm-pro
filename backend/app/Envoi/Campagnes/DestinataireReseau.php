<?php

namespace App\Envoi\Campagnes;

/**
 * V2-36 — un apporteur au contrat retenu pour la lettre du réseau (flux « reseau »). AUCUNE adresse en sortie :
 * l'identifiant de l'apporteur et l'empreinte de son adresse seulement.
 */
final class DestinataireReseau
{
    public function __construct(
        public readonly string $population,   // toujours 'reseau'
        public readonly string $apporteurId,  // UUID de reseau_apporteurs
        public readonly string $empreinte,    // 64 caractères hexadécimaux
    ) {}
}
