<?php

namespace App\Console\Commands;

use App\Crm\Collecte\PreparationAllumage;
use Illuminate\Console\Command;

/**
 * AVANT D'ALLUMER UNE COLLECTE : ce qui est prêt, ce qui manque (`PreparationAllumage`). LECTURE SEULE : n'allume rien, n'écrit rien.
 *
 * Code de sortie : avec `--interrupteur`, 1 si celui-là n'est pas prêt ; sinon, 1 si un interrupteur DÉJÀ ALLUMÉ n'est pas prêt.
 */
class CrmCollecteVerifierAvantAllumage extends Command
{
    protected $signature = 'crm:collecte:verifier-avant-allumage
                            {--interrupteur= : Un seul interrupteur, par le nom de sa variable (COLLECTE_SITES_PLANIFIEE…)}';

    protected $description = 'Dit, pour chaque interrupteur de collecte, s\'il est prêt et ce qui manque. Lecture seule.';

    public function handle(PreparationAllumage $preparation): int
    {
        $seul = $this->option('interrupteur');
        if ($seul !== null && ! isset(PreparationAllumage::INTERRUPTEURS[$seul])) {
            $this->error('Interrupteur inconnu. Valeurs admises : ' . implode(', ', array_keys(PreparationAllumage::INTERRUPTEURS)) . '.');

            return self::INVALID;
        }

        $code = self::SUCCESS;
        foreach ($preparation->etats($seul) as $etat) {
            $pret = $etat['manques'] === [];
            $this->line("{$etat['variable']} : " . ($etat['allume'] ? 'ALLUMÉ' : 'éteint') . ', ' . ($pret ? 'PRÊT' : 'PAS PRÊT'));
            foreach ($etat['manques'] as $manque) {
                $this->line("  manque : {$manque}");
            }
            foreach ($etat['infos'] as $info) {
                $this->line("  à relire : {$info}");
            }
            if (! $pret && ($seul !== null || $etat['allume'])) {
                $code = self::FAILURE;
            }
        }
        $this->line('Lecture seule : rien n\'a été changé. Vaut pour CE service seulement : relancer la commande dans api, horizon et scheduler (docker compose exec <service> php artisan ' . $this->getName() . ').');

        return $code;
    }
}
