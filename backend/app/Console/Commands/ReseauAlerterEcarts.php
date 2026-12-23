<?php

namespace App\Console\Commands;

use App\Crm\Ingest\EcartsReseauApporteur;
use Illuminate\Console\Command;

/** V2-32 — alerte groupée du jour sur les écarts site ↔ CRM du réseau d'apporteurs. N'écrit qu'une ligne de journal. */
class ReseauAlerterEcarts extends Command
{
    protected $signature = 'reseau:alerter-ecarts';

    protected $description = 'Annonce en une alerte par jour les écarts de synchronisation des apporteurs du réseau';

    public function handle(EcartsReseauApporteur $ecarts): int
    {
        $espace = EcartsReseauApporteur::espace();
        if ($espace === null) {
            $this->line('Espace du réseau absent : rien à annoncer.');

            return self::SUCCESS;
        }
        $annonces = $ecarts->alerter($espace);
        if ($annonces === null) {
            $this->error('Alerte en panne : les écarts seront repris au prochain passage.');

            return self::FAILURE;
        }
        $this->line('Écarts annoncés : ' . $annonces);

        return self::SUCCESS;
    }
}
