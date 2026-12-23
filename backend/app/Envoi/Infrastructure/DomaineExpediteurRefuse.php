<?php

namespace App\Envoi\Infrastructure;

use InvalidArgumentException;

/**
 * Refus d'un domaine d'envoi lié à l'expéditeur de l'application (`mail.from.address`) : le même, un sous-domaine ou un parent.
 * Sans ce refus, les alertes de l'application partiraient d'un domaine de prospection et seraient toutes bloquées
 * (voir `EmetteurAlerteSocle`). Le message ne cite pas la saisie.
 */
final class DomaineExpediteurRefuse extends InvalidArgumentException
{
    public const MESSAGE = 'Ce domaine est celui de l’expéditeur de l’application, ou un de ses sous-domaines ou domaines parents. '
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
        if ($domaine !== '' && ($nom === $domaine || str_ends_with($nom, '.' . $domaine) || str_ends_with($domaine, '.' . $nom))) {
            throw new self(self::MESSAGE);
        }
    }
}
