<?php

namespace App\Envoi\Campagnes;

/**
 * X1-L2 — un destinataire retenu par la sélection. AUCUNE adresse e-mail en sortie : seule l'empreinte
 * (`ListeSuppression::empreinte` de l'adresse brute du contact) permet de recouper sans exposer l'adresse.
 */
final class Destinataire
{
    /** @param list<self> $remplacants  collègues à qui écrire, dans l'ordre, si l'adresse de cette personne ne peut pas servir ({@see PremierJoignable}) */
    public function __construct(
        public readonly string $population,   // toujours 'entreprises' dans ce lot
        public readonly ?int $contactId,   // null : adresse générale de la fiche, sans contact
        public readonly int $entrepriseId,
        public readonly ?int $personneId,     // toujours null dans ce lot
        public readonly string $empreinte,    // 64 caractères hexadécimaux
        public readonly bool $repliGenerique = false, // L3 : adresse générale choisie en dernier recours (un seul message, aucune relance)
        public readonly array $remplacants = [],
        public readonly ?\DateTimeImmutable $informerAvant = null, // jamais informée : partie à cet instant ou après, elle attendra (`EnvoiAutorise::informerAvant`)
    ) {}

    /** Clé propre à ce destinataire : son contact, sinon son entreprise. */
    public function cle(): int|string
    {
        return $this->contactId ?? 'e' . $this->entrepriseId;
    }
}
