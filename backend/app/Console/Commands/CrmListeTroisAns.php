<?php

namespace App\Console\Commands;

use App\Crm\Conservation\PreparationListe;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Passage mensuel : prépare la liste des personnes sans contact depuis plus de 3 ans. N'efface et ne modifie aucune personne. */
class CrmListeTroisAns extends Command
{
    protected $signature = 'crm:conservation:liste-trois-ans';

    protected $description = 'Prépare la liste des personnes sans contact depuis plus de 3 ans et sonne la cloche (lecture seule sur les personnes)';

    public function handle(): int
    {
        if (config('crm.liste_trois_ans.enabled') !== true) {
            $this->line('Interrupteur éteint : rien n’est préparé.');

            return self::SUCCESS;
        }
        foreach (DB::table('workspaces')->whereNull('deleted_at')->where('is_active', true)->pluck('id') as $espace) {
            $bilan = PreparationListe::preparer((string) $espace);
            $this->line('Espace préparé : ' . $bilan['retenues'] . ' à décider, ' . $bilan['sans_date'] . ' sans date.');
        }

        return self::SUCCESS;
    }
}
