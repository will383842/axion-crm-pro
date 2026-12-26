<?php

namespace App\Envoi\Chauffe;

use App\Envoi\PasserelleLocale;

/**
 * Réglages serveur de la chauffe haute. Le seul réglage en service est le palier maximal (`envoi.chauffe_palier_max`,
 * variable ENVOI_CHAUFFE_PALIER_MAX), lu côté serveur seulement : aucune route ni aucun écran ne le lit ou ne l'écrit.
 * Il ne relève PAS les plafonds d'envoi de la passerelle (PasserelleLocale), décisions séparées du responsable du projet.
 *
 * `domaine()` et `ip()` sont les anciens plafonds, plus aucune variable d'environnement ne les alimente et aucun code
 * applicatif ne les appelle (seuls des essais) : DOMAINE_MAX et IP_MAX bornent toujours les courbes.
 */
final class PlafondsChauffe
{
    public const DOMAINE_MAX = 500;

    public const IP_MAX = 2500;

    /** Palier maximal réglable : de 3 (défaut, comportement d'origine) à 12 (domaine à 500 par jour). */
    public const PALIER_REGLABLE_MAX = 12;

    /** Valeur absente, illisible ou hors bornes : la plus stricte, 3 (jamais ramenée à la borne haute). */
    public static function palierMax(): int
    {
        $v = config('envoi.chauffe_palier_max');
        $n = is_int($v) || (is_string($v) && preg_match('/^\d{1,2}$/D', $v) === 1) ? (int) $v : Seuils::PALIER_MAX;

        return $n >= Seuils::PALIER_MAX && $n <= self::PALIER_REGLABLE_MAX ? $n : Seuils::PALIER_MAX;
    }

    public static function domaine(): int
    {
        return self::lire('envoi.chauffe_plafond_domaine_jour', self::DOMAINE_MAX);
    }

    public static function ip(): int
    {
        return self::lire('envoi.chauffe_plafond_ip_jour', self::IP_MAX);
    }

    private static function lire(string $cle, int $borneHaute): int
    {
        $v = config($cle);
        $n = is_int($v) || (is_string($v) && preg_match('/^-?\d+$/', $v) === 1) ? (int) $v : PasserelleLocale::PLAFOND_MAX;

        return max(PasserelleLocale::PLAFOND_MAX, min($n, $borneHaute));
    }
}
