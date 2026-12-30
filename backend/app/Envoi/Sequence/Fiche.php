<?php

namespace App\Envoi\Sequence;

use DateTimeImmutable;

/** Ce que la base dit d'une fiche au moment d'envoyer (lu en base, jamais fourni par l'appelant). */
final class Fiche
{
    /**
     * @param  list<array<string, mixed>>  $occurrences  une entrée par fiche portant la MÊME adresse (voir `EligibiliteAdresse::motif`)
     */
    public function __construct(
        public readonly ?int $contactId,   // null : l'adresse générale de l'entreprise, sans personne
        public readonly int $entrepriseId,
        public readonly string $email,
        public readonly ?string $pays,
        public readonly ?string $siren,
        public readonly ?string $segment,
        public readonly ?DateTimeImmutable $collecteeLe,
        public readonly ?DateTimeImmutable $premiereInfoLe,
        public readonly array $occurrences,
        /** Motif d'exclusion indépendant de la porte (personne de la presse, client de la console), ou null. */
        public readonly ?string $exclusion = null,
        /** Sans personne seulement : d'où vient l'adresse, tel que le message le dira. */
        public readonly ?string $sourceAdresse = null,
    ) {}
}
