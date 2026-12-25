<?php

namespace App\Console\Commands;

use App\Envoi\Chauffe\LeveePauses;
use App\Envoi\Restauration\ReouvertureTemoins;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/** Après un rattrapage, sans feu vert : rouvre le serveur aux SEULS essais aux témoins. Geste humain local, journalisé, rejouable. Jamais planifié, jamais une route. */
class EnvoiRestaurationFileVide extends Command
{
    protected $signature = 'envoi:restauration-file-vide {workspace : identifiant du workspace} {--auteur= : qui atteste (obligatoire)} {--motif= : comment la file a été vérifiée, 10 à 500 caractères, sans adresse (obligatoire)} {--file-vide : atteste que la file du serveur d’envoi est vide ; sans elle, vérifie seulement}';

    protected $description = 'Après un rattrapage, rouvre le serveur d\'envoi aux seuls essais aux témoins, si sa file est attestée vide (local, journalisé, jamais par API)';

    public function handle(ReouvertureTemoins $reouverture): int
    {
        $ws = strtolower((string) $this->argument('workspace')); // la RLS compare du texte
        if (! Str::isUuid($ws) || ! DB::table('workspaces')->where('id', $ws)->whereNull('deleted_at')->exists()) {
            $this->error('Workspace inconnu ou identifiant invalide. Rien n’est changé.');

            return self::FAILURE;
        }
        try {
            [$auteur, $motif] = LeveePauses::valider((string) $this->option('auteur'), (string) $this->option('motif'));
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage() . ' Rien n’est changé.');

            return self::FAILURE;
        }
        $bilan = $reouverture->executer($ws, $auteur, $motif, (bool) $this->option('file-vide'));
        if ($bilan['ouvert']) {
            $this->info('Serveur ouvert aux SEULS essais aux témoins (journalisé) : envoi:temoins-envoyer. Tout autre message reste en pause jusqu’au feu vert, puis envoi:reprendre.');
            $this->warn('Tout arrêt, d’où qu’il vienne, referme : il faudra vérifier la file et relancer cette commande.');

            return self::SUCCESS;
        }
        foreach ($bilan['motifs'] as $m) {
            $this->error("REFUSÉ : {$m}.");
        }
        if ($bilan['motifs'] === []) {
            $this->warn(($bilan['file_mesuree'] ? 'Le serveur mesure une file vide.' : 'Le serveur ne mesure pas sa file : la regarder sur le serveur même.') . ' Rien d’autre ne s’oppose à la réouverture. File vérifiée vide : relancer avec --file-vide.');
        }
        $this->line('Rien n’est ouvert.');

        return self::FAILURE;
    }
}
