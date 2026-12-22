<?php

namespace App\Http\Controllers\Api\Crm;

use App\Crm\Console\ConsoleAccess;
use App\Crm\Fiche\CanauxContact;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

/** Lot 3 F5 — canaux d'une personne et mise à l'écart (e-mail, téléphone). Jamais de levée par l'API. */
class FicheCanauxController extends ConsoleController
{
    public function index(Request $request, string $personKey, CanauxContact $canaux): JsonResponse
    {
        return response()->json($canaux->lire($this->espace($request, $personKey), $personKey));
    }

    public function ecarter(Request $request, string $personKey, string $cible, CanauxContact $canaux): JsonResponse
    {
        $ws = $this->espace($request, $personKey);
        try {
            $cree = $canaux->ecarter($ws, $personKey, $cible, (string) $this->currentUser($request)->id);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        if (! $cree) {
            return response()->json(['message' => 'Déjà mis à l’écart.', 'raison' => 'deja_oppose'], 409);
        }

        return response()->json(['cible' => $cible, 'canaux' => $canaux->lire($ws, $personKey)['canaux'], 'etat' => 'oppose'], 201);
    }

    private function espace(Request $request, string $personKey): string
    {
        if (preg_match('/^[0-9a-f]{64}$/', $personKey) !== 1) {
            abort(404);
        }
        $ws = ConsoleAccess::businessWorkspaceId($this->currentUser($request));
        if ($ws === null) {
            abort(403, 'Aucun univers accessible.');
        }

        return $ws;
    }
}
