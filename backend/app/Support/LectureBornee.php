<?php

namespace App\Support;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Une lecture FACULTATIVE, bornée dans le temps : point de reprise, `statement_timeout` court, délai d'avant rétabli. Hors délai ou en erreur,
 * rend `null` sans abîmer la transaction en cours : à l'appelant de dire « non lu ». Jamais pour une garde qui doit fermer.
 */
final class LectureBornee
{
    /**
     * @template T
     *
     * @param  \Closure(): T  $lecture  ne doit pas rendre null
     * @return T|null
     */
    public static function tenter(int $delaiMs, string $quoi, \Closure $lecture): mixed
    {
        try {
            return DB::transaction(function () use ($delaiMs, $lecture): mixed {
                $avant = DB::selectOne("SELECT current_setting('statement_timeout') AS v")->v;
                DB::select("SELECT set_config('statement_timeout', ?, true)", [$delaiMs . 'ms']);
                $resultat = $lecture();
                // En cas d'échec, le retour au point de reprise rétablit le délai ; en cas de succès, on le fait ici.
                DB::select("SELECT set_config('statement_timeout', ?, true)", [$avant]);

                return $resultat;
            });
        } catch (QueryException $e) {
            // Le code seul : le message contient les paramètres SQL.
            Log::warning('lecture bornée abandonnée', ['lecture' => $quoi, 'sqlstate' => $e->errorInfo[0] ?? '?']);

            return null;
        }
    }
}
