<?php

namespace App\Envoi\Infrastructure;

use App\Envoi\Sante\EmetteurAlerteSocle;
use InvalidArgumentException;

/**
 * Refus d'un domaine d'envoi lié à l'expéditeur de l'application (`mail.from.address`) : le même, un parent, ou tout domaine de la
 * même organisation (sous-domaine, domaine frère), avec la règle qui bloque les alertes ({@see EmetteurAlerteSocle::domaineOrganisationnel()}).
 * Sans ce refus, les alertes de l'application partiraient d'un domaine de prospection et seraient toutes bloquées
 * (voir `EmetteurAlerteSocle`). Le message ne cite pas la saisie.
 */
final class DomaineExpediteurRefuse extends InvalidArgumentException
{
    public const MESSAGE = 'Ce domaine est celui de l’expéditeur de l’application, ou un domaine de la même famille (sous-domaine, domaine parent ou voisin). '
        . 'Il sert aux e-mails de service et aux alertes : il ne peut pas devenir un domaine d’envoi. Choisissez un autre domaine.';

    /**
     * @param  string  $nom  domaine déjà normalisé ({@see NomDomaineEnvoi::normaliser()})
     *
     * @throws self
     */
    public static function verifier(string $nom): void
    {
        $adresse = mb_strtolower(trim((string) config('mail.from.address', '')));
        $domaine = trim(substr(strrchr($adresse, '@') ?: '', 1), '.');
        if ($domaine !== '' && preg_match('/[^\x00-\x7F]/', $domaine) === 1) {
            $domaine = (string) idn_to_ascii($domaine, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
        }
        if ($domaine !== '' && (EmetteurAlerteSocle::domaineOrganisationnel($nom) === EmetteurAlerteSocle::domaineOrganisationnel($domaine) || str_ends_with($domaine, '.' . $nom))) {
            throw new self(self::MESSAGE);
        }
    }
}
