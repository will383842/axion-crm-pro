<?php

namespace App\Jobs;

use App\Crm\Joignabilite\Joignabilite;
use App\Crm\Joignabilite\RecalculCible;
use App\Exceptions\ErreurDeLaBase;
use App\Jobs\Concerns\RunsInWorkspace;
use App\Support\CodeErreurSql;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Recalcule la joignabilité des entreprises qu'un geste vient de toucher ({@see RecalculCible}). Rejouable. */
class RecalculerJoignabiliteJob implements ShouldBeEncrypted, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, RunsInWorkspace;

    public int $tries = 3;

    public int $timeout = 300;

    /** @param  list<string>  $valeurs */
    public function __construct(public readonly string $genre, public readonly array $valeurs) {}

    /** @return list<int> */
    public function backoff(): array
    {
        return [10, 120];
    }

    public function handle(): void
    {
        $ws = (string) $this->espaceDuJob();
        $this->inWorkspace($ws, function () use ($ws): void {
            $echec = null;
            try {
                $lots = array_chunk(DB::transaction(fn (): array => RecalculCible::trouver($ws, $this->genre, $this->valeurs)), 200);
                $univers = Joignabilite::universDe($ws);
            } catch (Throwable $e) {
                throw self::nettoyee($e);
            }
            foreach ($lots as $ids) {
                try {
                    Joignabilite::recalculerSeules($ws, $ids, $univers);
                } catch (Throwable $e) {
                    $echec = self::nettoyee($e);
                    // Au doute, interdite : l'essai suivant, ou la commande, rendra l'état juste.
                    Joignabilite::interdireAuDoute($ws, $ids);
                }
            }
            if ($echec !== null) {
                throw $echec;
            }
        });
    }

    /** Le message d'une erreur SQL cite des adresses, et `failed_jobs` le garderait. */
    private static function nettoyee(Throwable $e): ErreurDeLaBase
    {
        return new ErreurDeLaBase('Joignabilité : recalcul en échec (' . $e::class . ').', CodeErreurSql::de($e));
    }
}
