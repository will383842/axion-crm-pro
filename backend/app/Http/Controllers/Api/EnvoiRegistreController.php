<?php

namespace App\Http\Controllers\Api;

use App\Envoi\Registre\LectureRegistre;
use App\Models\User;
use App\Support\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/** Lecture du registre des envois et export d'accès (contrat `openapi/envoi/registre.yaml`). POST à corps JSON (aucune donnée personnelle dans l'URL), sans écriture dans le registre ; droits fins dans LectureRegistre. */
class EnvoiRegistreController extends ApiController
{
    public function lire(Request $request, string $id, LectureRegistre $lecture): JsonResponse
    {
        $v = $this->corps($request, ['personne' => 'required|string|min:3|max:320', 'motif' => 'required|string|max:200|regex:/\S/']);

        return response()->json(['data' => $lecture->lire($this->utilisateur($request), (string) WorkspaceContext::current(), $id, $v['personne'], $v['motif'])]);
    }

    public function exporter(Request $request, LectureRegistre $lecture): JsonResponse
    {
        $v = $this->corps($request, ['personne' => 'required|string|min:3|max:320']);

        return response()->json(['data' => $lecture->exporter($this->utilisateur($request), (string) WorkspaceContext::current(), $v['personne'])]);
    }

    /**
     * Lit le CORPS JSON seul : une adresse ou un motif passés en query string sont ignorés (donc refusés en 422 s'ils manquent du corps),
     * pour qu'aucune donnée personnelle ne s'installe dans les journaux d'accès.
     *
     * @param  array<string, string>  $regles
     * @return array<string, mixed>
     */
    private function corps(Request $request, array $regles): array
    {
        return Validator::make($request->json()->all(), $regles)->validate();
    }

    private function utilisateur(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
