<?php

namespace App\Console\Commands;

use App\Models\EmailAudience;
use App\Services\Audiences\AudienceBuilderService;
use App\Support\WorkspaceContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Refresh quotidien de toutes les audiences actives avec auto_refresh=true.
 * Schedulé via routes/console.php à 04:00 UTC.
 *
 * 🔴 LOT 3 (2026-10-02) — « Dernier rafraîchissement : jamais ».
 *
 * La tâche tourne bien chaque nuit (journal du planificateur, code de sortie
 * 0) — et n'avait JAMAIS rafraîchi une seule audience. `email_audiences` porte
 * `FORCE ROW LEVEL SECURITY` ; la commande interrogeait la table SANS contexte
 * d'espace, sous le rôle applicatif `axion_app` : la RLS rendait ZÉRO ligne,
 * la commande annonçait « Refresh 0 audience(s) » et sortait en succès. Les
 * trois audiences de production (« Prospects contactables » : 676 membres
 * figés depuis le 14 juillet) portaient `refreshed_at = NULL`.
 *
 * On parcourt désormais les espaces (table `workspaces`, hors RLS) et on
 * rafraîchit les audiences de chacun SOUS SON CONTEXTE (`WorkspaceContext::run`),
 * comme `crm:recalculer-quality-score`.
 *
 * RATTRAPAGE (08:30, `--non-rafraichis-depuis=20`) : seulement les segments que la nuit a manqués. Le verrou de
 * session Postgres interdit deux passages en même temps, et se rend seul si le processus est tué.
 */
class AudiencesFullRefreshCommand extends Command
{
    protected $signature = 'audiences:full-refresh
        {--workspace= : Limiter à un workspace UUID}
        {--audience= : Limiter à une audience ID}
        {--non-rafraichis-depuis= : Seulement les segments non rafraîchis depuis plus de N heures (ou jamais)}';

    private const VERROU = 'audiences:full-refresh';

    protected $description = 'Refresh tous les audience_members pour les audiences actives + auto_refresh';

    public function handle(AudienceBuilderService $builder): int
    {
        $heures = $this->option('non-rafraichis-depuis');
        if ($heures !== null && preg_match('/^[1-9]\d{0,3}$/', (string) $heures) !== 1) {
            $this->error('Option invalide : --non-rafraichis-depuis attend un nombre d\'heures.');

            return self::FAILURE;
        }
        if (! (bool) DB::selectOne('SELECT pg_try_advisory_lock(hashtext(?)) AS ok', [self::VERROU])->ok) {
            $this->warn('Une mise à jour des segments est déjà en cours : ce passage ne fait rien.');
            Log::warning('audiences:full-refresh : passage sauté, une mise à jour est déjà en cours.');

            return self::SUCCESS;
        }
        try {
            return $this->rafraichir($builder, $heures === null ? null : (int) $heures);
        } finally {
            DB::select('SELECT pg_advisory_unlock(hashtext(?))', [self::VERROU]);
        }
    }

    private function rafraichir(AudienceBuilderService $builder, ?int $heures): int
    {
        // Les espaces à la corbeille n'ont plus d'audience à tenir à jour.
        $espaces = DB::table('workspaces')->whereNull('deleted_at')->orderBy('id')->pluck('id')
            ->map(static fn ($id): string => (string) $id);
        if ($ws = $this->option('workspace')) {
            $espaces = $espaces->filter(static fn (string $id): bool => $id === (string) $ws);
        }

        $ok = 0;
        $failed = 0;
        $vues = 0;

        foreach ($espaces as $espace) {
            WorkspaceContext::run($espace, function () use ($builder, $espace, $heures, &$ok, &$failed, &$vues): void {
                $query = EmailAudience::query()
                    ->where('workspace_id', $espace)
                    ->where('is_active', true)
                    ->where('auto_refresh', true)
                    ->whereNull('deleted_at');

                if ($id = $this->option('audience')) {
                    $query->where('id', (int) $id);
                }

                if ($heures !== null) {
                    $query->where(static fn ($q) => $q->whereNull('refreshed_at')->orWhere('refreshed_at', '<', now()->subHours($heures)));
                }

                foreach ($query->get() as $audience) {
                    if ($heures !== null && self::calculEnCours((int) $audience->id, $heures)) {
                        continue;
                    }
                    $vues++;
                    try {
                        $builder->refresh($audience);
                        $ok++;
                        $this->line(" ✓ #{$audience->id} {$audience->name} → {$audience->fresh()->member_count} membres");
                    } catch (\Throwable $e) {
                        $failed++;
                        $this->error(" ✗ #{$audience->id} {$audience->name} : {$e->getMessage()}");
                        Log::error('audiences:full-refresh — echec', ['audience_id' => $audience->id, 'exception' => $e->getMessage()]);
                    }
                }
            });
        }

        $this->info("Audiences vues : {$vues} · rafraîchies : {$ok} · en échec : {$failed}");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Un grand segment se calcule en lot dans la file, APRÈS la fin de la commande, `refreshed_at` vide : ne pas le relancer.
     * Un lot dont il ne reste que des tâches en échec est fini ; un lot plus vieux que la limite est abandonné.
     */
    private static function calculEnCours(int $audienceId, int $heures): bool
    {
        return DB::table('job_batches')
            ->where('name', "audience-refresh-{$audienceId}")
            ->whereNull('finished_at')->whereNull('cancelled_at')
            ->whereColumn('pending_jobs', '>', 'failed_jobs')
            ->where('created_at', '>', now()->subHours($heures)->getTimestamp())
            ->exists();
    }
}
