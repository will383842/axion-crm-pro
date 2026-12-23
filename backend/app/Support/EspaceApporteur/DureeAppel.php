<?php

namespace App\Support\EspaceApporteur;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use WeakMap;

/**
 * V4-03 — durée d'un appel ENTIER. `delai-sql:3` coupe chaque requête SQL, pas leur somme : passé
 * `crm.espace_apporteur.duree_max_ms`, la requête SQL suivante n'est pas lancée et l'appel échoue (l'appelant répond 503).
 */
final class DureeAppel
{
    private static ?int $fin = null;

    /** @var WeakMap<Connection, true>|null connexions déjà surveillées */
    private static ?WeakMap $surveillees = null;

    /**
     * @template T
     *
     * @param  Closure(): T  $geste
     * @return T
     */
    public static function borner(Closure $geste): mixed
    {
        $connexion = DB::connection();
        self::$surveillees ??= new WeakMap;
        if (! isset(self::$surveillees[$connexion])) {
            $connexion->beforeExecuting(self::verifier(...));
            self::$surveillees[$connexion] = true;
        }
        self::$fin = hrtime(true) + (int) config('crm.espace_apporteur.duree_max_ms') * 1_000_000;
        try {
            return $geste();
        } finally {
            self::$fin = null;
        }
    }

    private static function verifier(): void
    {
        if (self::$fin !== null && hrtime(true) > self::$fin) {
            self::$fin = null; // le nettoyage qui suit (contexte d'espace, journal) doit pouvoir s'exécuter
            throw new RuntimeException('Annuaire : appel trop long.');
        }
    }
}
