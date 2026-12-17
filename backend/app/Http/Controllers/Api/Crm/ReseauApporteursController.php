<?php

namespace App\Http\Controllers\Api\Crm;

use App\Http\Controllers\Internal\ReseauApporteurSynchroController;
use App\Support\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * V2-31 — LECTURE des apporteurs sous contrat (ADR V2-18) : liste et fiche (identité, contrat, synchronisation).
 * Aucune écriture, aucune activité, aucune commission (garde V2-19). L'espace « reseau-apporteurs » est inactif et
 * hors des espaces de l'utilisateur : la lecture s'y fait sous `WorkspaceContext` (RLS) + filtre explicite.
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
        });
    }

    private function dansEspace(callable $fn): JsonResponse
    {
        $espace = DB::table('workspaces')->where('slug', ReseauApporteurSynchroController::ESPACE_SLUG)->whereNull('deleted_at')->value('id');
        if (! is_string($espace)) {
            return response()->json(['data' => [], 'meta' => ['total' => 0]]);
        }

        return WorkspaceContext::run($espace, fn (): JsonResponse => $fn($espace));
    }
}
