<?php

namespace App\Envoi\Gardes;

use DateTimeInterface;

/**
 * Ce que la porte `EnvoiAutorise` doit savoir d'UN envoi envisagé.
 * Aucune donnée n'est lue ailleurs que dans les tables d'envoi : l'appelant
 * fournit les faits qu'il a déjà (fiche, occurrences de l'adresse).
 */
final class DemandeEnvoi
{
    public const FLUX_RESEAU = 'reseau';

    /**
     * V2-36d : flux admis par la porte. « reseau » (apporteurs au contrat) a trois règles propres, et elles seules : domaine
     * « reseau » exigé, adresse grand public admise, article 14 sans objet (relation contractuelle).
     *
     * @var list<string>
     */
    public const FLUX = ['prospection', self::FLUX_RESEAU];

    /**
     * @param  list<array<string, mixed>>  $occurrences  voir `EligibiliteAdresse::motif`
     */
    public function __construct(
        public readonly string $workspaceId,
        public readonly string $email,
        public readonly array $occurrences,
        public readonly ?string $paysOrganisation,
        public readonly ?string $siren,
        public readonly string $domaineExpediteur,
        public readonly ?string $entiteLegaleExpeditrice,
        public readonly ?DateTimeInterface $donneesCollecteesLe,
        public readonly ?DateTimeInterface $premiereInfoLe,
        public readonly ?string $segment = null,
        public readonly bool $premierContact = true,
        public readonly bool $nonInformes = false,
        public readonly bool $repliGenerique = false, // L5a : repli sur l'adresse générale (un `risque/generique` récent n'est admis que pour lui)
        public readonly string $flux = 'prospection', // V2-36d : voir `FLUX`
        public readonly bool $information = false, // message d'information seul (`MessageInformation`) : lève le SEUL retard d'information (art. 14)
    ) {}
}
