<?php

namespace App\Envoi\Chauffe;

use App\Envoi\PasserelleLocale;

/**
 * ENV-COURBE — palier maximal de chauffe, LU d'un réglage posé par le propriétaire (config `envoi.chauffe_plafond_*`,
 * variables d'environnement ENVOI_CHAUFFE_PLAFOND_DOMAINE_JOUR / _IP_JOUR). Défaut : 300 = comportement actuel, inchangé.
 * Valeur absente, illisible ou hors bornes : ramenée dans [300, borne haute] ; jamais en dessous de 300, jamais au-delà
 * de 500 (domaine) ou 2500 (IP). Ce réglage ne relève PAS le plafond dur de la passerelle (PasserelleLocale::PLAFOND_MAX),
 * qui reste une décision séparée du propriétaire. Valeurs hautes = HYPOTHÈSES à confirmer au banc.
 */
final class PlafondsChauffe
{
    public const DOMAINE_MAX = 500;

    public const IP_MAX = 2500;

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
