<?php

namespace App\Crm\Sites;

use App\Crm\Referentiels\Metiers;

/**
 * L'option `--metier=<clé>` des traitements par lots : un filtre sur
 * `companies.naf` (jamais sur l'étiquette) et un curseur PROPRE au métier —
 * un lot filtré n'avance ni ne recule le curseur général.
 */
final class FiltreMetier
{
    public const REFUS = 'Métier inconnu (--metier attend une clé de resources/referentiels/metiers.csv, ex. experts-comptables).';

    /** Sans option (null), tout est permis ; une valeur vide ou inconnue ne l'est pas. */
    public static function valide(mixed $cle): bool
    {
        return $cle === null || (is_string($cle) && Metiers::existe($cle));
    }

    /** Suffixe de la clé du curseur : vide sans métier. */
    public static function suffixeCurseur(?string $cle): string
    {
        return $cle === null ? '' : ':metier:' . $cle;
    }

    /**
     * La condition SQL (précédée de ` AND `) sur la fiche `$alias`, et ses
     * liaisons. Le NAF est accepté avec et sans point (`69.20Z`, `6920Z`).
     *
     * @return array{0: string, 1: list<string>}
     */
    public static function sql(string $alias, ?string $cle): array
    {
        if ($cle === null) {
            return ['', []];
        }
        $codes = [];
        foreach (Metiers::sousClasses($cle) as $code) {
            $codes[] = $code;
            $codes[] = str_replace('.', '', $code);
        }
        if ($codes === []) {
            return [' AND false', []];
        }

        return [" AND {$alias}.naf IN (" . implode(', ', array_fill(0, count($codes), '?')) . ')', $codes];
    }
}
