<?php

namespace App\Jobs;

use App\Crm\Campagnes\GardePresse;
use App\Jobs\Concerns\RunsInWorkspace;
use App\Models\Company;
use App\Models\EmailAudience;
use App\Services\Audiences\AudienceBuilderService;
use App\Support\WaterfallSentry;
use Illuminate\Bus\Batchable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Sprint H5 — Job de refresh d'un chunk de companies pour une audience donnée.
 *
 * Dispatched par AudienceBuilderService::refresh() via Bus::batch() pour audiences
 * > 5000 companies. Idempotent : INSERT ... ON CONFLICT DO NOTHING.
 *
 * Queue dédiée : audiences-refresh (max 10 workers en prod).
 */
class RefreshAudienceChunkJob implements ShouldQueue
{
    use Batchable, Dispatchable, InteractsWithQueue, Queueable, RunsInWorkspace, SerializesModels;

    public int $tries = 2;

    public int $timeout = 600;

    public function __construct(
        public readonly int $audienceId,
        public readonly int $offset,
        public readonly int $limit,
    ) {
        $this->onQueue('audiences-refresh');
    }

    /**
     * 🔴 CONSTAT B11-002 / B17-010. Ce job INSERE dans `audience_members`,
     * table scopee, et lit `contacts` par une requete brute qui ne porte
     * AUCUN filtre `workspace_id` (ligne « DB::table('contacts') » plus bas) :
     * seule l'appartenance des `company_id` la retient. `Queue::looping`
     * efface le contexte entre deux jobs, et celui-ci ne le reposait pas.
     * Le corps s'execute desormais sous l'espace de son audience.
     */
    public function handle(AudienceBuilderService $builder): void
    {
        if ($this->batch()?->cancelled()) {
            return;
        }

        $espace = $this->espaceDuJob() ?? $this->espaceDepuisLaLigne('email_audiences', $this->audienceId);

        if ($espace === null) {
            Log::warning('RefreshAudienceChunkJob: aucun espace de travail — chunk abandonne (constat B11-002)', [
                'audience_id' => $this->audienceId,
            ]);

            return;
        }

        $this->inWorkspace($espace, fn () => $this->rafraichir($builder));
    }

    private function rafraichir(AudienceBuilderService $builder): void
    {
        $audience = EmailAudience::find($this->audienceId);
        if (! $audience) {
            Log::warning('RefreshAudienceChunkJob: audience missing', ['id' => $this->audienceId]);

            return;
        }

        try {
            $criteria = is_array($audience->criteria) ? $audience->criteria : [];

            // Récupère le chunk de company IDs (offset+limit sur companies workspace)
            // On utilise une sub-query du builder pour respecter le DSL criteria.
            $companyQuery = $builder->buildPublicQuery($audience->workspace_id, $criteria);

            // ORDER BY obligatoire (2026-10-02) : sans lui, OFFSET/LIMIT ne
            // découpe pas un ordre STABLE. Les lots tournent en parallèle et
            // Postgres peut lire la table dans un ordre différent d'une requête
            // à l'autre (balayages synchronisés, plans parallèles) : des fiches
            // tombaient dans deux lots, d'autres dans aucun.
            $companyIds = $companyQuery
                ->select('companies.id')
                ->reorder('companies.id')
                ->skip($this->offset)
                ->take($this->limit)
                ->pluck('id')
                ->all();

            if (empty($companyIds)) {
                return;
            }

            // Une seule définition des membres, partagée avec `refresh()`
            // (`AudienceBuilderService::lignesMembres`) : jamais un
            // journaliste hors d'une audience presse (`GardePresse`), et dans
            // une audience presse, les seules adresses de provenance fiable.
            // Insertion par tranches (`insererMembres`) : un lot de 5 000 fiches
            // peut dépasser 13 107 personnes, donc les 65 535 paramètres
            // qu'accepte Postgres pour une seule requête. Les tranches d'un
            // même lot forment UNE transaction : un job tué entre deux
            // tranches puis relancé ne laisse rien à moitié — les lignes
            // « fiche sans contact » (`contact_id` NULL) échappent à
            // l'unicité, elles seraient sinon insérées deux fois.
            $lignes = $builder->lignesMembres($audience, array_map(static fn ($id): int => (int) $id, $companyIds));
            // Verrou partagé (les tranches restent parallèles), puis relecture : un calcul relancé entre-temps a annulé ce lot.
            DB::transaction(function () use ($builder, $lignes): void {
                EmailAudience::whereKey($this->audienceId)->sharedLock()->first(['id']);
                if (! $this->batch()?->cancelled()) {
                    $builder->insererMembres($lignes);
                }
            });
        } catch (\Throwable $e) {
            WaterfallSentry::capture(null, 'audience-refresh-chunk', $e);
            throw $e;  // re-throw pour que Horizon mark failed + retry
        }
    }
}
