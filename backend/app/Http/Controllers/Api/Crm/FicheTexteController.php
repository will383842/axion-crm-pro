<?php

namespace App\Http\Controllers\Api\Crm;

use App\Crm\Console\ConsoleAccess;
use App\Crm\Fiche\LectureTexte;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Lot 3 F4 — lecture d'un texte (réponse, appel, note) d'une personne : journalisée, fermée en cas d'échec du journal. */
class FicheTexteController extends ConsoleController
{
    public function reponse(Request $request, string $personKey, int $id, LectureTexte $lecture): JsonResponse
    {
        return $this->lire($request, $personKey, 'reponse', $id, $lecture);
    }

    public function activite(Request $request, string $personKey, string $genre, int $id, LectureTexte $lecture): JsonResponse
    {
        return $this->lire($request, $personKey, $genre, $id, $lecture);
    }

    private function lire(Request $request, string $personKey, string $genre, int $id, LectureTexte $lecture): JsonResponse
    {
        if (preg_match('/^[0-9a-f]{64}$/', $personKey) !== 1) {
            abort(404);
        }
        $user = $this->currentUser($request);
        $espaces = [];
        $business = ConsoleAccess::businessWorkspaceId($user);
        if ($business !== null) {
            $espaces[] = $business;
        }
        $vivier = ConsoleAccess::vivierWorkspaceId();
        if ($vivier !== null && ConsoleAccess::isMemberOf($user, $vivier)) {
            $espaces[] = $vivier;
        }
        if ($espaces === []) {
            abort(403, 'Aucun univers accessible.');
        }
        $r = $lecture->lire($espaces, (string) $user->id, (string) $request->ip(), $personKey, $genre, $id);
        if (isset($r['corps'])) {
            return response()->json($r['corps']);
        }

        return response()->json(['message' => 'Texte indisponible.', 'raison' => $r['raison'] ?? 'introuvable'], $r['statut']);
    }
}
