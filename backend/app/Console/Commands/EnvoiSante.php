<?php

namespace App\Console\Commands;

use App\Envoi\Contrat\SanteServeur;
use App\Envoi\Contrat\SanteTemoins;
use App\Envoi\Contrat\ServeurEnvoi;
use App\Envoi\FeuVert\RaisonsDeRetenue;
use App\Envoi\Serveur\PauseServeur;
use App\Support\WorkspaceContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Battement de l'homme mort (INF-025) : appelle `sante()` du serveur d'envoi. Planifié toutes les 5 minutes ;
 * si le planificateur s'arrête, 15 minutes plus tard toutes les files passent en pause.
 */
class EnvoiSante extends Command
{
    protected $signature = 'envoi:sante';

    protected $description = 'Sonde la santé du serveur d’envoi (battement de l’homme mort, INF-025)';

    /**
     * `sante()` est interrogée DANS le contexte de chaque espace qui porte un adaptateur réel (lecture par
     * `envoi_couples_reels_portes()`, sans contexte) : hors contexte l'aiguilleur ne voit aucun adaptateur actif et répondrait toujours KO.
     * Un seul KO ⇒ échec. Aucun espace ⇒ un seul appel hors contexte, comme avant.
     */
    public function handle(ServeurEnvoi $serveur, RaisonsDeRetenue $raisons, PauseServeur $pause): int
    {
        $espaces = array_values(array_unique(array_map(
            static fn ($l): string => (string) $l->workspace_id,
            DB::select('SELECT workspace_id FROM envoi_couples_reels_portes()'),
        )));
        if ($espaces === []) {
            return $this->afficher($serveur->sante(), null) ? self::SUCCESS : self::FAILURE;
        }
        $tousOk = true;
        foreach ($espaces as $ws) {
            $s = WorkspaceContext::run($ws, function () use ($serveur): SanteServeur {
                $s = $serveur->sante();

                return ! $s->ok && $serveur instanceof SanteTemoins ? $serveur->santeAvantFeuVert() : $s; // journées de témoins : le battement est nécessaire avant le feu vert
            });
            $tousOk = $this->afficher($s, $ws) && $tousOk;
            // Le battement ne change pas : ces lignes disent seulement pourquoi rien ne part.
            foreach ($s->ok ? [] : $raisons->pour($ws, ['auto.batterie_fraiche']) as $raison) {
                $this->line('  - ' . $raison);
            }
            try {
                $consigne = $pause->consigne($ws);
            } catch (Throwable $e) { // une lecture en panne ne doit pas priver les autres espaces de leur sonde
                Log::error('envoi.consigne_pause_illisible', ['workspace_id' => $ws, 'erreur' => $e::class]);
                $consigne = 'état de la pause du serveur illisible (voir le journal).';
            }
            $consigne === null || $this->warn('  - ' . $consigne);
        }

        return $tousOk ? self::SUCCESS : self::FAILURE;
    }

    private function afficher(SanteServeur $s, ?string $ws): bool
    {
        $this->line(($s->ok ? 'OK' : 'KO') . ($ws === null ? '' : ' [' . substr($ws, 0, 8) . ']') . ' : ' . $s->detail);

        return $s->ok;
    }
}
