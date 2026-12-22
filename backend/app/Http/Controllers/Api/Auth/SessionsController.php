<?php

namespace App\Http\Controllers\Api\Auth;

use App\Http\Controllers\Api\ApiController;
use App\Models\User;
use App\Services\Auth\DeconnexionPartout;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** CRM v2 · L8-06 — gestes « déconnecter partout ». */
class SessionsController extends ApiController
{
    public function __construct(private readonly DeconnexionPartout $service) {}

    public function fermerToutes(Request $r): JsonResponse
    {
        /** @var User $moi */
        $moi = $r->user();

        return $this->ok(['fermees' => $this->service->fermerMesAutres($moi, $r)]);
    }

    public function fermerTiers(Request $r, User $user): JsonResponse
    {
        // 404 hors espace (jamais 403 : il confirmerait l'existence) ; owner protégé (403).
        $this->refuserHorsEspace($user, 'current_workspace_id');
        $this->authorize('gererCompte', $user);

        $moi = $r->user();
        if ($moi !== null && (string) $moi->getKey() === (string) $user->getKey()) {
            return $this->ok(['fermees' => $this->service->fermerMesAutres($moi, $r)]);
        }

        return $this->ok(['fermees' => $this->service->fermerTiers($user)]);
    }
}
