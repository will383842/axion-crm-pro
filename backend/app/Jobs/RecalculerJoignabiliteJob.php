<?php

namespace App\Jobs;

use App\Crm\Joignabilite\Joignabilite;
use App\Crm\Joignabilite\RecalculCible;
use App\Crm\Rgpd\EffacementCoordonneesFiches;
use App\Exceptions\ErreurDeLaBase;
use App\Jobs\Concerns\RunsInWorkspace;
use App\Support\CodeErreurSql;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Recalcule la joignabilité des entreprises qu'un geste vient de toucher ({@see RecalculCible}). Rejouable. */
class RecalculerJoignabiliteJob implements ShouldBeEncrypted, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, RunsInWorkspace;

    public int $tries = 3;

    public int $timeout = 300;

    /** Le genre d'un lot de fiches déjà cherchées. */
    public const DEJA_TROUVEES = 'lot';

    /** Fiches par tâche : au-delà, une tâche par lot, pour qu'une reprise ne refasse que le sien. */
    private const LOT = 200;

    /** @param  list<string>  $valeurs */
    public function __construct(public readonly string $genre, public readonly array $valeurs) {}

    /** @return list<int> */
    public function backoff(): array
    {
        return [10, 120];
    }

    public function handle(): void
    {
        $ws = $this->espaceDuJob();
        if ($ws === null) { // vaut partout : une tâche par espace, chacune dans le sien
            foreach (EffacementCoordonneesFiches::espaces() as $espace) {
                dispatch((new self($this->genre, $this->valeurs))->pourEspace($espace));
            }

            return;
        }
        $this->inWorkspace($ws, function () use ($ws): void {
            try {
                $lots = array_chunk(DB::transaction(fn (): array => RecalculCible::trouver($ws, $this->genre, $this->valeurs)), self::LOT);
            } catch (Throwable $e) {
                $this->genre === 'fiches' && self::interdire($ws, array_map(intval(...), $this->valeurs));
                throw self::nettoyee($e);
            }
            $echec = null;
            foreach ($lots as $ids) {
                try {
                    if (count($lots) > 1) {
                        dispatch((new self(self::DEJA_TROUVEES, array_map(strval(...), $ids)))->pourEspace($ws));
                    } else {
                        Joignabilite::recalculerSeules($ws, $ids, Joignabilite::universDe($ws));
                    }
                } catch (Throwable $e) {
                    $echec = self::nettoyee($e);
                    self::interdire($ws, $ids);
                }
            }
            if ($echec !== null) {
                throw $echec;
            }
        });
    }

    /**
     * Dernier essai perdu, y compris une tâche tuée net (délai, mémoire) que le `catch` de `handle()` ne voit pas :
     * les fiches connues se ferment, et le journal dit quoi relancer. Pas de nouvel envoi en file : la commande suffit.
     */
    public function failed(?Throwable $e = null): void
    {
        Log::error('Joignabilité : recalcul abandonné, relancer crm:joignabilite:calculer', ['genre' => $this->genre, 'valeurs' => count($this->valeurs), 'exception' => $e === null ? null : $e::class]);
        $ws = $this->espaceDuJob();
        if ($ws === null || ! in_array($this->genre, ['fiches', self::DEJA_TROUVEES], true)) {
            return;
        }
        try {
            $this->inWorkspace($ws, function () use ($ws): void {
                self::interdire($ws, array_map(intval(...), $this->valeurs));
            });
        } catch (Throwable $panne) {
            Log::error('Joignabilité : fiches ni recalculées ni fermées', ['fiches' => count($this->valeurs), 'exception' => $panne::class]);
        }
    }

    /**
     * Au doute, interdites : l'essai suivant, ou la commande, rendra l'état juste. Impossible aussi : dit au journal, les autres lots continuent.
     *
     * @param  list<int>  $ids
     */
    private static function interdire(string $ws, array $ids): void
    {
        try {
            Joignabilite::interdireAuDoute($ws, $ids);
        } catch (Throwable $e) {
            Log::error('Joignabilité : fiches ni recalculées ni fermées', ['fiches' => count($ids), 'exception' => $e::class]);
        }
    }

    /** Le message d'une erreur SQL cite des adresses, et `failed_jobs` le garderait. */
    private static function nettoyee(Throwable $e): ErreurDeLaBase
    {
        return new ErreurDeLaBase('Joignabilité : recalcul en échec (' . $e::class . ').', CodeErreurSql::de($e));
    }
}
