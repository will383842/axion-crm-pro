<?php

namespace App\Envoi\Pool;

/**
 * ENV-POOL-B — choix du couple (domaine, IP) qui a le plus de marge.
 *  - un couple en pause (ou retiré, ou sans marge) est sorti du tour ;
 *  - l'expéditeur est FIGÉ pour toute la conversation : si un triplet existe déjà pour l'inscription, il est rendu tel quel,
 *    même si son couple est ensuite passé en pause (la conversation ne change jamais d'expéditeur) ;
 *  - égalité de marge : ordre stable (domaine puis IP), donc résultat reproductible.
 * Pur : ni base, ni réseau, ni envoi.
 */
final class ChoixCouple
{
    /** @param list<CoupleEnvoi> $candidats */
    public static function choisir(array $candidats): ?CoupleEnvoi
    {
        $tour = array_values(array_filter($candidats, static fn (CoupleEnvoi $c): bool => $c->dansLeTour()));
        if ($tour === []) {
            return null;
        }
        usort($tour, static fn (CoupleEnvoi $a, CoupleEnvoi $b): int => [$b->marge(), $a->domaine, $a->ipId] <=> [$a->marge(), $b->domaine, $b->ipId]);

        return $tour[0];
    }

    /**
     * @param  array{domaine: string, ip_id: string}|null  $affectationExistante  triplet déjà fixé pour l'inscription
     * @param  list<CoupleEnvoi>  $candidats
     * @return array{domaine: string, ip_id: string}|null
     */
    public static function expediteur(?array $affectationExistante, array $candidats): ?array
    {
        if ($affectationExistante !== null) {
            return $affectationExistante;
        }
        $c = self::choisir($candidats);

        return $c === null ? null : ['domaine' => $c->domaine, 'ip_id' => $c->ipId];
    }
}
