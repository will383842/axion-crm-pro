<?php

namespace App\Http\Controllers\Internal;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

/** V4-02 — canal « espace apporteur » : la seule sonde de santé (l'annuaire est V4-03). */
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
