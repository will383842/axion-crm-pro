<?php

namespace App\Crm\Sites;

use App\Crm\Referentiels\Metiers;

/**
 * L'option `--metier=<clé>` des traitements par lots : un filtre sur
 * `companies.naf_rev2` (la maille des métiers, `Metiers`) OU `companies.naf`,
 * jamais sur l'étiquette, et un curseur PROPRE au métier —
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
     * liaisons. `naf_rev2` porte le code rév. 2 d'une fiche restée au code de
     * 1993 (`74.1C` → `69.20Z`) ; `naf`, lui, sert la fiche pas encore
     * reclassée (`naf_rev2` vide) et est accepté avec et sans point
     * (`69.20Z`, `6920Z`). Pas d'index sur `naf_rev2` : le parcours reste borné
     * par le curseur sur `id`.
     *
     * @return array{0: string, 1: list<string>}
     */
    public static function sql(string $alias, ?string $cle): array
    {
        if ($cle === null) {
            return ['', []];
        }
        $rev2 = Metiers::sousClasses($cle);
        if ($rev2 === []) {
            return [' AND false', []];
        }
        $naf = [...$rev2, ...str_replace('.', '', $rev2)];
        $marques = static fn (array $codes): string => implode(', ', array_fill(0, count($codes), '?'));

        return [
            " AND ({$alias}.naf IN ({$marques($naf)}) OR {$alias}.naf_rev2 IN ({$marques($rev2)}))",
            [...$naf, ...$rev2],
        ];
    }
}
