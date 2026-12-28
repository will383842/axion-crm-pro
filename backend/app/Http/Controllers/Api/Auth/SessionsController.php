<?php

namespace App\Http\Controllers\Api\Auth;

use App\Http\Controllers\Api\ApiController;
use App\Models\User;
use App\Services\Auth\DeconnexionPartout;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** CRM v2 · L8-06, gestes « déconnecter partout » ; L8-07, historique des connexions. */
class SessionsController extends ApiController
{
    /** Nombre de connexions rendues au plus (et par défaut). */
    public const CONNEXIONS_MAX = 30;

    public function __construct(private readonly DeconnexionPartout $service) {}

    public function fermerToutes(Request $r): JsonResponse
    {
        /** @var User $moi */
        $moi = $r->user();

        return $this->ok(['fermees' => $this->service->fermerMesAutres($moi, $r)]);
    }

    /** Mes connexions dans l'espace courant. */
    public function mesConnexions(Request $r): JsonResponse
    {
        return $this->historique($r, (string) $r->user()?->getKey(), $this->espaceCourantOuNull() ?? abort(404));
    }

    /** Les connexions d'un compte de l'espace (`users.manage`, posée sur la route). */
    public function connexions(Request $r, User $user): JsonResponse
    {
        $this->refuserHorsEspace($user, 'current_workspace_id');

        $espace = $this->espaceDuMembre($user);
        // Comme les autres gestes sur un compte propriétaire : réservé au propriétaire. Sa propre ligne reste lisible.
        if ((string) $r->user()?->getKey() !== (string) $user->getKey()) {
            $this->authorize('gererCompte', $user);
        }

        return $this->historique($r, (string) $user->getKey(), $espace);
    }

    public function fermerTiers(Request $r, User $user): JsonResponse
    {
        $this->refuserHorsEspace($user, 'current_workspace_id');
        $espace = $this->espaceDuMembre($user);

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

    /** L'espace courant, si le compte en est membre ; 404 sinon. */
    private function espaceDuMembre(User $user): string
    {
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

        return $espace;
    }

    /** Lignes `connexion` du compte dans l'espace ; ni IP, ni empreinte dans la réponse. */
    private function historique(Request $r, string $compte, string $espace): JsonResponse
    {
        $d = $r->validate(['par_page' => ['nullable', 'integer', 'min:1', 'max:' . self::CONNEXIONS_MAX]]);

        $lignes = DB::table('business_events')
            ->where('workspace_id', $espace)->where('action', 'connexion')
            ->where('resource_type', 'user')->where('resource_id', $compte)
            ->orderByDesc('created_at')->orderByDesc('id')
            ->limit((int) ($d['par_page'] ?? self::CONNEXIONS_MAX))
            ->get(['id', 'created_at', 'context']);

        return $this->ok(['data' => $lignes->map(function (object $l): array {
            $contexte = json_decode((string) $l->context, true);

            return [
                'id' => (int) $l->id,
                'le' => CarbonImmutable::parse($l->created_at)->utc()->format('Y-m-d\TH:i:s\Z'),
                'methode' => $contexte['methode'] ?? null,
                'appareil' => $contexte['appareil'] ?? null,
            ];
        })->all()]);
    }
}
