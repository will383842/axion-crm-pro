<?php

namespace App\Http\Controllers\Api;

use App\Crm\Scraping\EtapesCollecte;
use App\Events\ScraperRunCancelled;
use App\Http\Controllers\Concerns\VerrouOptimiste;
use App\Http\Requests\StoreScrapingCampaignRequest;
use App\Http\Requests\UpdateScrapingCampaignRequest;
use App\Http\Resources\ScrapingCampaignResource;
use App\Jobs\DispatchScrapeJob;
use App\Jobs\LaunchCampaignJob;
use App\Jobs\LaunchZoneScrapingJob;
use App\Jobs\MonitorCampaignProgressJob;
use App\Models\ScrapingCampaign;
use App\Support\MasquageCoordonnees;
use App\Support\PanneSansCoordonnee;
use App\Support\TracePanne;
use App\Support\UnSeulGeste;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;

/**
 * Sprint 19.7 — Campagnes de scraping (CRUD + lifecycle + stats).
 *
 * Endpoints :
 *  GET    /campaigns                → liste paginated avec filters status + search
 *  POST   /campaigns                → create draft
 *  GET    /campaigns/{id}           → detail + runs nested preview
 *  PUT    /campaigns/{id}           → update (status=draft uniquement)
 *  DELETE /campaigns/{id}           → soft delete
 *  POST   /campaigns/{id}/start     → status=running, dispatch LaunchCampaignJob
 *  POST   /campaigns/{id}/pause     → status=paused
 *  POST   /campaigns/{id}/resume    → status=running, dispatch LaunchCampaignJob (zones restantes) ou monitor
 *  POST   /campaigns/{id}/cancel    → status=cancelled, cancel runs en cours
 *  GET    /campaigns/{id}/stats     → live aggregation
 */
class ScrapingCampaignsController extends ApiController
{
    use VerrouOptimiste;

    /** Fenêtre du rythme affiché. */
    private const RYTHME_MINUTES = 10;

    /** Entreprises traitées par un passage, écrites par `LaunchZoneScrapingJob` ; une valeur illisible compte pour rien. */
    private const ENTREPRISES_DU_PASSAGE = "CASE WHEN jsonb_typeof(response_payload->'companies_processed') = 'number' THEN (response_payload->>'companies_processed')::numeric END";

    /**
     * @OA\Get(path="/campaigns", tags={"Campaigns"}, summary="Liste paginée des campagnes",
     *     security={{"sanctumCookie":{}}},
     *
     *     @OA\Parameter(name="status", in="query", @OA\Schema(type="string")),
     *     @OA\Parameter(name="search", in="query", @OA\Schema(type="string")),
     *
     *     @OA\Response(response=200, description="OK"))
     */
    public function index(Request $r): JsonResponse
    {
        if (! Schema::hasTable('scraping_campaigns')) {
            return $this->ok(['data' => [], 'meta' => ['total' => 0]]);
        }

        $perPage = min(100, max(1, (int) $r->query('per_page', 25)));
        $workspaceId = $this->workspaceIdOrNull();

        try {
            $query = ScrapingCampaign::query()
                ->orderByRaw("CASE status
                    WHEN 'running' THEN 1
                    WHEN 'paused' THEN 2
                    WHEN 'scheduled' THEN 3
                    WHEN 'draft' THEN 4
                    WHEN 'completed' THEN 5
                    WHEN 'failed' THEN 6
                    WHEN 'cancelled' THEN 7
                    ELSE 8 END")
                ->orderByDesc('created_at')->orderByDesc('id');

            if ($workspaceId !== null) {
                $query->where('workspace_id', $workspaceId);
            }
            // Lot 3 — les collectes ARCHIVÉES (collectes de test, anciennes)
            // sont masquées de la vue par défaut ; `archivees=1` les montre
            // seules, `archivees=tous` montre tout. Rien n'est supprimé.
            if (Schema::hasColumn('scraping_campaigns', 'archived_at')) {
                $archivees = (string) $r->query('archivees', '0');
                if ($archivees === '1' || $archivees === 'true') {
                    $query->whereNotNull('archived_at');
                } elseif ($archivees !== 'tous') {
                    $query->whereNull('archived_at');
                }
            }
            $totaux = self::parStatut($query);
            $parStatut = $totaux;
            if (is_string($search = $r->query('search')) && trim($search) !== '') {
                $motif = '%' . addcslashes(mb_substr(trim($search), 0, 100), '\\%_') . '%';
                $voir = ! MasquageCoordonnees::requis(); // ce qui est masqué ne se cherche pas, comme pour les prospects
                $query->where(function ($q) use ($motif, $voir) {
                    foreach (['name', 'description'] as $colonne) {
                        $q->orWhere(fn ($x) => $x->where($colonne, 'ILIKE', $motif)->when(! $voir, fn ($y) => $y->where($colonne, '!~*', MasquageCoordonnees::HOTES_PROFIL)));
                    }
                });
                $parStatut = self::parStatut($query);
            }
            if ($status = $r->query('status')) {
                $query->where('status', $status);
            }

            $page = $query->paginate($perPage);

            return $this->ok([
                'data' => ScrapingCampaignResource::collection($page->items()),
                'meta' => [
                    'total' => $page->total(),
                    'per_page' => $page->perPage(),
                    'current_page' => $page->currentPage(),
                    'last_page' => $page->lastPage(),
                    // Onglets (la recherche compte, l'onglet choisi non) ; cartouches (ni l'un ni l'autre).
                    'par_statut' => $parStatut,
                    'totaux' => $totaux,
                    // Toutes les collectes de l'espace, archivées comprises.
                    'entreprises_creees' => (int) ScrapingCampaign::query()
                        ->when($workspaceId !== null, static fn ($q) => $q->where('workspace_id', $workspaceId))->sum('companies_created'),
                ],
            ]);
        } catch (\Throwable $e) {
            PanneSansCoordonnee::journaliser('campaigns.index failed', $e);

            return $this->ok(['data' => [], 'meta' => ['total' => 0], 'degraded' => true]);
        }
    }

    /**
     * Nombre de collectes par état, sur toute la sélection et non sur la page.
     *
     * @param  Builder<ScrapingCampaign>  $query
     * @return array<string, int>
     */
    private static function parStatut(Builder $query): array
    {
        return (clone $query)->reorder()->toBase()->groupBy('status')->selectRaw('status, count(*) AS nombre')
            ->pluck('nombre', 'status')->map(static fn ($n): int => (int) $n)->all();
    }

    /**
     * @OA\Post(path="/campaigns", tags={"Campaigns"}, summary="Crée une campagne (status=draft ou scheduled)",
     *     security={{"sanctumCookie":{}}},
     *
     *     @OA\Response(response=201, description="Created"))
     */
    public function store(StoreScrapingCampaignRequest $r): JsonResponse
    {
        $validated = $r->validated();
        $workspaceId = $this->workspaceIdOrNull();
        $user = $r->user();

        if ($workspaceId === null || ! $user) {
            return response()->json(['error' => 'no_workspace', 'message' => 'Aucun espace actif sur ce compte.'], 422);
        }

        $status = isset($validated['scheduled_at']) && $validated['scheduled_at'] !== null
            ? 'scheduled'
            : 'draft';

        $creer = fn (): ScrapingCampaign => ScrapingCampaign::create([
            'workspace_id' => $workspaceId,
            'created_by' => $user->id,
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'status' => $status,
            'sources' => $validated['sources'],
            'zones' => $validated['zones'],
            'max_companies' => $validated['max_companies'] ?? 1000,
            'max_duration_minutes' => $validated['max_duration_minutes'] ?? 180,
            'max_requests_per_minute' => $validated['max_requests_per_minute'] ?? 30,
            'per_source_limits' => $validated['per_source_limits'] ?? null,
            'scheduled_at' => $validated['scheduled_at'] ?? null,
            'expires_at' => $validated['expires_at'] ?? null,
        ]);

        // Un double clic sur « Créer » rend la collecte du premier clic, sans en créer une seconde.
        return UnSeulGeste::executer($r, 'collecte.creer', $workspaceId, static function () use ($creer): array {
            $campaign = $creer();

            return [response()->json(new ScrapingCampaignResource($campaign), 201), (string) $campaign->id];
        }, static fn (string $id): JsonResponse => response()->json(
            new ScrapingCampaignResource(ScrapingCampaign::query()->where('workspace_id', $workspaceId)->findOrFail((int) $id)),
            201,
        ));
    }

    /**
     * @OA\Get(path="/campaigns/{id}", tags={"Campaigns"}, summary="Detail",
     *     security={{"sanctumCookie":{}}})
     */
    public function show(ScrapingCampaign $campaign): JsonResponse
    {
        if (! $this->belongsToCurrentWorkspace($campaign)) {
            abort(404);
        }
        $campaign->load(['runs' => function ($q) {
            $q->latest('id')->limit(20);
        }]);

        return $this->ok((new ScrapingCampaignResource($campaign))->pourLaFiche());
    }

    /**
     * @OA\Put(path="/campaigns/{id}", tags={"Campaigns"}, summary="Update (status=draft uniquement)",
     *     security={{"sanctumCookie":{}}})
     */
    public function update(UpdateScrapingCampaignRequest $r, ScrapingCampaign $campaign): JsonResponse
    {
        if (! $this->belongsToCurrentWorkspace($campaign)) {
            abort(404);
        }
        if ($campaign->status !== 'draft') {
            return response()->json([
                'error' => 'invalid_state',
                'message' => "Modification autorisée uniquement en status=draft (actuel : {$campaign->status}).",
                'status' => $campaign->status,
            ], 422);
        }

        // ── VERROU OPTIMISTE (G43-005) ───────────────────────────────────
        //
        // Deux personnes ouvrent la meme fiche, la modifient, enregistrent :
        // la seconde ecrasait la premiere, et les DEUX recevaient « succes ».
        // Rien ne le disait a personne. La saisie perdue ne laisse aucune trace.
        //
        // Le mecanisme n'est pas invente ici : `CompaniesController` le porte
        // depuis le lot G43-005, par le trait partage. Il reste OPTIONNEL —
        // sans en-tete `If-Match`, le comportement historique ne change pas, ce
        // qui evite de casser les clients existants. Mais le client qui l'envoie
        // est desormais protege ICI AUSSI.
        $this->refuserSiVersionPerimee($r, $campaign);

        $campaign->update($r->validated());

        // ⚠️ L'EN-TETE `ETag` PORTE LE JETON DE L'ETAT D'APRES.
        //
        // Sans lui, aucun client ne peut obtenir de jeton, et le verrou pose
        // au-dessus serait du DECOR : `refuserSiVersionPerimee()` ne se
        // declenche que si le client annonce un etat, et il ne peut l'annoncer
        // que s'il l'a recu. Le CORPS de la reponse n'est pas modifie.
        // `refresh()` et non `fresh()` : `fresh()` peut rendre `null` (PHPStan le
        // signale a juste titre — la ligne peut avoir disparu entre l'ecriture et
        // la relecture), et il partait ici DEUX fois en base, une pour le corps
        // et une pour le jeton. `refresh()` recharge l'instance en place et rend
        // `$this` : un seul aller-retour, et un modele non nul.
        $campaign->refresh();

        return $this->avecJetonDeVersion(
            $this->ok(new ScrapingCampaignResource($campaign)),
            $campaign,
        );
    }

    /**
     * @OA\Delete(path="/campaigns/{id}", tags={"Campaigns"}, summary="Soft delete",
     *     security={{"sanctumCookie":{}}})
     */
    public function destroy(ScrapingCampaign $campaign): JsonResponse
    {
        if (! $this->belongsToCurrentWorkspace($campaign)) {
            abort(404);
        }
        $campaign->delete();

        return $this->ok(['deleted' => true]);
    }

    /**
     * @OA\Post(path="/campaigns/{id}/start", tags={"Campaigns"}, summary="Démarre une campagne draft|scheduled",
     *     security={{"sanctumCookie":{}}})
     */
    public function start(Request $r, ScrapingCampaign $campaign): JsonResponse
    {
        if (! $this->belongsToCurrentWorkspace($campaign)) {
            abort(404);
        }

        // Le second clic attend, puis relit la collecte partie : ni second départ, ni « impossible de démarrer ».
        return UnSeulGeste::executer($r, 'collecte.lancer', (string) $campaign->workspace_id, function () use ($campaign): array {
            $reponse = $this->demarrer($campaign->refresh());

            return [$reponse, $reponse->isSuccessful() ? (string) $campaign->id : null];
        }, fn (): JsonResponse => $this->ok(new ScrapingCampaignResource($campaign->refresh())));
    }

    private function demarrer(ScrapingCampaign $campaign): JsonResponse
    {
        if (! $campaign->canStart()) {
            return response()->json([
                'error' => 'invalid_state',
                'message' => "Impossible de démarrer une campagne au statut '{$campaign->status}'.",
                'status' => $campaign->status,
            ], 422);
        }

        return $this->partir($campaign, 'démarrer', nouveauDepart: true);
    }

    /**
     * @OA\Post(path="/campaigns/{id}/pause", tags={"Campaigns"}, summary="Pause une campagne running",
     *     security={{"sanctumCookie":{}}})
     */
    public function pause(ScrapingCampaign $campaign): JsonResponse
    {
        if (! $this->belongsToCurrentWorkspace($campaign)) {
            abort(404);
        }
        if (! $campaign->canPause()) {
            return response()->json([
                'error' => 'invalid_state',
                'message' => "Impossible de mettre en pause une campagne au statut '{$campaign->status}'.",
                'status' => $campaign->status,
            ], 422);
        }

        $campaign->update([
            'status' => 'paused',
            'paused_at' => now(),
            'paused_reason' => 'manual',
        ]);

        // Marque les runs pending de cette campagne en cancelled (best-effort)
        if (Schema::hasTable('scraper_runs')) {
            DB::table('scraper_runs')
                ->where('campaign_id', $campaign->id)
                ->where('status', 'pending')
                ->update(['status' => 'cancelled', 'finished_at' => now(), 'error' => 'Pause campagne']);
        }

        return $this->ok(new ScrapingCampaignResource($campaign->fresh()));
    }

    /**
     * @OA\Post(path="/campaigns/{id}/resume", tags={"Campaigns"}, summary="Reprend une campagne paused",
     *     security={{"sanctumCookie":{}}})
     */
    public function resume(ScrapingCampaign $campaign): JsonResponse
    {
        if (! $this->belongsToCurrentWorkspace($campaign)) {
            abort(404);
        }
        if (! $campaign->canResume()) {
            return response()->json([
                'error' => 'invalid_state',
                'message' => "Impossible de reprendre une campagne au statut '{$campaign->status}'.",
                'status' => $campaign->status,
            ], 422);
        }

        // Jamais partie (date de départ dépassée) : reprendre, c'est la lancer. Le suivi seul ne créerait aucune collecte.
        // Si auto-pause sur quota_companies/duration, refuser le resume implicite
        // serait plus prudent, mais pour le MVP on autorise (l'user reprend en connaissance de cause).
        return $this->partir($campaign, 'reprendre', nouveauDepart: $campaign->paused_reason === ScrapingCampaign::PAUSE_DEPART_DEPASSE);
    }

    /**
     * @OA\Post(path="/campaigns/{id}/cancel", tags={"Campaigns"}, summary="Annule une campagne",
     *     security={{"sanctumCookie":{}}})
     */
    /**
     * Lot 3 — ARCHIVER une collecte : la masquer de la vue par défaut, sans
     * rien supprimer (ni la collecte, ni ses fiches, ni ses journaux). Refusé
     * sur une collecte en cours, en pause ou programmée : on n'escamote pas
     * un travail vivant.
     */
    public function archive(ScrapingCampaign $campaign): JsonResponse
    {
        if (! $this->belongsToCurrentWorkspace($campaign)) {
            abort(404);
        }
        if (! in_array($campaign->status, ['draft', 'completed', 'cancelled', 'failed'], true)) {
            return response()->json([
                'error' => 'invalid_state',
                'message' => "Impossible d'archiver une collecte au statut '{$campaign->status}' : arrêtez-la d'abord.",
                'status' => $campaign->status,
            ], 422);
        }

        DB::table('scraping_campaigns')->where('id', $campaign->id)->update(['archived_at' => now()]);

        return $this->ok(new ScrapingCampaignResource($campaign->fresh()));
    }

    /** Lot 3 — remettre une collecte archivée dans la vue par défaut. */
    public function unarchive(ScrapingCampaign $campaign): JsonResponse
    {
        if (! $this->belongsToCurrentWorkspace($campaign)) {
            abort(404);
        }

        DB::table('scraping_campaigns')->where('id', $campaign->id)->update(['archived_at' => null]);

        return $this->ok(new ScrapingCampaignResource($campaign->fresh()));
    }

    public function cancel(ScrapingCampaign $campaign): JsonResponse
    {
        if (! $this->belongsToCurrentWorkspace($campaign)) {
            abort(404);
        }
        if (! $campaign->canCancel()) {
            return response()->json([
                'error' => 'invalid_state',
                'message' => "Impossible d'annuler une campagne au statut '{$campaign->status}'.",
                'status' => $campaign->status,
            ], 422);
        }

        $campaign->update([
            'status' => 'cancelled',
            'finished_at' => now(),
        ]);

        // Annule tous les runs pending/running de cette campagne
        if (Schema::hasTable('scraper_runs')) {
            $runsToCancel = DB::table('scraper_runs')
                ->where('campaign_id', $campaign->id)
                ->whereIn('status', ['pending', 'running'])
                ->pluck('id');

            DB::table('scraper_runs')
                ->whereIn('id', $runsToCancel)
                ->update([
                    'status' => 'cancelled',
                    'finished_at' => now(),
                    'error' => 'Campagne annulée',
                ]);

            // 🔴 CONSTAT C18-008. Annuler une campagne ne purge PAS la file :
            // `LaunchCampaignJob` y a pousse un `LaunchZoneScrapingJob` par
            // (zone x source), decale de `ceil(60 / max_requests_per_minute)` s
            // chacun, et Laravel ne sait pas retirer un job precis d'une file.
            // Le statut `cancelled` ecrit ci-dessus ne suffisait donc pas : les
            // jobs restants s'executaient quand meme et creaient des entreprises
            // apres l'arret. Ce qui arrete vraiment, c'est la LECTURE de l'arret
            // a l'execution — `LaunchZoneScrapingJob::motifArretCampagne()` pour
            // les jobs pas encore demarres, `::motifArretDistant()` pour celui
            // qui tourne. Les deux relisent ce statut et la cle ci-dessous.
            foreach ($runsToCancel as $runId) {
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
                        ->setex(LaunchZoneScrapingJob::CLE_ANNULATION . $runId, 3600, '1');
                } catch (\Throwable $e) {
                    Log::warning('campaigns.cancel: Redis flag failed', [
                        'run_id' => $runId,
                        ...TracePanne::de($e),
                    ]);
                }
                event(new ScraperRunCancelled(
                    workspaceId: (string) $campaign->workspace_id,
                    scraperRunId: (int) $runId,
                    reason: 'campaign_cancel',
                ));
            }
        }

        return $this->ok(new ScrapingCampaignResource($campaign->fresh()));
    }

    /**
     * @OA\Get(path="/campaigns/{id}/stats", tags={"Campaigns"}, summary="Stats live d'une campagne",
     *     security={{"sanctumCookie":{}}})
     */
    public function stats(ScrapingCampaign $campaign): JsonResponse
    {
        if (! $this->belongsToCurrentWorkspace($campaign)) {
            abort(404);
        }

        $perSource = [];
        $perZone = [];
        $lastEvents = [];

        try {
            if (Schema::hasTable('scraper_runs')) {
                $perSource = DB::table('scraper_runs')
                    ->selectRaw("source,
                                 COUNT(*) AS total,
                                 COUNT(*) FILTER (WHERE status = 'running') AS running,
                                 COUNT(*) FILTER (WHERE status IN ('success','completed')) AS success,
                                 COUNT(*) FILTER (WHERE status = 'partial') AS partial,
                                 COUNT(*) FILTER (WHERE status = 'failed') AS failed,
                                 COUNT(DISTINCT company_id) + COALESCE(SUM(" . self::ENTREPRISES_DU_PASSAGE . '), 0)::bigint AS companies')
                    ->where('campaign_id', $campaign->id)
                    ->groupBy('source')
                    ->get();

                // Masquer D'ABORD, sur le texte de la colonne JSON : une fois décodée, un lien de personne n'y est plus reconnu.
                $lastEvents = MasquageCoordonnees::masquerSiRequis(DB::table('scraper_runs')
                    ->select('id', 'source', 'status', 'started_at', 'finished_at', 'error', 'request_payload')
                    ->where('campaign_id', $campaign->id)
                    ->orderByDesc('id')
                    ->limit(30)
                    ->get());
                // Lue hors modèle, la colonne JSON arrive en texte : l'écran attend un objet.
                foreach ($lastEvents as $e) {
                    $e->request_payload = json_decode((string) $e->request_payload, true);
                }
            }
        } catch (\Throwable $e) {
            Log::warning('campaigns.stats failed', [
                'campaign_id' => $campaign->id,
                ...TracePanne::de($e),
            ]);
        }

        // Entreprises traitées par minute, en moyenne sur les dernières minutes : un passage ne dit son compte qu'une fois fini.
        $parMinute = 0.0;
        try {
            if (Schema::hasTable('scraper_runs')) {
                $debut = max(now()->subMinutes(self::RYTHME_MINUTES), $campaign->started_at ?? now());
                $traitees = (int) DB::table('scraper_runs')
                    ->where('campaign_id', $campaign->id)
                    ->where('finished_at', '>=', $debut)
                    ->sum(DB::raw(self::ENTREPRISES_DU_PASSAGE));
                $parMinute = round($traitees / max(1, $debut->diffInSeconds(now()) / 60), 1);
            }
        } catch (\Throwable) {
            // Best-effort
        }

        return $this->ok([
            'campaign' => new ScrapingCampaignResource($campaign->fresh()),
            'per_source' => $perSource,
            'per_zone' => $perZone,
            'last_events' => $lastEvents, // déjà masqué
            'companies_per_minute' => $parMinute,
        ]);
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /**
     * « Démarrer » et « Reprendre ». L'état lu est revérifié par l'écriture (comme `campaigns:start-scheduled`) : changée
     * entre-temps, la collecte ne part pas deux fois. Un nouveau départ met en file le lancement, avec son jeton. Une reprise aussi,
     * avec le MÊME jeton et sans toucher au curseur, s'il reste des zones à faire partir (jamais parties, ou reportées par la pause) ;
     * sinon, le suivi seul.
     */
    private function partir(ScrapingCampaign $campaign, string $geste, bool $nouveauDepart): JsonResponse
    {
        $refus = EtapesCollecte::sansEtape($campaign);
        if ($refus !== null) {
            return response()->json(['error' => 'aucune_etape', 'message' => $refus, 'status' => $campaign->status], 422);
        }

        $depart = $nouveauDepart ? now() : $campaign->started_at;
        [$prise, $jeton] = DB::transaction(static function () use ($campaign, $nouveauDepart, $depart): array {
            $prise = ScrapingCampaign::query()->whereKey($campaign->id)
                ->where('status', $campaign->status)->where('paused_reason', $campaign->paused_reason)->where('paused_at', $campaign->paused_at?->format('Y-m-d H:i:s.uP'))
                ->update(['status' => 'running', 'paused_at' => null, 'paused_reason' => null] + ($nouveauDepart ? ['started_at' => $depart, 'runs_total' => 0] : []));
            // La pause qui s'achève ne compte pas dans la durée maximale.
            if ($prise === 1 && ! $nouveauDepart && $campaign->paused_at !== null) {
                $pause = max(0, (int) $campaign->paused_at->diffInSeconds(now(), false));
                ScrapingCampaign::noterSuivi($campaign->id, ['pauses_s' => (int) $campaign->donneeDeSuivi('pauses_s') + $pause]);
            }

            return [$prise, ScrapingCampaign::jetonEnBase($campaign->id)];
        });
        if ($prise === 0) {
            $statut = ScrapingCampaign::query()->whereKey($campaign->id)->value('status') ?? $campaign->status;

            return response()->json([
                'error' => 'invalid_state',
                'message' => "Impossible de {$geste} une campagne au statut '{$statut}'.",
                'status' => $statut,
            ], 422);
        }

        try {
            $espace = (string) $campaign->workspace_id;
            $lancement = (new LaunchCampaignJob($campaign->id))->pourEspace($espace)->auDepart($jeton);
            $lancement->relanceLeSuivi = ! $nouveauDepart && $campaign->runs_total >= count(EtapesCollecte::prevues($campaign));
            $suiviSeul = $lancement->relanceLeSuivi && ! EtapesCollecte::reportees($campaign->id)->exists();
            dispatch($suiviSeul ? (new MonitorCampaignProgressJob($campaign->id))->devenirLeSuiviActif()->pourEspace($espace) : $lancement);
        } catch (\Throwable $e) {
            return $this->rendreApresEchecDeFile($campaign, $geste, $depart, $nouveauDepart, $e);
        }

        return $this->ok(new ScrapingCampaignResource($campaign->fresh()));
    }

    /**
     * Pas en file : « en cours » serait faux. La collecte retrouve l'état lu avant le clic, sauf si quelqu'un l'a changée depuis,
     * ou si la tâche a déjà commencé (`runs_total`) : la file l'avait reçue malgré l'erreur. Même règle que
     * `campaigns:start-scheduled`. `$campaign` porte encore l'état lu : l'écriture n'est pas passée par le modèle.
     */
    private function rendreApresEchecDeFile(ScrapingCampaign $campaign, string $geste, ?\DateTimeInterface $depart, bool $nouveauDepart, \Throwable $e): JsonResponse
    {
        $rendue = DB::transaction(static function () use ($campaign, $depart, $nouveauDepart): bool {
            $rendue = ScrapingCampaign::query()->whereKey($campaign->id)->where('status', 'running')->where('started_at', $depart)
                ->whereNull('paused_at')->whereNull('paused_reason')
                ->when($nouveauDepart, static fn ($q) => $q->where('runs_total', 0))
                ->update($campaign->only(['status', 'paused_at', 'paused_reason']) + ($nouveauDepart ? $campaign->only(['started_at', 'runs_total']) : [])) === 1;
            if ($rendue && ! $nouveauDepart) {
                // La pause continue : elle sera comptée à la vraie reprise.
                ScrapingCampaign::noterSuivi($campaign->id, ['pauses_s' => (int) $campaign->donneeDeSuivi('pauses_s')]);
            }

            return $rendue;
        });
        Log::error('Collecte : mise en file impossible.', ['geste' => $geste, 'workspace_id' => (string) $campaign->workspace_id,
            'campaign_id' => $campaign->id, 'exception' => $e::class, 'rendue' => $rendue]);

        return response()->json([
            'error' => 'mise_en_file_impossible',
            'message' => "La collecte n'a pas pu {$geste} : la file de travail ne répond pas. "
                . ($rendue ? 'Elle a retrouvé son état précédent, réessayez dans quelques minutes.' : 'Elle a été modifiée entre-temps, vérifiez son état.'),
            'status' => $rendue ? $campaign->status : ScrapingCampaign::query()->whereKey($campaign->id)->value('status'),
        ], 503);
    }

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
    private function belongsToCurrentWorkspace(ScrapingCampaign $campaign): bool
    {
        return $this->estDeMonEspace($campaign);
    }

    private function workspaceIdOrNull(): ?string
    {
        if (app()->bound('workspace.id')) {
            $id = app('workspace.id');

            return $id !== null && $id !== '' ? (string) $id : null;
        }
        $user = request()->user();
        if ($user && $user->current_workspace_id) {
            return (string) $user->current_workspace_id;
        }

        return null;
    }
}
