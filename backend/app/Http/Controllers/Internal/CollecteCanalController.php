<?php

namespace App\Http\Controllers\Internal;

use App\Http\Controllers\Controller;
use App\Support\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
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

        return $this->dansEspace(function () use ($executeur) {
            return DB::transaction(function () use ($executeur) {
                $t = DB::selectOne("SELECT id, systeme, site_id, domaine FROM collecte_travaux WHERE statut = 'en_attente' ORDER BY cree_le, id LIMIT 1 FOR UPDATE SKIP LOCKED");
                if ($t === null) {
                    return response()->json(['travail' => null]);
                }
                DB::table('collecte_travaux')->where('id', $t->id)->update(['statut' => 'tire', 'executeur' => $executeur, 'tire_le' => now()]);

                return response()->json(['travail' => ['id' => $t->id, 'systeme' => $t->systeme, 'site_id' => $t->site_id, 'domaine' => (string) $t->domaine]]);
            });
        });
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

        return $this->dansEspace(function () use ($id, $issue, $compteurs) {
            return DB::transaction(function () use ($id, $issue, $compteurs) {
                $t = DB::selectOne('SELECT statut FROM collecte_travaux WHERE id = ? FOR UPDATE', [$id]);
                if ($t === null) {
                    return response()->json(['erreur' => 'travail_inconnu'], 404);
                }
                if ($t->statut !== 'tire') {
                    return response()->json(['erreur' => 'travail_non_tire_ou_deja_clos'], 409);
                }
                DB::table('collecte_travaux')->where('id', $id)->update([
                    'statut' => $issue === 'reussi' ? 'termine' : 'echec',
                    'fin_le' => now(),
                    'resultat' => json_encode((object) $compteurs, JSON_THROW_ON_ERROR),
                ]);

                return response()->json(['ok' => true]);
            });
        });
    }

    private function dansEspace(callable $f): JsonResponse
    {
        $ws = DB::table('workspaces')->where('slug', (string) config('crm.collecte.workspace_slug'))->value('id');
        if (! is_string($ws)) {
            return response()->json(['erreur' => 'espace_inconnu'], 503);
        }

        return WorkspaceContext::run($ws, $f);
    }
}
