<?php

namespace App\Envoi\Contrat;

/**
 * Reprise d'UN espace (celui du contexte) avec constat, à côté de `ServeurEnvoi::reprise()` dont le contrat ne rend rien.
 * Ne lève pas pour un serveur en échec : l'échec est un état du compte rendu. Un autre espace n'est jamais lu ni touché.
 */
interface RepriseEspace
{
    /** @return list<EtatReprise> vide : rien n'était en pause pour cet espace */
    public function reprendreEspace(): array;
}
