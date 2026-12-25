<?php

namespace App\Console\Commands;

use App\Crm\SuiviBoites\DemandeReleve;
use App\Crm\SuiviBoites\SuiviBoites;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/** Demande la lecture des boîtes reliées d'un espace. AUCUNE planification ne l'appelle (docs/envoi/boites-reliees.md). */
class SuiviBoitesRelever extends Command
{
    protected $signature = 'crm:suivi-boites-relever {--workspace= : identifiant de l’espace}';

    protected $description = 'Demande la lecture des boîtes e-mail reliées d’un espace (éteint par défaut)';

    public function handle(DemandeReleve $demande): int
    {
        $ws = (string) $this->option('workspace');
        if (! Str::isUuid($ws)) {
            $this->error('Indiquez l’espace : --workspace=<identifiant>.');

            return self::INVALID;
        }
        if (! SuiviBoites::ouvert()) {
            $this->info('Boîtes reliées éteintes : rien n’est lu.');

            return self::SUCCESS;
        }
        $this->info($demande->pourEspace($ws) . ' boîte(s) à lire.');

        return self::SUCCESS;
    }
}
