<?php

namespace App\Http\Controllers\Api\Auth;

use App\Http\Controllers\Api\ApiController;
use App\Models\User;
use App\Services\Auth\DeconnexionPartout;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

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
        $this->refuserHorsEspace($user, 'current_workspace_id');

        // Cloisonnement strict : un compte SANS espace courant, d'un autre espace, ou dont
        // l'appartenance à l'espace courant est révoquée → 404 (jamais 403 : il confirmerait l'existence).
        $espace = $this->espaceCourantOuNull();
        $espaceCible = (string) ($user->current_workspace_id ?? '');
        if ($espace === null || $espaceCible === '' || $espaceCible !== (string) $espace) {
            abort(404);
        }
        $membre = DB::table('user_workspaces')->where('user_id', $user->getKey())
            ->where('workspace_id', $espace)->whereNull('revoked_at')->exists();
        if (! $membre) {
            abort(404);
        }

        // Geste sur soi : même effet que « fermer toutes mes autres sessions ».
        $moi = $r->user();
        if ($moi !== null && (string) $moi->getKey() === (string) $user->getKey()) {
            return $this->ok(['fermees' => $this->service->fermerMesAutres($moi, $r)]);
        }

        $this->authorize('gererCompte', $user);

        // La révocation vaut pour TOUS les espaces du compte : si celui-ci appartient (non révoqué)
        // à un autre espace, l'acteur n'a pas autorité pour l'y déconnecter → 403.
        $ailleurs = DB::table('user_workspaces')->where('user_id', $user->getKey())
            ->where('workspace_id', '!=', $espace)->whereNull('revoked_at')->exists();
        if ($ailleurs) {
            abort(403);
        }

        return $this->ok(['fermees' => $this->service->fermerTiers($user)]);
    }
}
