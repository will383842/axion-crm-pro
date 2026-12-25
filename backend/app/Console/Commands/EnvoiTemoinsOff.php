<?php

namespace App\Console\Commands;

use App\Envoi\Depot\DepotSocle;
use App\Envoi\FeuVert\CatalogueManuels;
use App\Envoi\FeuVert\DecisionFeuVert;
use App\Envoi\FeuVert\ListeFeuVert;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** SEUL moyen d'éteindre le mode témoins : geste humain local, journalisé, refusé sans feu vert en vigueur et témoins encore verts. Retour : `envoi:temoins-on`. */
class EnvoiTemoinsOff extends Command
{
    protected $signature = 'envoi:temoins-off {workspace : identifiant du workspace} {--auteur= : qui demande}';

    protected $description = 'Éteint le mode témoins d\'un workspace (local, journalisé, feu vert accordé et témoins encore verts exigés, jamais par API)';

    public function handle(DepotSocle $depot, ListeFeuVert $liste): int
    {
        $ws = (string) $this->argument('workspace');
        if (! Str::isUuid($ws)) {
            $this->error('Identifiant de workspace invalide.');

            return self::FAILURE;
        }
        $auteur = (string) ($this->option('auteur') ?: get_current_user());
        // Sous le verrou des décisions : un retrait simultané passe avant (sortie refusée) ou après (il arrête l'envoi).
        $motifs = DB::transaction(function () use ($depot, $liste, $ws, $auteur): array {
            DecisionFeuVert::verrouiller($ws);
            $motifs = $liste->motifsDeNePasSortirDesTemoins($ws);
            if ($motifs === []) {
                $depot->eteindreTemoins($ws, $auteur, $liste->derniereDecision($ws)['id'] ?? null);
            }

            return $motifs;
        });
        if ($motifs !== []) {
            $this->error('Refusé, rien n’est changé :');
            foreach ($motifs as $m) {
                $this->error('- ' . match ($m) {
                    'feu_vert_non_accorde' => 'aucun feu vert accordé en vigueur pour cet espace.',
                    'feu_vert_anterieur_au_retour' => 'le feu vert date d’avant le dernier retour aux témoins. En accorder un nouveau à l’écran « Feu vert ».',
                    default => $m . ' n’est plus vert (' . CatalogueManuels::POINTS[$m]['libelle'] . ').',
                });
            }

            return self::FAILURE;
        }
        $this->warn('Mode témoins ÉTEINT pour ce workspace (journalisé).');

        return self::SUCCESS;
    }
}
