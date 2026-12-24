<?php

namespace App\Console\Commands;

use App\Services\Audit\AuditHashChain;
use Illuminate\Console\Command;

/**
 * Pose un repère en fin de chaîne du journal des actions : UNE ligne ajoutée, aucune autre touchée. Il scelle l'état
 * présent des lignes d'avant ; il ne prouve rien de ce qui leur est arrivé avant lui.
 *
 * À LA MAIN seulement : jamais planifié, jamais lancé par la mise en ligne. Sans `--confirmer`, rien n'est écrit.
 */
class AuditPoserRepere extends Command
{
    protected $signature = 'audit:poser-repere {--confirmer : écrit le repère ; sans cette option, dit seulement ce qui serait fait}';

    protected $description = 'Ajoute en fin de chaîne un repère qui scelle l\'état présent du journal des actions (à la main)';

    public function handle(AuditHashChain $chaine): int
    {
        $pose = $this->option('confirmer') ? $chaine->poserRepere() : ['id' => null, 'bilan' => $chaine->controler()];
        $bilan = $pose['bilan'];

        if (! in_array($bilan['etat'], ['intacte', 'partielle'], true)) {
            $this->error("Repère refusé, état du journal : {$bilan['etat']}. Voir `audit:diagnostic`.");

            return self::FAILURE;
        }

        $this->line("Lignes couvertes : {$bilan['lignes']}, dont {$bilan['non_verifiables']} dont l'état d'avant le repère reste non prouvé.");
        $this->info($pose['id'] === null
            ? 'Rien n\'a été écrit. Relancer avec --confirmer pour poser le repère.'
            : "Repère posé : ligne n° {$pose['id']}.");

        return self::SUCCESS;
    }
}
