<?php

namespace App\Console\Commands;

use App\Support\MemoireAntiRejeu;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;

/** Ménage quotidien de `canaux_requetes_vues` : lignes techniques expirées depuis plus d'un jour, par lots bornés. Aucune autre table. */
class CanauxRequetesVuesNettoyer extends Command
{
    public const SIGNATURE_PLANIFIEE = 'canaux:requetes-vues-nettoyer';

    protected $signature = 'canaux:requetes-vues-nettoyer';

    protected $description = 'Retire de la mémoire des requêtes signées les lignes expirées depuis plus d’un jour';

    public function handle(): int
    {
        try {
            $n = MemoireAntiRejeu::oublierExpirees();
        } catch (QueryException $e) {
            Log::error('canaux.requetes_vues.menage_impossible', ['sqlstate' => $e->getCode()]);
            $this->error('Ménage impossible : la base a refusé.');

            return self::FAILURE;
        }
        $this->info("requêtes signées expirées retirées : {$n}");

        return self::SUCCESS;
    }
}
