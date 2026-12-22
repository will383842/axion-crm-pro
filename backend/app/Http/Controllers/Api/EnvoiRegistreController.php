<?php

namespace App\Http\Controllers\Api;

use App\Envoi\Registre\LectureRegistre;
use App\Models\User;
use App\Support\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Lecture du registre des envois et export d'accès (contrat `openapi/envoi/registre.yaml`). Lectures seules ; droits fins dans LectureRegistre. */
class EnvoiRegistreController extends ApiController
{
    public function lire(Request $request, string $id, LectureRegistre $lecture): JsonResponse
    {
        $v = $request->validate(['personne' => 'required|string|min:3|max:320', 'motif' => 'required|string|max:200|regex:/\S/']);

        return response()->json(['data' => $lecture->lire($this->utilisateur($request), (string) WorkspaceContext::current(), $id, $v['personne'], $v['motif'])]);
    }

    public function exporter(Request $request, LectureRegistre $lecture): JsonResponse
    {
        $v = $request->validate(['personne' => 'required|string|min:3|max:320']);

        return response()->json(['data' => $lecture->exporter($this->utilisateur($request), (string) WorkspaceContext::current(), $v['personne'])]);
    }

    private function utilisateur(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
