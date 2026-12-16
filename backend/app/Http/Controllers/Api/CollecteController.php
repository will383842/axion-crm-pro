<?php

namespace App\Http\Controllers\Api;

use App\Crm\Collecte\RegistreCollectes;
use App\Crm\Collecte\VueSystemes;
use App\Support\WorkspaceContext;
use Illuminate\Http\JsonResponse;

/**
 * V1-27 — API « Collecte » : lecture seule des systèmes du registre et de leurs passages (espace courant seulement).
 * Aucun lancement ici : le bouton « Lancer » de l'écran reste inactif tant que le lancement n'est pas sûr.
 */
class CollecteController extends ApiController
{
    public function systemes(VueSystemes $vue): JsonResponse
    {
        return response()->json($vue->systemes((string) WorkspaceContext::current()));
    }

    public function passages(VueSystemes $vue, string $cle): JsonResponse
    {
        if (! RegistreCollectes::existe($cle)) {
            return response()->json(['error' => 'systeme_inconnu', 'message' => 'Système de collecte inconnu.'], 404);
        }

        return response()->json(['data' => $vue->passages((string) WorkspaceContext::current(), $cle)]);
    }
}
