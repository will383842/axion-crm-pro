<?php

namespace App\Http\Controllers\Api;

use App\Envoi\Dkim\ClesDkim;
use App\Envoi\Dkim\RefusDkim;
use App\Models\User;
use App\Services\Auth\ConfirmationForte;
use App\Support\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

/** EM-14 : clés DKIM d'un domaine. Lecture sans réseau ; création par le propriétaire, avec un code à usage unique, jamais par jeton d'API. */
class EnvoiDkimController extends ApiController
{
    public function __construct(private readonly ClesDkim $cles) {}

    public function lire(string $id): JsonResponse
    {
        return $this->repondre(fn (): JsonResponse => $this->etat($id, 200));
    }

    public function demanderCode(Request $request, string $id): JsonResponse
    {
        return $this->geste($request, function (User $u, string $role) use ($id): JsonResponse {
            $this->cles->demanderCode($this->ws(), (string) $u->id, (int) $id, $role);

            return response()->json(['envoye' => true], 202);
        });
    }

    /** Le code voyage dans un en-tête : le corps, lui, a son empreinte au journal d'audit. */
    public function creer(Request $request, string $id): JsonResponse
    {
        return $this->geste($request, function (User $u, string $role) use ($request, $id): JsonResponse {
            $this->cles->creer($this->ws(), (string) $u->id, (string) $u->name, (int) $id, $role, (string) $request->header(ConfirmationForte::ENTETE));

            return $this->etat($id, 201);
        });
    }

    /** @param \Closure(User, string): JsonResponse $f */
    private function geste(Request $request, \Closure $f): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if ($user->currentAccessToken() instanceof PersonalAccessToken) {
            return $this->refus('jeton_refuse', 'Une clé se crée depuis la console, jamais avec un jeton d’API.', 403);
        }
        $role = $request->json('role');
        if (! in_array($role, ClesDkim::ROLES, true)) {
            return $this->refus('validation', 'Indiquez la clé à créer : principal ou secours.', 422);
        }

        return $this->repondre(fn (): JsonResponse => $f($user, $role));
    }

    /** @param \Closure(): JsonResponse $f */
    private function repondre(\Closure $f): JsonResponse
    {
        try {
            return $f();
        } catch (RefusDkim $e) {
            return $this->refus($e->erreur, $e->getMessage(), $e->statut);
        }
    }

    private function etat(string $id, int $statut): JsonResponse
    {
        return response()->json($this->cles->etat($this->ws(), (int) $id), $statut);
    }

    private function ws(): string
    {
        return (string) WorkspaceContext::current();
    }

    private function refus(string $code, string $message, int $statut): JsonResponse
    {
        return response()->json(['error' => $code, 'message' => $message], $statut);
    }
}
