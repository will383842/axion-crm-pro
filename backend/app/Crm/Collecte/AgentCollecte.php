<?php

namespace App\Crm\Collecte;

/**
 * V1-17 — LE robot : un seul nom, le vrai, pour toute visite d'un site tiers. Jamais un navigateur imité, jamais de rotation.
 *
 * Lu dans `config/collecte.php` (`robot`), donc réglable par l'environnement (ex. une page dédiée au robot). Une valeur vide,
 * mal formée ou empruntée à un navigateur est ignorée au profit de la valeur par défaut. Les workers lisent les mêmes variables
 * (`workers/src/config/agent.ts`).
 */
final class AgentCollecte
{
    public const NOM = 'AxionCRM';

    public const VERSION = '1.0';

    public const URL = 'https://axion-ia.com';

    public const CONTACT = 'contact@axion-ia.com';

    private const NOMS_EMPRUNTES = '/mozilla|chrome|safari|firefox|edge|opera|google|bing/i';

    /** « AxionCRM/1.0 (+https://… ; contact) » : la valeur de l'en-tête User-Agent. */
    public static function userAgent(): string
    {
        return sprintf(
            '%s/%s (+%s; %s)',
            self::nom(),
            self::valeur('version', '/^\d[\d.]*$/D', self::VERSION),
            self::valeur('url', '#^https://[^\s;()]+$#D', self::URL),
            self::valeur('contact', '/^[^\s;()@]+@[^\s;()@]+$/D', self::CONTACT),
        );
    }

    /** Le même nom, en minuscules : cherché dans les groupes `User-agent` de robots.txt. */
    public static function jetonRobots(): string
    {
        return strtolower(self::nom());
    }

    private static function nom(): string
    {
        $nom = self::valeur('nom', '/^[a-z][a-z0-9_-]*$/iD', self::NOM);

        return preg_match(self::NOMS_EMPRUNTES, $nom) === 1 ? self::NOM : $nom;
    }

    private static function valeur(string $cle, string $forme, string $defaut): string
    {
        $v = config('collecte.robot.' . $cle);

        return is_string($v) && preg_match($forme, $v) === 1 ? $v : $defaut;
    }
}
