<?php

namespace App\Http\Controllers\Api;

use App\Crm\Collecte\Recette\DetectionAuto;
use App\Jobs\EssaiRecetteJob;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * V1-43 — aides à la création d'une recette pour un site de collecte.
 *
 *   - V1-43b : analyse automatique (robots.txt, sitemaps, JSON-LD, liens en clair, brouillon). Permission
 *     `scraping.run`, réponse en nombres seulement ; lectures par le moteur (anti-SSRF, robots, rythme du site).
 *   - Cloisonnement : le site est cherché dans l'espace courant ; un site d'un autre espace est « introuvable » (404).
 */
class CollecteAssistanceController extends ApiController
{
    public function analyser(string $site, DetectionAuto $detection): JsonResponse
    {
        $ligne = $this->site($site);
        if ($ligne->statut === 'archive') {
            return response()->json(['message' => 'Analyse refusée.', 'motif' => 'site archivé'], 409);
        }

        return response()->json(['data' => $detection->analyser((string) $ligne->domaine, EssaiRecetteJob::reglagesDuRythme($ligne))]);
    }

    private function site(string $site): \stdClass
    {
        $espace = $this->espaceCourantOuNull();
        abort_if($espace === null, 403, 'Aucun espace de travail courant.');
        $ligne = DB::table('collecte_sites')->where('workspace_id', $espace)->where('id', $site)->first();
        abort_if($ligne === null, 404);

        return $ligne;
    }
}
