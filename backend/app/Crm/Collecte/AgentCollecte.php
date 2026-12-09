<?php

namespace App\Crm\Collecte;

/**
 * LE robot de collecte : un seul nom, honnête, jamais un faux navigateur.
 *
 * Nom, version, URL d'information et contact viennent de `config/collecte.php`
 * (donc du `.env`) : aucun domaine réel n'est écrit dans ce fichier.
 */
final class AgentCollecte
{
    /** « Nom/1.0 (+https://url ; contact) » */
    public static function userAgent(): string
    {
        $nom = self::valeur('nom', 'RobotCollecte');
        $version = self::valeur('version', '1.0');
        $url = self::valeur('url', 'https://exemple.test/robot');
        $contact = self::valeur('contact', 'robot@exemple.test');

        return sprintf('%s/%s (+%s; %s)', $nom, $version, $url, $contact);
    }

    /** Jeton cherché dans les groupes `User-agent` de robots.txt (minuscules). */
    public static function jetonRobots(): string
    {
        return strtolower(self::valeur('nom', 'RobotCollecte'));
    }

    private static function valeur(string $cle, string $defaut): string
    {
        $v = config('collecte.agent.' . $cle);
        $v = is_string($v) ? trim(preg_replace('/[\r\n]+/', ' ', $v) ?? '') : '';

        return $v === '' ? $defaut : $v;
    }
}
