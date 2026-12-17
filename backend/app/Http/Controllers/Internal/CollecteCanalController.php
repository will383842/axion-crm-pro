<?php

namespace App\Http\Controllers\Internal;

use App\Http\Controllers\Controller;
use App\Support\WorkspaceContext;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * V2-17b — canal signé collecte/v1 (voir `VerificateurCanalCollecte`). Deux gestes seulement :
 *   - `tirer` : l'exécuteur reçoit AU PLUS un travail en attente (il passe « tire ») ou `null` ;
 *   - `resultat` : l'exécuteur rend l'issue et des compteurs (nombres, jamais d'adresse). Un seul résultat par travail.
 * L'espace servi est choisi par le CRM (`crm.collecte.workspace_slug`), jamais par l'exécuteur. Rien n'est effacé.
 * Les fiches collectées ne passent PAS par ici (ingestion V2-03/04).
 */
final class CollecteCanalController extends Controller
{
    public function tirer(Request $request): JsonResponse
    {
        $executeur = $request->json('executeur');
        if (! is_string($executeur) || preg_match('/^[A-Za-z0-9_.-]{1,64}$/', $executeur) !== 1) {
            return response()->json(['erreur' => 'executeur_invalide'], 422);
        }

        return $this->dansEspace(function (string $ws) use ($executeur) {
            return DB::transaction(function () use ($executeur, $ws) {
                // Reprise : un travail « tire » abandonné trop longtemps passe en « echec » (expire), il n'est jamais re-servi.
                $minutes = max(1, (int) config('crm.collecte.expiration_minutes', 60));
                DB::update("UPDATE collecte_travaux SET statut = 'echec', fin_le = now(), resultat = '{\"expire\": 1}'::jsonb WHERE workspace_id = ? AND statut = 'tire' AND tire_le < now() - (? * interval '1 minute')", [$ws, $minutes]);
                // workspace_id explicite EN PLUS de la RLS (ceinture et bretelles). On parcourt les travaux en attente jusqu'à en servir un valable.
                while (true) {
                    $t = DB::selectOne("SELECT t.id, t.systeme, t.site_id, t.domaine, s.statut AS site_statut, (lower(s.domaine::text) = lower(t.domaine::text)) AS domaine_ok FROM collecte_travaux t LEFT JOIN collecte_sites s ON s.workspace_id = t.workspace_id AND s.id = t.site_id WHERE t.workspace_id = ? AND t.statut = 'en_attente' ORDER BY t.cree_le, t.id LIMIT 1 FOR UPDATE OF t SKIP LOCKED", [$ws]);
                    if ($t === null) {
                        return response()->json(['travail' => null]);
                    }
                    DB::table('collecte_travaux')->where('workspace_id', $ws)->where('id', $t->id)->update(['statut' => 'tire', 'executeur' => $executeur, 'tire_le' => now()]);
                    $motif = null;
                    if ($t->site_statut !== 'actif' || $t->domaine_ok !== true) {
                        $motif = 'site_inactif';
                    } elseif ($this->domaineExclu($ws, (string) $t->domaine)) {
                        $motif = 'domaine_exclu';
                    }
                    if ($motif === null) {
                        return response()->json(['travail' => ['id' => $t->id, 'systeme' => $t->systeme, 'site_id' => $t->site_id, 'domaine' => (string) $t->domaine]]);
                    }
                    DB::table('collecte_travaux')->where('workspace_id', $ws)->where('id', $t->id)->update(['statut' => 'echec', 'fin_le' => now(), 'resultat' => json_encode([$motif => 1], JSON_THROW_ON_ERROR)]);
                }
            });
        });
    }

    /** Liste d'exclusion de domaines : registre d'opposition manuel (portée « domaine ») ; la table « ne pas démarcher » (V2-38) s'y ajoutera si elle existe. */
    private function domaineExclu(string $ws, string $domaine): bool
    {
        $d = strtolower($domaine);
        if (Schema::hasTable('envoi_oppositions_registre')
            && DB::selectOne("SELECT 1 AS e FROM envoi_oppositions_registre WHERE workspace_id = ? AND portee = 'domaine' AND lower(valeur) = ? LIMIT 1", [$ws, $d]) !== null) {
            return true;
        }

        return false;
    }

    public function resultat(Request $request): JsonResponse
    {
        $id = $request->json('travail_id');
        $issue = $request->json('issue');
        $compteurs = $request->json('compteurs');
        if (! is_string($id) || ! Str::isUuid($id) || ! in_array($issue, ['reussi', 'echec'], true) || ! is_array($compteurs) || count($compteurs) > 50) {
            return response()->json(['erreur' => 'resultat_invalide'], 422);
        }
        foreach ($compteurs as $nom => $valeur) {
            if (! is_string($nom) || preg_match('/^[a-z][a-z0-9_]{0,39}$/', $nom) !== 1 || ! is_int($valeur) || $valeur < 0) {
                return response()->json(['erreur' => 'compteurs_invalides'], 422);
            }
        }

        return $this->dansEspace(function (string $ws) use ($id, $issue, $compteurs) {
            return DB::transaction(function () use ($id, $issue, $compteurs, $ws) {
                $t = DB::selectOne('SELECT statut FROM collecte_travaux WHERE workspace_id = ? AND id = ? FOR UPDATE', [$ws, $id]);
                if ($t === null) {
                    return response()->json(['erreur' => 'travail_inconnu'], 404);
                }
                if ($t->statut !== 'tire') {
                    return response()->json(['erreur' => 'travail_non_tire_ou_deja_clos'], 409);
                }
                DB::table('collecte_travaux')->where('workspace_id', $ws)->where('id', $id)->update([
                    'statut' => $issue === 'reussi' ? 'termine' : 'echec',
                    'fin_le' => now(),
                    'resultat' => json_encode((object) $compteurs, JSON_THROW_ON_ERROR),
                ]);

                return response()->json(['ok' => true]);
            });
        });
    }

    /** @param Closure(string): JsonResponse $f reçoit l'id de l'espace configuré */
    private function dansEspace(Closure $f): JsonResponse
    {
        $ws = DB::table('workspaces')->whereNull('deleted_at')->where('slug', (string) config('crm.collecte.workspace_slug'))->value('id');
        if (! is_string($ws)) {
            return response()->json(['erreur' => 'espace_inconnu'], 503);
        }

        return WorkspaceContext::run($ws, fn () => $f($ws));
    }
}
