<?php

namespace App\Support;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Une panne sur une route qui manie les coordonnées d'une personne : le journal n'en garde que {@see TracePanne}. Remise au gestionnaire
 * d'exceptions, une erreur SQL y recopierait sa requête et ses valeurs.
 */
final class PanneSansCoordonnee
{
    /** @throws Throwable ce qui n'est pas une panne (droit, validation, page absente) : à rendre comme d'habitude */
    public static function repondre(Throwable $e, string $titre): JsonResponse
    {
        if (! app(ExceptionHandler::class)->shouldReport($e)) {
            throw $e;
        }
        $trace = TracePanne::de($e);
        Log::error($titre, $trace);

        return response()->json(
            ['erreur' => 'panne_interne', 'message' => 'Une panne a interrompu cette opération : rien n\'a été écrit. Réessayez.'],
            $trace['code'] === DelaiRequeteSql::SQLSTATE_ANNULEE ? 503 : 500, // comme partout : un délai SQL dépassé n'est pas une panne du serveur
        );
    }
}
