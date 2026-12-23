<?php

namespace App\Http\Controllers\Internal;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

/** V4-02 — canal « espace apporteur » : la sonde de santé et l'attrape-tout (l'annuaire : `EspaceAnnuaireController`). */
final class EspaceApporteurController
{
    public function ping(): JsonResponse
    {
        return response()->json(['ok' => true]);
    }

    /** Toute autre route du préfixe : 404 vide, comme un refus. */
    public function absente(): Response
    {
        return response('', 404);
    }
}
