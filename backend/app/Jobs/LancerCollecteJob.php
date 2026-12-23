<?php

namespace App\Jobs;

use App\Crm\Collecte\LancementCollecte;
use App\Crm\Collecte\RegistreCollectes;
use App\Jobs\Concerns\RunsInWorkspace;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Throwable;

/**
 * V3-12 — exécute UNE collecte de la liste blanche (`LancementCollecte`) et clôt son passage.
 *
 * La commande part dans un processus à part : la durée maximale le tue proprement, sans tuer le worker.
 * L'interrupteur est relu au moment de partir. La sortie de la commande n'est ni gardée ni affichée.
 */
class LancerCollecteJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, RunsInWorkspace, SerializesModels;

    public int $tries = 1;

    public int $timeout = LancementCollecte::DUREE_MAX_S + 40;

    public function __construct(public readonly string $passageId, public readonly string $collecte) {}

    public function handle(): void
    {
        $espace = $this->espaceDuJob();
        // Réclame le passage : clos entre-temps (tenu pour mort), rien ne part.
        $pris = $this->inWorkspace($espace, fn (): int => $this->passageOuvert()->update(['debut_le' => now()->toIso8601String()]));
        if ($pris === 0) {
            return;
        }
        if (LancementCollecte::refus($this->collecte) !== null) {
            $this->clore('echec', 'interrupteur_ferme');

            return;
        }

        $debut = hrtime(true);
        $code = null;
        try {
            $commande = [PHP_BINARY, base_path('artisan'), ...LancementCollecte::LISTE[$this->collecte]['commande'], '--workspace=' . $espace];
            $code = Process::timeout(LancementCollecte::DUREE_MAX_S)->run($commande)->exitCode();
            $motif = $code === 0 ? null : 'code de sortie ' . $code;
        } catch (ProcessTimedOutException) {
            $motif = 'duree_max_depassee';
        } catch (Throwable $e) {
            report($e);
            $motif = 'exception ' . class_basename($e);
        }

        $this->clore($motif === null ? 'reussi' : 'echec', $motif, ['duree_ms' => (int) ((hrtime(true) - $debut) / 1_000_000)] + ($code === null ? [] : ['code_sortie' => $code]));
    }

    /** La file a tué ou abandonné le job : le passage ne reste pas « en cours ». */
    public function failed(?Throwable $e): void
    {
        $this->clore('echec', 'job_interrompu');
    }

    private function passageOuvert(): Builder
    {
        return DB::table('collecte_passages')->where('id', $this->passageId)->where('issue', 'en_cours');
    }

    /** @param array<string, int> $compteurs */
    private function clore(string $issue, ?string $motif, array $compteurs = []): void
    {
        $espace = $this->espaceDuJob();
        $this->inWorkspace($espace, fn (): int => $this->passageOuvert()->update([
            'fin_le' => DB::raw('GREATEST(now(), debut_le)'),
            'issue' => $issue,
            'motif_arret' => $motif,
            'compteurs' => json_encode(['duree_max_s' => LancementCollecte::DUREE_MAX_S] + $compteurs, JSON_THROW_ON_ERROR),
        ]));
        RegistreCollectes::battement(LancementCollecte::LISTE[$this->collecte]['systeme']);
        Cache::forget('collecte:vue:' . $espace);
    }
}
