<?php

namespace App\Console\Commands;

use App\Envoi\Depot\DepotSocle;
use App\Envoi\FeuVert\DecisionFeuVert;
use App\Envoi\FeuVert\ListeFeuVert;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** SEUL moyen d'éteindre le mode témoins : geste humain local, journalisé, refusé sans feu vert accordé et en vigueur. */
class EnvoiTemoinsOff extends Command
{
    protected $signature = 'envoi:temoins-off {workspace : identifiant du workspace} {--auteur= : qui demande}';

    protected $description = 'Éteint le mode témoins d\'un workspace (local, journalisé, feu vert accordé exigé, jamais par API)';

    public function handle(DepotSocle $depot, ListeFeuVert $liste): int
    {
        $ws = (string) $this->argument('workspace');
        if (! Str::isUuid($ws)) {
            $this->error('Identifiant de workspace invalide.');

            return self::FAILURE;
        }
        $auteur = (string) ($this->option('auteur') ?: get_current_user());
        // Sous le verrou des décisions : un retrait simultané passe avant (sortie refusée) ou après (il arrête l'envoi).
        $eteint = DB::transaction(function () use ($depot, $liste, $ws, $auteur): bool {
            DecisionFeuVert::verrouiller($ws);
            $decision = $liste->derniereDecision($ws);
            if ($decision === null || $decision['decision'] !== 'accorde') {
                return false;
            }
            $depot->eteindreTemoins($ws, $auteur, $decision['id']);

            return true;
        });
        if (! $eteint) {
            $this->error('Refusé : aucun feu vert accordé en vigueur pour ce workspace. Le mode témoins reste actif.');

            return self::FAILURE;
        }
        $this->warn('Mode témoins ÉTEINT pour ce workspace (journalisé).');

        return self::SUCCESS;
    }
}
