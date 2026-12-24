<?php

namespace App\Http\Controllers\Api;

use App\Events\ScraperRunCancelled;
use App\Jobs\DispatchScrapeJob;
use App\Jobs\LaunchZoneScrapingJob;
use App\Models\ScraperRun;
use App\Support\TotalListe;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;

class ScraperRunsController extends ApiController
{
    /**
     * @OA\Get(path="/scraper-runs", tags={"Scraping"}, summary="Historique scraper runs",
     *     security={{"sanctumCookie":{}}},
     *
     *     @OA\Response(response=200, description="OK"))
     */
    public function index(Request $r): JsonResponse
    {
        // Sprint 18.9 — defensive
        if (! Schema::hasTable('scraper_runs')) {
            return $this->ok(['data' => [], 'meta' => ['total' => 0]]);
        }

        try {
            $workspaceId = $this->workspaceIdOrNull();
            $query = ScraperRun::query()->orderByDesc('started_at');
            if ($workspaceId !== null) {
                $query->where('workspace_id', $workspaceId);
            }
            // Lot 3 (2026-10-02) — « journaux de collecte : 6,6 s ». La page
            // (25 lignes, index `idx_runs_workspace_started`) coûte 5 ms ; le
            // `count(*)` de la pagination parcourt 7,6 M d'entrées d'index
            // (5,2 s mesurées sous le rôle applicatif). Le total est servi
            // depuis le cache de `TotalListe` (60 s frais, 15 min périmé).
            $parPage = min(100, max(1, (int) $r->query('per_page', 25)));
            $numero = min(1_000_000, max(1, (int) $r->query('page', 1)));
            if ($workspaceId !== null) {
                $total = TotalListe::pourOuInconnu($query->toBase(), (string) $workspaceId);
                // Total pas encore connu : les passages s'affichent, le total suivra.
                if ($total === null) {
                    $lues = $query->offset(($numero - 1) * $parPage)->limit($parPage + 1)->get();

                    return $this->ok([
                        'data' => $lues->take($parPage)->values()->all(),
                        'meta' => ['total' => null, 'per_page' => $parPage, 'current_page' => $numero, 'last_page' => null, 'suite' => $lues->count() > $parPage],
                    ]);
                }
            }
            $page = $query->paginate($parPage, ['*'], 'page', null, $total ?? null);

            return $this->ok([
                'data' => $page->items(),
                'meta' => [
                    'total' => $page->total(),
                    'per_page' => $page->perPage(),
                    'current_page' => $page->currentPage(),
                    'last_page' => $page->lastPage(),
                ],
            ]);
        } catch (\Throwable $e) {
            Log::error('scraper-runs.index failed', ['exception' => $e->getMessage()]);
            report($e);

            return $this->ok(['data' => [], 'meta' => ['total' => null], 'degraded' => true]);
        }
    }

    /** Le total de la liste, pour le réchauffage : même requête et même clé que `index()`. */
    public static function rechaufferTotal(string $workspaceId): int
    {
        return TotalListe::pour(ScraperRun::query()->where('workspace_id', $workspaceId)->toBase(), $workspaceId);
    }

    /**
     * @OA\Get(path="/scraper-runs/{run}", tags={"Scraping"}, summary="Détail d'un run",
     *     security={{"sanctumCookie":{}}},
     *
     *     @OA\Parameter(name="run", in="path", required=true, @OA\Schema(type="integer")),
     *
     *     @OA\Response(response=200, description="OK"))
     */
    public function show(ScraperRun $run): JsonResponse
    {
        if (! $this->belongsToCurrentWorkspace($run)) {
            // 404 plutôt que 403 : ne pas leak l'existence du run d'un autre workspace.
            abort(404);
        }

        return $this->ok($run);
    }

    /**
     * @OA\Post(path="/scraper-runs/{run}/cancel", tags={"Scraping"}, summary="Annule un run en cours",
     *     security={{"sanctumCookie":{}}},
     *
     *     @OA\Parameter(name="run", in="path", required=true, @OA\Schema(type="integer")),
     *
     *     @OA\Response(response=200, description="Cancelled"),
     *     @OA\Response(response=404, description="Not found / cross-workspace"),
     *     @OA\Response(response=422, description="Run dans un état non annulable"))
     */
    public function cancel(ScraperRun $run): JsonResponse
    {
        if (! $this->belongsToCurrentWorkspace($run)) {
            abort(404);
        }

        if (! in_array($run->status, ['pending', 'running'], true)) {
            return response()->json([
                'error' => 'invalid_state',
                'message' => "Impossible d'annuler un run au statut '{$run->status}'.",
                'status' => $run->status,
            ], 422);
        }

        $run->update([
            'status' => 'cancelled',
            'finished_at' => now(),
            'error' => $run->error ?: 'Annulé par utilisateur.',
        ]);

        // 🔴 CONSTAT C18-008. Ce commentaire annoncait « flag Redis lu par les
        // workers Node (BullMQ) ». Il etait faux : au 2026-08-20,
        //     grep -rn "cancelled:scraper-run" backend/ frontend/
        // rendait 2 ECRITURES (ici et ScrapingCampaignsController:315) et ZERO
        // lecture, dans tout le depot. Le bouton « arreter » ecrivait un statut
        // et une cle que personne n'ouvrait ; la collecte continuait, et le job
        // repassait meme le run en « success » par-dessus l'annulation.
        //
        // Le lecteur existe desormais : `LaunchZoneScrapingJob::motifArretDistant()`
        // relit cette cle (constante `LaunchZoneScrapingJob::CLE_ANNULATION`)
        // toutes les 10 entreprises, en plus du statut en base.
        // ⚠️ Si tu changes ce prefixe, change-le LA-BAS AUSSI.
        // TTL 1h : suffisant pour qu'un job en cours détecte l'annulation.
        try {
            // 🔴 SITE JUMEAU DE C18-011, PORTE LE 2026-08-21 — ET IL CASSAIT DEUX FOIS.
            //
            // Cette clef traverse la frontiere PHP <-> Node : `workers/src/scrapers/base.ts`
            // (`PREFIXE_ANNULATION`, l. 56) la relit avant chaque scrape. Elle etait
            // ecrite par la facade `Redis` NUE, donc sur la connexion `default` :
            //
            //     PHP  ecrivait  axion_crm_pro_database_cancelled:scraper-run:42  (base 0)
            //     Node lisait    cancelled:scraper-run:42                          (base 1)
            //
            // Deux divergences INDEPENDANTES — le prefixe et le numero de base —,
            // chacune suffisante a elle seule pour que l'arret d'urgence n'arrete
            // rien cote Node. C'est exactement la panne de C18-011, a un autre
            // endroit : le meme defaut, non porte. Vingt-sixieme fois (motif A-011).
            //
            // ⚠️ LES TROIS SITES BOUGENT ENSEMBLE, ET C'EST OBLIGATOIRE. Deplacer
            // les deux ecritures sans la lecture casserait l'annulation cote PHP,
            // qui elle FONCTIONNE aujourd'hui — precisement parce que les trois
            // partagent la meme connexion fautive. C'est tout ou rien :
            //     ecriture  Api/ScraperRunsController::destroy()
            //     ecriture  Api/ScrapingCampaignsController::cancel()
            //     lecture   Jobs/LaunchZoneScrapingJob::motifArretDistant()
            Redis::connection(DispatchScrapeJob::CONNEXION_REDIS)
                ->setex(LaunchZoneScrapingJob::CLE_ANNULATION . $run->id, 3600, '1');
        } catch (\Throwable $e) {
            Log::warning('scraper-runs.cancel: Redis flag failed', [
                'run_id' => $run->id,
                'exception' => $e->getMessage(),
            ]);
        }

        // Broadcast pour rafraîchir l'UI temps réel.
        event(new ScraperRunCancelled(
            workspaceId: (string) $run->workspace_id,
            scraperRunId: (int) $run->id,
            reason: 'manual_cancel',
        ));

        return $this->ok($run->fresh());
    }

    /**
     * @OA\Post(path="/scraper-runs/{run}/retry", tags={"Scraping"}, summary="Relance un run échoué/annulé",
     *     security={{"sanctumCookie":{}}},
     *
     *     @OA\Parameter(name="run", in="path", required=true, @OA\Schema(type="integer")),
     *
     *     @OA\Response(response=201, description="Nouveau run créé"),
     *     @OA\Response(response=404, description="Not found / cross-workspace"),
     *     @OA\Response(response=422, description="Run dans un état non relançable"))
     */
    public function retry(ScraperRun $run): JsonResponse
    {
        if (! $this->belongsToCurrentWorkspace($run)) {
            abort(404);
        }

        if (! in_array($run->status, ['failed', 'cancelled'], true)) {
            // Le statut est TRADUIT : l'écran affiche ce message tel quel, et
            // « 'running' » n'est pas un mot que le propriétaire a à lire.
            $etat = match ($run->status) {
                'pending' => 'en attente',
                'running' => 'en cours',
                'success', 'completed' => 'terminé',
                default => 'dans un état inattendu',
            };

            return response()->json([
                'error' => 'invalid_state',
                'message' => "Impossible de relancer ce passage : il est {$etat}. Seul un passage en échec ou annulé se relance.",
                'status' => $run->status,
            ], 422);
        }

        // Crée un nouveau run pending avec les mêmes paramètres de requête.
        $newRun = DB::transaction(function () use ($run) {
            return ScraperRun::create([
                'workspace_id' => $run->workspace_id,
                'company_id' => $run->company_id,
                'source' => $run->source,
                'status' => 'pending',
                'started_at' => now(),
                'request_payload' => $run->request_payload,
            ]);
        });

        // Re-dispatch le job approprié si on a un payload de zone-launch.
        // Sinon on laisse le worker correspondant le récupérer via le flux normal.
        $payload = is_array($run->request_payload) ? $run->request_payload : [];
        if (isset($payload['type']) && $payload['type'] === 'zone-launch') {
            LaunchZoneScrapingJob::dispatch(
                (string) $run->workspace_id,
                (string) ($payload['department'] ?? ''),
                $payload['naf'] ?? null,
                $payload['size_category'] ?? null,
                (int) ($payload['limit'] ?? 100),
            );
        }

        return response()->json($newRun, 201);
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /**
     * 🔴 CONSTAT B12-001 / F36-005. Cette methode etait FAIL-OPEN : elle rendait
     * `true` des que le contexte d'espace manquait (« tolerant en test/dev »).
     * Rien ne distingue un test d'une production, et la tolerance devenait la
     * regle des qu'un appel arrivait avant le middleware.
     *
     * Elle delegue desormais a `ApiController::estDeMonEspace()`, qui repond
     * « non » quand elle ne sait pas. Le repli sur le compte authentifie, qui
     * etait la seule vraie valeur de cette version locale, a ete remonte dans
     * `espaceCourantOuNull()` : plus aucune copie ici.
     */
    private function belongsToCurrentWorkspace(ScraperRun $run): bool
    {
        return $this->estDeMonEspace($run);
    }

    private function workspaceIdOrNull(): ?string
    {
        if (app()->bound('workspace.id')) {
            $id = app('workspace.id');

            return $id !== null && $id !== '' ? (string) $id : null;
        }
        // Fallback via user authentifié si le middleware workspace n'a pas tourné.
        $user = request()->user();
        if ($user && $user->current_workspace_id) {
            return (string) $user->current_workspace_id;
        }

        return null;
    }
}
