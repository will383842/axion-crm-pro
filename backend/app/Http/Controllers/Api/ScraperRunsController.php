<?php

namespace App\Http\Controllers\Api;

use App\Crm\Scraping\LibellesPassages;
use App\Crm\Scraping\RelancePassage;
use App\Events\ScraperRunCancelled;
use App\Jobs\DispatchScrapeJob;
use App\Jobs\LaunchZoneScrapingJob;
use App\Models\ScraperRun;
use App\Support\CelluleCsv;
use App\Support\ChiffreLent;
use App\Support\FichierCsv;
use App\Support\MasquageCoordonnees;
use App\Support\PageDeListe;
use App\Support\PanneSansCoordonnee;
use App\Support\PlafondExport;
use App\Support\TotalListe;
use App\Support\TracePanne;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\StreamedResponse;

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

        if (! $this->statutPermis($r)) {
            return response()->json(['message' => 'État de passage inconnu.'], 422);
        }

        try {
            $workspaceId = $this->workspaceIdOrNull();
            $query = $this->selection($r, $workspaceId);
            // Lot 3 (2026-10-02) — « journaux de collecte : 6,6 s ». La page
            // (25 lignes, index `idx_runs_workspace_started`) coûte 5 ms ; le
            // `count(*)` parcourt 7,6 M d'entrées d'index : il vient d'un cache
            // DATÉ (`TotalListe`). Les lignes sont toujours lues, et un total
            // qu'elles contredisent est rendu `null` (`PageDeListe`).
            $parPage = min(100, max(1, (int) $r->query('per_page', 25)));
            $brutPage = $r->query('page');
            $numero = is_numeric($brutPage) ? min(1_000_000, max(1, (int) $brutPage)) : 1;
            $base = $query->toBase();
            $compte = $workspaceId !== null
                ? TotalListe::date($base, $workspaceId)
                : ['total' => $base->getCountForPagination(), 'calcule_le' => null, 'a_relire' => false];
            $lues = $this->charger($this->identifiants($query, ($numero - 1) * $parPage, $parPage + 1));
            $meta = PageDeListe::meta($compte, $numero, $parPage, $lues->count());
            if ($workspaceId !== null && $meta['total'] === null && $compte['total'] !== null) {
                TotalListe::recompterApres($base, $workspaceId);
            }

            $comptes = $workspaceId === null ? ['valeur' => null, 'calcule_le' => null, 'a_relire' => false] : $this->comptesParStatut($workspaceId);
            $meta['par_statut'] = $comptes['valeur'];
            $meta['par_statut_calcule_le'] = $comptes['calcule_le'];
            $meta['a_relire'] = $meta['a_relire'] || $comptes['a_relire'];

            return $this->ok(['data' => MasquageCoordonnees::masquerSiRequis($lues->take($parPage)->values()->all()), 'meta' => $meta]);
        } catch (\Throwable $e) {
            PanneSansCoordonnee::journaliser('scraper-runs.index failed', $e);

            return $this->ok(['data' => [], 'meta' => ['total' => null], 'degraded' => true]);
        }
    }

    /**
     * Export CSV de la sélection affichée, dans le même ordre. Plafonné et écrit par lots comme les autres exports.
     *
     * @OA\Get(path="/scraper-runs/export", tags={"Scraping"}, summary="Export CSV des passages",
     *     security={{"sanctumCookie":{}}},
     *
     *     @OA\Response(response=200, description="OK"))
     */
    public function export(Request $r): StreamedResponse|JsonResponse
    {
        $espace = $this->workspaceIdOrNull();
        abort_if($espace === null, 403, 'Aucun espace de travail courant.');
        if (! $this->statutPermis($r)) {
            return response()->json(['message' => 'État de passage inconnu.'], 422);
        }
        $plafond = PlafondExport::lignes();
        $titres = ['Numéro', 'Source', 'Département', 'État', 'Démarré le', 'Terminé le', 'Enregistré le', 'Durée (ms)', 'Erreur'];
        $selection = $this->selection($r, $espace);

        return FichierCsv::preparer($espace, 'passages-' . now()->format('Y-m-d') . '.csv', function ($out) use ($selection, $plafond, $titres): void {
            fputcsv($out, $titres);
            // Une ligne de plus que le plafond : seul moyen de savoir que le fichier est coupé.
            $ids = $this->identifiants($selection, 0, $plafond + 1);
            foreach (array_chunk(array_slice($ids, 0, $plafond), 1000) as $lot) {
                foreach (MasquageCoordonnees::masquerSiRequis($this->charger($lot)) as $run) {
                    $payload = is_array($run->request_payload) ? $run->request_payload : [];
                    fputcsv($out, CelluleCsv::ligne([
                        $run->id,
                        LibellesPassages::source((string) $run->source),
                        is_scalar($payload['department'] ?? null) ? (string) $payload['department'] : '',
                        LibellesPassages::statut((string) $run->status),
                        self::dateCsv($run->started_at),
                        self::dateCsv($run->finished_at),
                        self::dateCsv($run->created_at),
                        $run->latency_ms,
                        mb_substr((string) preg_replace('/\s+/u', ' ', (string) $run->error), 0, 200),
                    ]));
                }
                FichierCsv::respirer();
            }
            if (count($ids) > $plafond) {
                PlafondExport::ecrireAvertissement($out, count($titres));
            }
        }, PlafondExport::entetes());
    }

    private static function dateCsv(?\DateTimeInterface $date): string
    {
        return $date === null ? '' : Carbon::instance($date)->setTimezone('Europe/Paris')->format('d/m/Y H:i');
    }

    /** Au-delà de ce nombre de passages, compter par état relit une table de plusieurs Go : on le refait moins souvent. */
    private const GRANDE_BASE = 200_000;

    private function statutPermis(Request $r): bool
    {
        $statut = $r->query('statut');

        return ! $r->filled('statut') || (is_string($statut) && isset(LibellesPassages::STATUTS[$statut]));
    }

    /**
     * Les passages demandés (`statut`, `q`), sans ordre ni page : la même sélection pour la liste, son total et l'export.
     *
     * @return Builder<ScraperRun>
     */
    private function selection(Request $r, ?string $espace): Builder
    {
        $query = ScraperRun::query();
        if ($espace !== null) {
            $query->where('workspace_id', $espace);
        }
        $statut = $r->query('statut');
        if (is_string($statut) && $statut !== '') {
            $query->where('status', $statut);
        }
        $q = $r->query('q');
        $q = is_string($q) ? mb_substr(trim($q), 0, 100) : '';
        if ($q === '') {
            return $query;
        }
        // Cinq chiffres ou plus : un numéro de passage, lu par la clé primaire.
        if (preg_match('/^\d{5,}$/', $q) === 1) {
            return strlen($q) > 18 ? $query->whereRaw('1 = 0') : $query->where('id', (int) $q);
        }

        return $query->where(function (Builder $w) use ($q): void {
            $motif = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q) . '%';
            $w->whereRaw("source ILIKE ? ESCAPE '!'", [$motif]);
            if (($codes = LibellesPassages::codesDe($q)) !== []) {
                $w->orWhereIn('source', $codes);
            }
            if (preg_match('/^(\d{1,3}|2[ab])$/i', $q) === 1) {
                $w->orWhereRaw("request_payload->>'department' = ?", [strtoupper($q)]);
            }
            if (ctype_digit($q)) {
                $w->orWhere('id', (int) $q);
            }
        });
    }

    /**
     * Les identifiants d'une page, du plus récent au plus ancien : heure de départ, sinon date d'enregistrement.
     *
     * Trier d'un bloc sur `COALESCE(started_at, created_at)` relirait toute la table (aucun index ne porte cette expression). On lit donc
     * deux listes déjà courtes, puis on les fusionne : les passages démarrés par `idx_runs_workspace_started`, et ceux sans heure de départ.
     *
     * @param  Builder<ScraperRun>  $selection
     * @return list<int>
     */
    private function identifiants(Builder $selection, int $debut, int $nombre): array
    {
        $branche = static fn (string $date, bool $demarre) => (clone $selection)->toBase()->select('id')->selectRaw("{$date} AS moment")
            ->whereNull('started_at', 'and', $demarre)->orderByDesc($date)->orderByDesc('id')->limit($debut + $nombre);

        return DB::query()->fromSub($branche('started_at', true)->unionAll($branche('created_at', false)), 'passages')
            ->orderByDesc('moment')->orderByDesc('id')->offset($debut)->limit($nombre)
            ->pluck('id')->map(static fn ($id): int => (int) $id)->pipe(static fn ($ids): array => array_values($ids->all()));
    }

    /**
     * @param  list<int>  $ids
     * @return Collection<int, ScraperRun> dans l'ordre des identifiants
     */
    private function charger(array $ids): Collection
    {
        $rang = array_flip($ids);

        return ScraperRun::query()->whereIn('id', $ids)->get()
            ->each(static fn (ScraperRun $run) => $run->setAttribute('source_libelle', LibellesPassages::source((string) $run->source))
                ->setAttribute('relancable', RelancePassage::refusDeLaLigne($run) === null))
            ->sortBy(static fn (ScraperRun $run): int => $rang[$run->id])->values();
    }

    /**
     * Le nombre de passages par état, sur tout l'espace. Jamais attendu par l'écran (`ChiffreLent`) : null tant qu'il n'est pas connu.
     *
     * @return array{valeur: ?array<string, int>, calcule_le: ?string, a_relire: bool}
     */
    private function comptesParStatut(string $espace): array
    {
        $connus = Cache::get(self::cleComptes($espace));
        $grande = is_array($connus) && array_sum($connus) > self::GRANDE_BASE;
        $lu = ChiffreLent::lireDate(self::cleComptes($espace), $espace, $grande ? 1800 : self::COMPTES_FRAIS_S, self::calculComptes($espace));

        return ['valeur' => is_array($lu['valeur']) ? $lu['valeur'] : null, 'calcule_le' => $lu['calcule_le'], 'a_relire' => $lu['a_relire']];
    }

    private const COMPTES_FRAIS_S = 60;

    /** @return Closure(): array<string, int> */
    private static function calculComptes(string $espace): Closure
    {
        return static function () use ($espace): array {
            $lignes = DB::table('scraper_runs')->where('workspace_id', $espace)->groupBy('status')->selectRaw('status, count(*) AS n')->pluck('n', 'status');

            return array_map(static fn (string $s): int => (int) ($lignes[$s] ?? 0), array_combine(array_keys(LibellesPassages::STATUTS), array_keys(LibellesPassages::STATUTS)));
        };
    }

    /** Les comptes par état, pour le réchauffage : même calcul et même clé que la liste. */
    public static function rechaufferComptes(string $espace): bool
    {
        return ChiffreLent::rechaufferOuEchouer(self::cleComptes($espace), $espace, self::COMPTES_FRAIS_S, self::calculComptes($espace));
    }

    private static function cleComptes(string $espace): string
    {
        return 'crm:passages:par-statut:v1:' . $espace;
    }

    /** Un geste vient de changer un état : sur une base ordinaire les comptes sont refaits aussitôt ; sur une très grande, ils gardent leur date. */
    private function oublierComptes(string $espace): void
    {
        $connus = Cache::get(self::cleComptes($espace));
        if (is_array($connus) && array_sum($connus) <= self::GRANDE_BASE) {
            ChiffreLent::oublier(self::cleComptes($espace));
            TotalListe::oublier($espace);
        }
    }

    /** Le total de la liste, pour le réchauffage : même requête et même clé que `index()`. */
    public static function rechaufferTotal(string $workspaceId): bool
    {
        return TotalListe::rechauffer(ScraperRun::query()->where('workspace_id', $workspaceId)->toBase(), $workspaceId);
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

        return $this->ok(MasquageCoordonnees::masquerSiRequis($run));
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
        $this->oublierComptes((string) $run->workspace_id);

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
                ...TracePanne::de($e),
            ]);
        }

        // Broadcast pour rafraîchir l'UI temps réel.
        event(new ScraperRunCancelled(
            workspaceId: (string) $run->workspace_id,
            scraperRunId: (int) $run->id,
            reason: 'manual_cancel',
        ));

        return $this->ok(MasquageCoordonnees::masquerSiRequis($run->fresh()));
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

        $refus = RelancePassage::refus($run);
        if ($refus !== null) {
            return response()->json(['error' => 'non_relancable', 'message' => $refus, 'status' => $run->status], 422);
        }
        try {
            $newRun = RelancePassage::lancer($run);
        } catch (\Throwable $e) {
            PanneSansCoordonnee::journaliser('scraper-runs.retry failed', $e);

            return response()->json(['error' => 'mise_en_file_impossible', 'message' => 'Le passage n’a pas pu être relancé : la file de travail ne répond pas. Réessayez dans quelques minutes.'], 503);
        } finally {
            $this->oublierComptes((string) $run->workspace_id);
        }

        return response()->json(MasquageCoordonnees::masquerSiRequis($newRun), 201);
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
