<?php

namespace App\Support;

/**
 * UNE PAGE DE LISTE, CONFRONTÉE À SON TOTAL GARDÉ EN CACHE.
 *
 * Les LIGNES font foi : elles sont toujours lues (une de plus que la page, pour savoir s'il y a une suite). Le total, lui,
 * peut dater. Un vieux « 0 » faisait rendre une liste VIDE alors que les fiches existaient (`paginate()` ne lit rien quand
 * le total vaut 0), et un vieux total trop petit cachait les dernières pages. Un total contredit par les lignes devient
 * donc `null` : inconnu, à recompter, jamais faux.
 */
final class PageDeListe
{
    /** @param  int  $lues  lignes lues à partir du début de la page, `parPage + 1` au plus */
    public static function contredit(int $total, int $page, int $parPage, int $lues): bool
    {
        $debut = ($page - 1) * $parPage;
        if ($lues > $parPage) {
            return $total <= $debut + $parPage;
        }

        // Dernière page : le total est exactement connu. Page vide au-delà de la fin : on sait seulement qu'il est plus petit.
        return $lues > 0 || $page === 1 ? $total !== $debut + $lues : $total > $debut;
    }

    /**
     * @param  array{total: ?int, calcule_le: ?string, a_relire: bool}  $compte
     * @return array{total: ?int, per_page: int, current_page: int, last_page: ?int, suite: bool, calcule_le: ?string, a_relire: bool}
     */
    public static function meta(array $compte, int $page, int $parPage, int $lues): array
    {
        $total = $compte['total'] !== null && self::contredit($compte['total'], $page, $parPage, $lues) ? null : $compte['total'];

        return [
            'total' => $total,
            'per_page' => $parPage,
            'current_page' => $page,
            'last_page' => $total === null ? null : max(1, (int) ceil($total / $parPage)),
            'suite' => $lues > $parPage,
            'calcule_le' => $total === null ? null : $compte['calcule_le'],
            'a_relire' => $total === null || $compte['a_relire'],
        ];
    }
}
