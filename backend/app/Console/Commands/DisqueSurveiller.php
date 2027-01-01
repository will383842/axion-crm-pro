<?php

namespace App\Console\Commands;

use App\Crm\Sites\GardeDisque;
use App\Socle\Alertes\Alerte;
use App\Socle\Alertes\SurveillanceDisque;
use Illuminate\Console\Command;

/** Mesure la place utilisée sur le disque du serveur et prévient à 80 % puis à 90 %. Lecture seule : rien n'est effacé. */
class DisqueSurveiller extends Command
{
    public const SIGNATURE_PLANIFIEE = 'socle:disque-surveiller';

    protected $signature = 'socle:disque-surveiller';

    protected $description = 'Prévient (cloche et courriel) quand le disque du serveur est utilisé à plus de 80 %, puis 90 %';

    public function handle(Alerte $alerte): int
    {
        $disque = app()->bound(GardeDisque::class) ? app(GardeDisque::class) : GardeDisque::depuisConfig();
        $utilise = (new SurveillanceDisque($disque, $alerte))->passer();
        if ($utilise === null) {
            $this->error('Disque illisible : aucune mesure.');

            return self::FAILURE;
        }
        $this->line(sprintf('Disque utilisé à %d %%.', (int) floor($utilise)));

        return self::SUCCESS;
    }
}
