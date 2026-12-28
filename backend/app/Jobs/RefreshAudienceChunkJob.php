<?php

namespace App\Jobs;

use App\Crm\Campagnes\GardePresse;
use App\Jobs\Concerns\RunsInWorkspace;
use App\Models\EmailAudience;
use App\Services\Audiences\AudienceBuilderService;
use App\Support\LectureParIndex;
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
 * Une plage d'identifiants, de `debut` compris à `fin` exclue (null : sans fin). `empreinte` : les critères au lancement.
 *
 * Queue dédiée : audiences-refresh (max 10 workers en prod).
 */
class RefreshAudienceChunkJob implements ShouldQueue
{
    use Batchable, Dispatchable, InteractsWithQueue, Queueable, RunsInWorkspace, SerializesModels;

    /** Une panne passagère du serveur (mémoire, verrou) ne doit pas laisser le segment incomplet : l'attente s'allonge à chaque essai. */
    public int $tries = 4;

    /** @var list<int> secondes */
    public array $backoff = [3, 10, 20];

    public int $timeout = 600;

    /** Hors du constructeur : une tâche mise en file par un code plus ancien, relue sans ces champs, prend ces valeurs au lieu d'échouer. */
    public int $debut = 0;

    public ?int $fin = null;

    public ?string $empreinte = null;

    public function __construct(
        public readonly int $audienceId,
        int $debut = 0,
        ?int $fin = null,
        ?string $empreinte = null,
    ) {
        [$this->debut, $this->fin, $this->empreinte] = [$debut, $fin, $empreinte];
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
        if ($this->perime()) {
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

    /** Lot annulé, retiré, ou déjà clos : ce morceau n'a plus rien à écrire, ses fiches sont dans un autre calcul ou ajoutées à la clôture. */
    private function perime(): bool
    {
        $lot = $this->batch();

        return $this->batchId !== null && ($lot === null || $lot->cancelled() || $lot->finished());
    }

    private function rafraichir(AudienceBuilderService $builder): void
    {
        $audience = EmailAudience::find($this->audienceId);
        if (! $audience) {
            Log::warning('RefreshAudienceChunkJob: audience missing', ['id' => $this->audienceId]);

            return;
        }

        try {
            // Critères changés depuis le lancement, ou tâche d'un code plus ancien (sans empreinte) : le calcul est refait.
            if ($this->batchId !== null && $this->empreinte !== AudienceBuilderService::empreinte($audience)) {
                $builder->refaire($audience, $this->batchId);

                return;
            }
            $criteria = is_array($audience->criteria) ? $audience->criteria : [];

            // Les fiches de la plage, lues par la clé primaire. On utilise une sub-query du builder pour respecter le DSL criteria.
            $companyQuery = $builder->buildPublicQuery($audience->workspace_id, $criteria);

            // Jamais OFFSET/LIMIT : une fiche sortie du segment entre deux
            // morceaux décalait les suivantes, et l'une d'elles n'était lue
            // par aucun.
            $companyIds = LectureParIndex::unSeulProcessus(fn (): array => $companyQuery
                ->where('companies.id', '>=', $this->debut)
                ->when($this->fin !== null, fn ($q) => $q->where('companies.id', '<', $this->fin))
                ->pluck('companies.id')
                ->map(static fn ($id): int => (int) $id)
                ->all());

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
            // tranches puis relancé ne laisse rien à moitié. Rejoué après
            // l'écriture, il double les lignes « fiche sans contact »
            // (`contact_id` NULL, hors unicité) : la clôture les retire.
            // Une plage a pu grossir depuis le découpage : lue par paquets.
            $lignes = LectureParIndex::unSeulProcessus(static fn (): array => array_merge(...array_map(
                static fn (array $ids): array => $builder->lignesMembres($audience, $ids),
                array_chunk($companyIds, 5000),
            )));
            // Verrou partagé (les tranches restent parallèles), puis relecture : un calcul relancé entre-temps a annulé ce lot.
            DB::transaction(function () use ($builder, $lignes): void {
                EmailAudience::whereKey($this->audienceId)->sharedLock()->first(['id']);
                if (! $this->perime()) {
                    $builder->insererMembres($lignes);
                }
            });
        } catch (\Throwable $e) {
            WaterfallSentry::capture(null, 'audience-refresh-chunk', $e);
            throw $e;  // re-throw pour que Horizon mark failed + retry
        }
    }
}
