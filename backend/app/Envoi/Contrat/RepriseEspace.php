<?php

namespace App\Envoi\Contrat;

/**
 * Reprise d'UN espace (celui du contexte) avec constat, à côté de `ServeurEnvoi::reprise()` dont le contrat ne rend rien.
 * Ne lève pas pour un serveur en échec : l'échec est un état du compte rendu. Un autre espace n'est jamais lu ni touché.
 */
interface RepriseEspace
{
    /**
     * Ne lève que les pauses antérieures à `$repere`, numéro du journal retenu au DÉBUT de la demande : une pause posée depuis gagne.
     *
     * @return list<EtatReprise> vide : rien n'était en pause pour cet espace
     */
    public function reprendreEspace(int $repere): array;

    /**
     * Remet en pause le serveur et le registre de cet espace SEUL (« Tout arrêter » armé pendant la reprise), et rend l'état constaté.
     *
     * @return list<EtatReprise>
     */
    public function repauserEspace(): array;
}
