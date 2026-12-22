<?php

namespace App\Http\Controllers\Api\Crm;

use App\Crm\Console\ConsoleAccess;
use App\Crm\Fiche\ChronologieContact;
use App\Support\MasquageCoordonnees;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

/** Lot 3 F3 — `GET /persons/{personKey}/chronologie` : le fil unifié d'une personne, sans aucun texte (permission `companies.view`). */
class FicheChronologieController extends ConsoleController
{
    public function index(Request $request, string $personKey, ChronologieContact $chronologie): JsonResponse
    {
        if (preg_match('/^[0-9a-f]{64}$/', $personKey) !== 1) {
            abort(404);
        }
        $d = $request->validate([
            'avant' => ['nullable', 'string', 'max:200'],
            'par_page' => ['nullable', 'integer', 'min:1', 'max:' . ChronologieContact::PAR_PAGE_MAX],
        ]);
        $user = $this->currentUser($request);
        $business = ConsoleAccess::businessWorkspaceId($user);
        $vivier = ConsoleAccess::vivierWorkspaceId();
        $vivierAccessible = $vivier !== null && ConsoleAccess::isMemberOf($user, $vivier);
        if ($business === null && ! $vivierAccessible) {
            abort(403, 'Aucun univers accessible.');
        }

        try {
            $page = $chronologie->page($business, $vivierAccessible ? $vivier : null, $personKey, $d['avant'] ?? null, (int) ($d['par_page'] ?? 50));
        } catch (InvalidArgumentException) {
            return response()->json(['message' => 'Curseur illisible.', 'errors' => ['avant' => ['Curseur illisible.']]], 422);
        }
        $page['data'] = MasquageCoordonnees::masquerTableauSiRequis($page['data']);

        return $this->ok($page);
    }
}
