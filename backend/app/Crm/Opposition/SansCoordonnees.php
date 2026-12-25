<?php

namespace App\Crm\Opposition;

use App\Exceptions\DelaiRequeteDepassee;
use App\Exceptions\ErreurDeLaBase;
use App\Support\CodeErreurSql;
use App\Support\DelaiRequeteSql;
use Closure;
use PDOException;

/**
 * Une erreur de la base cite ses valeurs liées : un numéro, une adresse ou leur empreinte partiraient au journal et chez Sentry.
 * Elle devient une erreur à message fixe, SANS exception précédente.
 */
final class SansCoordonnees
{
    /**
     * @template T
     *
     * @param  Closure(): T  $travail
     * @param  string  $geste  pour le journal, sans aucune valeur
     * @param  ?string  $delai  texte rendu à l'écran si le délai est dépassé
     * @return T
     */
    public static function executer(Closure $travail, string $geste, ?string $delai = null): mixed
    {
        try {
            return $travail();
        } catch (PDOException $e) {
            // Le code SQL est gardé : seul lui aide à comprendre, et il ne cite rien.
            throw DelaiRequeteSql::estDepassement($e) ? new DelaiRequeteDepassee($delai) : new ErreurDeLaBase("Oppositions : {$geste} impossible, erreur de la base (" . $e->getCode() . ').', CodeErreurSql::de($e));
        }
    }
}
