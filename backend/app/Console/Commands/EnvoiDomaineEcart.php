<?php

namespace App\Console\Commands;

use App\Envoi\Depot\DepotSocle;
use App\Envoi\FeuVert\DecisionFeuVert;
use App\Envoi\FeuVert\JugementDomaines;
use App\Support\WorkspaceContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Met un domaine d'envoi à l'écart, ou le remet. Commande LOCALE, notée au journal (ajout seul) : rien n'est supprimé, aucun réglage ne change.
 * Remis, le domaine n'envoie que si ses propres contrôles sont bons ({@see JugementDomaines}).
 */
class EnvoiDomaineEcart extends Command
{
    protected $signature = 'envoi:domaine-ecart {workspace : identifiant du workspace} {domaine : domaine d\'envoi} {--remettre : le remettre en service} {--auteur= : qui agit} {--motif= : pourquoi}';

    protected $description = 'Met un domaine d\'envoi à l\'écart sans arrêter les autres, ou le remet (local, journalisé)';

    public function handle(JugementDomaines $jugement, DepotSocle $depot): int
    {
        $ws = (string) $this->argument('workspace');
        $domaine = mb_strtolower(trim((string) $this->argument('domaine')));
        $ecarter = ! $this->option('remettre');
        if (! Str::isUuid($ws)) {
            $this->error('Identifiant de workspace invalide.');

            return self::FAILURE;
        }

        return WorkspaceContext::run($ws, fn (): int => DB::transaction(function () use ($ws, $domaine, $ecarter, $jugement, $depot): int {
            DecisionFeuVert::verrouiller($ws); // deux gestes simultanés : le second relit l'état laissé par le premier
            if (! DB::table('envoi_domaines')->where('workspace_id', $ws)->whereRaw('lower(nom) = ?', [$domaine])->exists()) {
                $this->error('Domaine inconnu pour cet espace : rien n’est changé.');

                return self::FAILURE;
            }
            if (in_array($domaine, $jugement->aLEcart($ws), true) === $ecarter) {
                $this->info($ecarter ? 'Déjà à l’écart : rien n’est changé.' : 'Déjà en service : rien n’est changé.');

                return self::SUCCESS;
            }
            $depot->journaliser($ws, JugementDomaines::COMMANDE_ECART, (string) ($this->option('auteur') ?: get_current_user()), [
                'domaine' => $domaine, 'ecarte' => $ecarter, 'motif' => mb_substr((string) $this->option('motif'), 0, 200),
            ]);
            $this->warn($ecarter
                ? "{$domaine} est à l’écart : plus aucun nouveau message n’en part, les autres domaines continuent. Les messages déjà remis au serveur d’envoi ne sont pas rappelés (pour tout arrêter : envoi:tout-arreter)."
                : "{$domaine} est remis en service : il enverra dès que ses propres contrôles seront bons.");

            return self::SUCCESS;
        }));
    }
}
