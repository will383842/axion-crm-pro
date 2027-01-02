<?php

namespace App\Http\Controllers\Api\Crm;

use App\Crm\Campagnes\GardeApporteurs;
use App\Crm\Console\ConsoleAccess;
use App\Crm\Outbound\ReseauApporteurOutbound;
use App\Crm\ReseauApporteurs\Etape;
use App\Crm\ReseauApporteurs\NomApporteurReseau;
use App\Http\Controllers\Internal\ReseauApporteurSynchroController;
use App\Support\WorkspaceContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * V2-31 — LECTURE des apporteurs, à toutes les étapes (ADR V2-18 et « apporteurs par étape ») : liste et fiche (identité, étape, contrat, synchronisation).
 * Aucune écriture, aucune activité, aucune commission (garde V2-19). L'espace « reseau-apporteurs » est inactif et
 * n'est pas l'espace courant : la lecture s'y fait sous `WorkspaceContext` (RLS) + filtre explicite, pour ses membres qui y ont
 * `companies.view` et le propriétaire de l'espace principal ({@see ConsoleAccess::espaceLisible()}). Pour les autres, la réponse est celle d'un espace absent.
 * Colonnes listées une à une : rien d'autre ne peut sortir, les empreintes d'adresse en particulier.
 */
class ReseauApporteursController extends ConsoleController
{
    private const COLONNES = ['id', 'reference_externe', 'type', 'statut', 'etape_le', 'contrat_signe_le', 'contrat_fin_le', 'emis_le', 'derniere_synchro_le', 'cree_le'];

    /** Les cases de l'écran : mêmes étapes que ses groupes. « Sans suite » se demande par `etape`. */
    private const GROUPES = [
        'sous_contrat' => ['actif', 'suspendu'],
        'pas_signe' => ['prospect', 'rendez_vous', 'contrat_envoye', 'contrat_signe', Etape::NON_PRECISEE],
        'termines' => ['termine'],
    ];

    public function index(Request $request): JsonResponse
    {
        $v = $request->validate([
            'statut' => ['nullable', 'in:en_attente,actif,suspendu,termine'],
            'etape' => ['nullable', 'in:' . implode(',', [...Etape::TOUTES, Etape::NON_PRECISEE])],
            'masquer_sans_suite' => ['nullable', 'boolean'],
            'groupe' => ['nullable', 'in:' . implode(',', array_keys(self::GROUPES))],
            'q' => ['nullable', 'string', 'max:64'],
        ]);
        $perPage = $this->perPage($request);

        return $this->dansEspace(function (string $espace) use ($v, $perPage): JsonResponse {
            if (! NomApporteurReseau::enBase()) {
                return self::pasEncore();
            }
            $requete = DB::table('reseau_apporteurs')->where('workspace_id', $espace);
            if (isset($v['statut'])) {
                $requete->where('statut', $v['statut']);
            }
            if (isset($v['q']) && $v['q'] !== '') {
                $requete->where(static function (Builder $q) use ($v): void {
                    $q->where('reference_externe', 'ilike', '%' . addcslashes($v['q'], '%_\\') . '%');
                    NomApporteurReseau::chercher($q, $v['q']);
                });
            }
            // Le nombre par étape suit la recherche, pas le filtre d'étape : sinon tous les autres diraient 0.
            $nombres = (clone $requete)->selectRaw(Etape::SQL . ' AS cle, count(*) AS n')->groupByRaw('1')->pluck('n', 'cle')->all();
            $parEtape = array_replace(array_fill_keys([...Etape::TOUTES, Etape::NON_PRECISEE], 0), $nombres);
            if (isset($v['etape'])) {
                $requete->whereRaw(Etape::SQL . ' = ?', [$v['etape']]);
            }
            if (isset($v['groupe'])) {
                $requete->whereIn(DB::raw(Etape::SQL), self::GROUPES[$v['groupe']]);
            }
            if (filter_var($v['masquer_sans_suite'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                $requete->whereRaw("etape IS DISTINCT FROM 'sans_suite'");
            }
            $page = self::colonnes($requete)->orderByRaw(Etape::RANG_SQL)->orderBy('cree_le', 'desc')->orderBy('id')->paginate($perPage);

            return response()->json(['data' => $page->items(), 'meta' => ['total' => $page->total(), 'per_page' => $perPage, 'page' => $page->currentPage(), 'par_etape' => $parEtape, 'non_proteges' => GardeApporteurs::nonProteges()]]);
        });
    }

    public function show(string $id): JsonResponse
    {
        return $this->dansEspace(function (string $espace) use ($id): JsonResponse {
            if (! NomApporteurReseau::enBase()) {
                return self::pasEncore();
            }
            $ligne = preg_match('/^[0-9a-f-]{36}$/i', $id) === 1
                ? self::colonnes(DB::table('reseau_apporteurs')->where('workspace_id', $espace)->where('id', $id))->first()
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

    /** Le code est servi avant que la migration soit jouée : le dire, plutôt qu'une erreur. */
    private static function pasEncore(): JsonResponse
    {
        return response()->json(['erreur' => 'mise_a_jour_en_cours', 'message' => 'Mise à jour du CRM en cours. Réessayez dans quelques minutes.'], 503);
    }

    public static function introuvable(): JsonResponse
    {
        return response()->json(['erreur' => 'introuvable'], 404);
    }

    private static function colonnes(Builder $requete): Builder
    {
        return $requete->select(self::COLONNES)->selectRaw(Etape::SQL . ' AS etape')->addSelect(NomApporteurReseau::COLONNES)->selectRaw('(efface_le IS NOT NULL) AS nom_efface');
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
