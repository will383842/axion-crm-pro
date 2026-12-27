<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * RATTRAPE LES INDEX DES LISTES quand la migration `2026_12_27_000897` s'est terminée sans eux (longue transaction ouverte, disque lent).
 *
 * Rejoue SA pose, rien d'autre : un index déjà là est laissé, un index invalide est reconstruit, aucune donnée n'est touchée. À lancer
 * quand on veut, autant de fois qu'on veut ; sans longue transaction ouverte, les écritures ne sont pas bloquées.
 */
class CrmListesPoserIndex extends Command
{
    protected $signature = 'crm:listes:poser-index';

    protected $description = 'Pose les index des listes que la migration 000897 n a pas pu poser pendant le déploiement (sans danger, se relance).';

    private const INDEX = ['idx_companies_ws_note_id', 'idx_companies_fermees_couvrant'];

    public function handle(): int
    {
        // Seul le propriétaire des tables peut poser un index, comme pour les migrations.
        $manquants = DB::usingConnection('pgsql_owner', static function (): array {
            (require database_path('migrations/2026_12_27_000897_vitesse_listes_segments.php'))->up();

            return array_filter(self::INDEX, static fn (string $nom): bool => ! (bool) DB::scalar('SELECT indisvalid FROM pg_index WHERE indexrelid = to_regclass(?)', [$nom]));
        });

        if ($manquants !== []) {
            $this->error('Pas encore posé : ' . implode(', ', $manquants) . '. Relancer plus tard.');

            return self::FAILURE;
        }
        $this->info('Index des listes en place.');

        return self::SUCCESS;
    }
}
