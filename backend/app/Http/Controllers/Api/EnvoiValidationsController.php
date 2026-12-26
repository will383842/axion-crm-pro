<?php

namespace App\Http\Controllers\Api;

use App\Envoi\Reponses\ValidationsExpediteur;
use App\Support\WorkspaceContext;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** « À valider à la main » (contrat backend/openapi/envoi/reponses.yaml). Le lien est rendu, jamais ouvert par le serveur ; rien n'est envoyé. */
class EnvoiValidationsController extends ApiController
{
    public function __construct(private readonly ValidationsExpediteur $validations) {}

    public function index(): JsonResponse
    {
        return response()->json(['data' => $this->validations->lister((string) WorkspaceContext::current())]);
    }

    public function valider(Request $request, string $id): JsonResponse
    {
        return $this->decider($request, $id, 'valide');
    }

    public function abandonner(Request $request, string $id): JsonResponse
    {
        return $this->decider($request, $id, 'abandonne');
    }

    /** « C'est une réponse de la personne » : elle rejoint la file des réponses, sa séquence s'arrête. */
    public function reponse(Request $request, string $id): JsonResponse
    {
        return $this->decider($request, $id, 'reponse');
    }

    /** @param  'valide'|'abandonne'|'reponse'  $decision */
    private function decider(Request $request, string $id, string $decision): JsonResponse
    {
        try {
            $reprises = $this->validations->decider((string) WorkspaceContext::current(), (int) $id, $decision, (string) $request->user()?->getAuthIdentifier());
        } catch (DomainException) {
            return response()->json(['error' => 'deja_tranchee', 'message' => 'Cette demande a déjà été traitée autrement.'], 409);
        }

        return $reprises === null ? response()->json(['error' => 'introuvable', 'message' => 'Cette demande n’existe pas.'], 404)
            : response()->json(['decision' => $decision, 'relances_reprises' => $reprises]);
    }
}
