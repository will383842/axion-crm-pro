<?php

namespace App\Jobs;

use App\Crm\SuiviBoites\ReleveSuivi;
use App\Jobs\Concerns\RunsInWorkspace;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

/** Lit UNE boîte reliée, une fois. La charge ne porte que des identifiants : ni adresse, ni mot de passe. Aucun nouvel essai. */
class ReleverBoiteSuivieJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, RunsInWorkspace;

    public int $tries = 1;

    public int $timeout = 300;

    public function __construct(public readonly string $userId, public readonly string $boiteId) {}

    public function handle(ReleveSuivi $releve): void
    {
        $ws = $this->espaceDuJob();
        try {
            $this->inWorkspace($ws, fn (): string => $releve->relever((string) $ws, $this->userId, $this->boiteId));
        } catch (\Throwable $e) {
            // La classe seule : le message d'une erreur SQL peut citer une adresse, et `failed_jobs` le garderait.
            Log::error('suivi_boites : lecture interrompue.', ['boite_id' => $this->boiteId, 'exception' => $e::class]);
        }
    }
}
