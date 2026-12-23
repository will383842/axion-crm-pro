<?php

namespace App\Envoi\Liens;

use DateTimeInterface;

/** ENV-L5B — type de campagne DÉDUIT des données d'un destinataire, jamais déclaré. Le doute donne « prospection à froid » (le plus strict). */
enum TypeCampagne: string
{
    case Relance = 'relance';
    case Clients = 'clients';
    case ContenuDemande = 'contenu_demande';
    case ProspectionFroid = 'prospection_froid';

    /**
     * @param  bool  $aRepondu  réponse HUMAINE reçue de cette adresse (les réponses automatiques ne créent pas l'événement)
     * @param  bool  $domaineReserve  le domaine d'envoi est réservé aux clients (`envoi.liens.domaines_clients`)
     * @param  ?DateTimeInterface  $preuveDemande  preuve datée d'un contenu demandé
     */
    public static function deduire(bool $aRepondu, ?string $cycle, bool $domaineReserve, ?DateTimeInterface $preuveDemande): self
    {
        return match (true) {
            $aRepondu => self::Relance,
            $cycle === 'client' && $domaineReserve => self::Clients,
            $preuveDemande !== null => self::ContenuDemande,
            default => self::ProspectionFroid,
        };
    }
}
