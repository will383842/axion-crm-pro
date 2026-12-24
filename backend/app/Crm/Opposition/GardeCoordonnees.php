<?php

namespace App\Crm\Opposition;

use App\Crm\Collecte\NumeroOppose;
use App\Exceptions\OppositionsIllisibles;
use Closure;
use Throwable;

/**
 * « A-t-on le droit de chercher et d'écrire ces coordonnées ? » pour la cascade d'enrichissement et les retours des robots Node.
 * LECTURE SEULE, sans règle nouvelle : `StatutOpposition` (organisation, adresse) et `NumeroOppose` (numéro), un appel par lot,
 * dans l'espace donné. Registre illisible : `OppositionsIllisibles`, jamais « non opposé ».
 */
final class GardeCoordonnees
{
    /**
     * @param  array<int|string, string>  $sirens  clé libre → SIREN
     * @return array<int|string, true> clés des organisations opposées par leur SIREN
     */
    public static function organisationsOpposees(string $espace, array $sirens): array
    {
        return self::opposees($espace, array_map(static fn (string $s): array => ['email' => null, 'siren' => $s], $sirens));
    }

    /** La fiche est-elle opposée, par son SIREN ou par l'adresse qu'elle porte déjà ? */
    public static function ficheOpposee(string $espace, ?string $siren, ?string $adresseConnue): bool
    {
        return self::opposees($espace, [['email' => $adresseConnue, 'siren' => $siren]]) !== [];
    }

    /**
     * Ce qu'on peut écrire, relu MAINTENANT : à appeler juste avant l'écriture. Fiche opposée = plus rien.
     *
     * @param  array<int, string>  $adresses
     * @param  array<int, string>  $numeros
     * @return array{opposee: bool, adresses: list<string>, numeros: list<string>}
     */
    public static function filtrer(string $espace, array $adresses, array $numeros, ?string $siren, ?string $adresseConnue): array
    {
        $lignes = ['fiche' => ['email' => $adresseConnue, 'siren' => $siren]];
        foreach ($adresses as $i => $adresse) {
            $lignes[$i] = ['email' => $adresse, 'siren' => null];
        }
        $opposees = self::opposees($espace, $lignes);
        if (isset($opposees['fiche'])) {
            return ['opposee' => true, 'adresses' => [], 'numeros' => []];
        }
        $refuses = self::lire(static fn (): array => NumeroOppose::lesquels($espace, array_values($numeros)));

        return ['opposee' => false, 'adresses' => array_values(array_diff_key($adresses, $opposees)), 'numeros' => array_values(array_diff($numeros, $refuses))];
    }

    /**
     * @param  array<int|string, array{email: ?string, siren: ?string}>  $lignes
     * @return array<int|string, true>
     */
    private static function opposees(string $espace, array $lignes): array
    {
        $statuts = self::lire(static fn (): array => (new StatutOpposition)->pourLignes($espace, $lignes));

        return array_map(static fn (array $s): bool => true, array_filter($statuts, static fn (array $s): bool => $s['opposee']));
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $lecture
     * @return T
     */
    private static function lire(Closure $lecture): mixed
    {
        try {
            return SansCoordonnees::executer($lecture, 'lecture');
        } catch (Throwable $e) {
            throw new OppositionsIllisibles($e->getMessage());
        }
    }
}
