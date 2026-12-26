<?php

namespace App\Envoi\Imap;

/**
 * Événement émis vers les arrêts de L1. `adresse` est transmise EN MÉMOIRE au
 * récepteur pour qu'il applique l'arrêt ; elle n'est jamais écrite par la relève.
 * `objet` et `extrait` (R12) : texte du message, passé en mémoire au seul maillon qui le chiffre.
 * `adresseExpediteur` : l'auteur du retour s'il diffère de l'adresse d'origine.
 */
final class RetourDetecte
{
    public function __construct(
        public readonly ClasseRetour $classe,
        public readonly string $idInjection,
        public readonly string $adresse,
        public readonly ?string $adresseExpediteur,
        public readonly string $cle,
        public readonly ?string $objet = null,
        public readonly ?string $extrait = null,
        /** Code DSN d'un rapport de remise (ex. 5.7.1) : sert aux freins par domaine (refus de politique). */
        public readonly ?string $codeDsn = null,
        /** Qui a écrit, même si ce n'est pas l'adresse d'origine : gardé avec le texte (c'est à lui qu'on répond), sans aucun effet sur les arrêts. */
        public readonly ?string $auteur = null,
        /** @var ?array{filtre: string, lien: ?string} demande de validation : le filtre reconnu et son lien, à ouvrir par une personne seulement */
        public readonly ?array $validation = null,
    ) {}
}
