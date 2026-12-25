<?php

namespace App\Http\Controllers\Api;

use App\Envoi\Serveur\Acces\ChangementAccesServeur;
use App\Envoi\Serveur\Acces\ChangementIpDomaine;
use App\Envoi\Serveur\Acces\DepotAccesServeur;
use App\Models\User;
use App\Support\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Réglages d'envoi > adresses IP et domaines (EM-12). Même parcours que l'accès au serveur : code au propriétaire, ligne d'audit propre
 * sans corps. La lecture ne lit que la base ; aucun appel au serveur d'envoi.
 */
class EnvoiIpDomaineController extends EnvoiServeurAccesController
{
    protected const CHEMIN_AUDIT = 'api/v1/envoi/reglages/ip-domaines/';

    public function __construct(DepotAccesServeur $acces, ChangementAccesServeur $codes, private readonly ChangementIpDomaine $ipDomaine)
    {
        parent::__construct($acces, $codes);
    }

    public function etat(): JsonResponse
    {
        return response()->json($this->ipDomaine->etat((string) WorkspaceContext::current()));
    }

    public function demander(Request $request): JsonResponse
    {
        return $this->audite($request, 'code', function (string $ws, User $user) use ($request): JsonResponse {
            $v = $request->validate(self::regles());

            return response()->json($this->ipDomaine->demander($ws, (string) $user->id, self::courrielProprietaire($ws, $user), (string) $v['geste'], $v), 202);
        });
    }

    public function confirmer(Request $request, string $id): JsonResponse
    {
        return $this->audite($request, $id . '/confirmer', function (string $ws, User $user) use ($request, $id): JsonResponse {
            $v = $request->validate(['code' => ['required', 'string', 'regex:/^[0-9]{6}$/D']] + self::regles());
            $this->ipDomaine->confirmer($ws, (string) $user->id, (string) $user->name, strtolower($id), (string) $v['code'], (string) $v['geste'], $v);

            return $this->etat();
        });
    }

    /** @return array<string, list<string>> forme seulement : le sens de chaque valeur est contrôlé par le service */
    private static function regles(): array
    {
        return [
            'geste' => ['required', 'string', 'in:' . implode(',', array_keys(ChangementIpDomaine::CHAMPS))],
            'domaine' => ['sometimes', 'string', 'max:253'],
            'adaptateur' => ['sometimes', 'string', 'max:20'],
            'ip' => ['sometimes', 'string', 'max:45'],
            'flux' => ['sometimes', 'string', 'max:20'],
        ];
    }
}
