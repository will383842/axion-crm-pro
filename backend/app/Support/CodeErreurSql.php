<?php

namespace App\Support;

use App\Exceptions\DelaiRequeteDepassee;
use App\Exceptions\ErreurDeLaBase;
use App\Exceptions\ErreurDuSignalement;
use App\Exceptions\OppositionsIllisibles;
use Illuminate\Database\DeadlockException;
use PDOException;
use Throwable;

/** Le code (SQLSTATE) d'une erreur de la base, même rendue par une exception qui tait son message. Null : la base n'y est pour rien. */
final class CodeErreurSql
{
    /** « Transaction déjà annulée » : la conséquence d'une première erreur, jamais la cause. */
    private const TRANSACTION_ANNULEE = '25P02';

    public static function de(Throwable $e): ?string
    {
        $code = null;
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            /** @var mixed $brut */
            $brut = $cause->getCode(); // une exception peut y mettre n'importe quoi, même un tableau
            $lu = match (true) {
                $cause instanceof ErreurDeLaBase, $cause instanceof OppositionsIllisibles, $cause instanceof ErreurDuSignalement => $cause->sqlstate,
                $cause instanceof DelaiRequeteDepassee => DelaiRequeteSql::SQLSTATE_ANNULEE,
                $cause instanceof DeadlockException => '40P01', // Laravel y perd le code ; la cause, plus loin, le redonne
                $cause instanceof PDOException && is_scalar($brut) => (string) $brut,
                default => null,
            };
            if ($lu !== null && preg_match('/^[0-9A-Z]{5}$/', $lu) === 1 && ($code === null || $lu !== self::TRANSACTION_ANNULEE)) {
                $code = $lu;
            }
        }

        return $code;
    }
}
