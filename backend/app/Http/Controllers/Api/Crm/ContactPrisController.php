<?php

namespace App\Http\Controllers\Api\Crm;

use App\Crm\Console\ConsoleAccess;
use App\Crm\Gestes\ContactPris;
use App\Crm\Gestes\RefusContactPris;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** « J'ai pris contact aujourd'hui » et son annulation (contrat : `openapi/crm/contact-pris.yaml`). */
class ContactPrisController extends ConsoleController
{
    public function noter(Request $request, ContactPris $geste): JsonResponse
    {
        $champs = $request->validate([
            'sujet' => ['required', Rule::in(array_keys(ContactPris::SUJETS))],
            'id' => ['required', 'integer', 'min:1'],
            'contact_id' => ['nullable', 'integer', 'min:1'],
        ]);
        $espace = $champs['sujet'] === 'candidat' ? $this->vivierWorkspace($request, pourEcrire: true) : $this->businessWorkspace($request);
        try {
            $rendu = $geste->noter($espace, $champs['sujet'], (int) $champs['id'], isset($champs['contact_id']) ? (int) $champs['contact_id'] : null, (string) $this->currentUser($request)->getKey());
        } catch (RefusContactPris $refus) {
            return $this->refuser($refus);
        }

        return response()->json($rendu, $rendu['deja_note'] ? 200 : 201);
    }

    public function annuler(Request $request, ContactPris $geste, int $id): JsonResponse
    {
        $moi = $this->currentUser($request);
        // L'espace de travail, puis celui des candidats pour ses seuls membres : la ligne n'est cherchée nulle part ailleurs.
        $espaces = [ConsoleAccess::businessWorkspaceId($moi)];
        $vivier = ConsoleAccess::vivierWorkspaceId();
        if ($vivier !== null && ConsoleAccess::peutLire($moi, $vivier) && ConsoleAccess::isMemberOf($moi, $vivier)) {
            $espaces[] = $vivier;
        }
        $refus = new RefusContactPris('introuvable', 404);
        foreach (array_filter($espaces) as $espace) {
            try {
                return response()->json(['data' => $geste->annuler($espace, $id, (string) $moi->getKey())]);
            } catch (RefusContactPris $e) {
                $refus = $e;
            }
        }

        return $this->refuser($refus);
    }

    private function refuser(RefusContactPris $refus): JsonResponse
    {
        return response()->json(['error' => $refus->raison, 'message' => RefusContactPris::PHRASES[$refus->raison]], $refus->statut);
    }
}
