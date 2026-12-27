<?php

namespace App\Crm\Opposition;

use App\Support\WorkspaceContext;
use Closure;

/**
 * « Quels contacts de l'espace portent une de ces adresses ? » : la condition `c.email IN (…)`, même égalité `citext`, corbeille comprise, mais servie par
 * l'index même sous la sécurité par espace (fonction `contacts_portant_adresse`, migration `2026_12_27_000896`). La requête qui l'emploie relit les
 * fiches trouvées sous cette sécurité. LECTURE SEULE. Une panne, un délai dépassé ou un espace autre que celui de la connexion LÈVE une erreur :
 * jamais « personne », qui ouvrirait une garde.
 */
final class PorteursAdresse
{
    /** Condition sur l'alias `c` de `contacts` ; ses deux paramètres : {@see self::liaisons()}. */
    public const SQL = 'c.id = ANY(ARRAY(SELECT public.contacts_portant_adresse(?::uuid, ?::public.citext[])))';

    /**
     * @param  array<array-key, string>  $adresses
     * @return array{0: string, 1: string}
     */
    public static function liaisons(string $ws, array $adresses): array
    {
        return [$ws, '{' . implode(',', array_map(static fn (string $a): string => '"' . addcslashes($a, '"\\') . '"', array_values($adresses))) . '}'];
    }

    /**
     * Joue une lecture dans l'espace demandé. Contexte déjà posé (cas ordinaire) : rien de plus, l'erreur d'origine reste lisible. Absent ou autre : il est posé
     * le temps de la lecture, pour que la garde réponde au lieu d'échouer.
     *
     * @template T
     *
     * @param  Closure(): T  $lecture
     * @return T
     */
    public static function dansLEspace(string $ws, Closure $lecture): mixed
    {
        return WorkspaceContext::current() === $ws ? $lecture() : WorkspaceContext::run($ws, $lecture);
    }
}
