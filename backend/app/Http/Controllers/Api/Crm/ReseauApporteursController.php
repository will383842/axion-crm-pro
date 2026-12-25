<?php

namespace App\Http\Controllers\Api\Crm;

use App\Crm\Console\ConsoleAccess;
use App\Crm\Outbound\ReseauApporteurOutbound;
use App\Http\Controllers\Internal\ReseauApporteurSynchroController;
use App\Support\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * V2-31 — LECTURE des apporteurs sous contrat (ADR V2-18) : liste et fiche (identité, contrat, synchronisation).
 * Aucune écriture, aucune activité, aucune commission (garde V2-19). L'espace « reseau-apporteurs » est inactif et
 * n'est pas l'espace courant : la lecture s'y fait sous `WorkspaceContext` (RLS) + filtre explicite, pour ses membres qui y ont
 * `companies.view` et le propriétaire de l'espace principal ({@see ConsoleAccess::espaceLisible()}). Pour les autres, la réponse est celle d'un espace absent.
 * Colonnes listées une à une : rien d'autre ne peut sortir.
 */
class ReseauApporteursController extends ConsoleController
{
    private const COLONNES = ['id', 'reference_externe', 'type', 'statut', 'contrat_signe_le', 'contrat_fin_le', 'emis_le', 'derniere_synchro_le', 'cree_le'];

    public function index(Request $request): JsonResponse
    {
        $v = $request->validate([
            'statut' => ['nullable', 'in:en_attente,actif,suspendu,termine'],
            'q' => ['nullable', 'string', 'max:64'],
        ]);
        $perPage = $this->perPage($request);

        return $this->dansEspace(function (string $espace) use ($v, $perPage): JsonResponse {
            $requete = DB::table('reseau_apporteurs')->where('workspace_id', $espace)->select(self::COLONNES);
            if (isset($v['statut'])) {
                $requete->where('statut', $v['statut']);
            }
            if (isset($v['q']) && $v['q'] !== '') {
                $requete->where('reference_externe', 'ilike', '%' . addcslashes($v['q'], '%_\\') . '%');
            }
            $page = $requete->orderBy('cree_le', 'desc')->orderBy('id')->paginate($perPage);

            return response()->json(['data' => $page->items(), 'meta' => ['total' => $page->total(), 'per_page' => $perPage, 'page' => $page->currentPage()]]);
        });
    }

    public function show(string $id): JsonResponse
    {
        return $this->dansEspace(function (string $espace) use ($id): JsonResponse {
            $ligne = preg_match('/^[0-9a-f-]{36}$/i', $id) === 1
                ? DB::table('reseau_apporteurs')->where('workspace_id', $espace)->where('id', $id)->select(self::COLONNES)->first()
                : null;

            return $ligne === null ? response()->json(['erreur' => 'introuvable'], 404) : response()->json(['data' => $ligne]);
        }, self::introuvable());
    }

    /**
     * V2-31b — lien « Voir dans le CRM Pro » du site : uuid (minuscules) => identifiant de la fiche, rien d'autre. La casse de la référence gardée ne compte pas.
     * Inconnu, mal formé, espace absent ou sans droit (`bootstrap/app.php`) : le même 404.
     */
    public function lien(string $uuid): JsonResponse
    {
        if (preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/D', $uuid) !== 1) {
            return self::introuvable();
        }

        return $this->dansEspace(function (string $espace) use ($uuid): JsonResponse {
            $id = DB::table('reseau_apporteurs')->where('workspace_id', $espace)
                ->whereRaw('lower(reference_externe) = ?', [ReseauApporteurOutbound::PREFIXE_REF . $uuid]) // la synchro garde la casse reçue
                ->orderByRaw('reference_externe = ? DESC', [ReseauApporteurOutbound::PREFIXE_REF . $uuid])->orderBy('cree_le')->value('id');

            return $id === null ? self::introuvable() : response()->json(['data' => ['id' => $id]]);
        }, self::introuvable());
    }

    public static function introuvable(): JsonResponse
    {
        return response()->json(['erreur' => 'introuvable'], 404);
    }

    private function dansEspace(callable $fn, ?JsonResponse $siAbsent = null): JsonResponse
    {
        $espace = ConsoleAccess::espaceLisible($this->currentUser(request()), ReseauApporteurSynchroController::ESPACE_SLUG);
        if ($espace === null) {
            return $siAbsent ?? response()->json(['data' => [], 'meta' => ['total' => 0, 'lisible' => false]]); // l'écran ne dit pas « aucun apporteur »
        }

        return WorkspaceContext::run($espace, fn (): JsonResponse => $fn($espace));
    }
}
