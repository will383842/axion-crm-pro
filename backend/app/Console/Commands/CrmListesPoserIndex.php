<?php

namespace App\Console\Commands;

use App\Support\LectureParIndex;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * RATTRAPE LES INDEX DES LISTES quand la migration `2026_12_27_000897` s'est terminée sans eux (longue transaction ouverte, disque lent).
 *
 * Rejoue SA pose, rien d'autre : un index déjà là est laissé, un index invalide est reconstruit, les statistiques suivent dès que les
 * deux index servent, aucune donnée n'est touchée. À lancer
 * quand on veut, autant de fois qu'on veut ; sans longue transaction ouverte, les écritures ne sont pas bloquées.
 */
class CrmListesPoserIndex extends Command
{
    protected $signature = 'crm:listes:poser-index';

    protected $description = 'Pose les index et les statistiques des listes que la migration 000897 n a pas pu poser pendant le déploiement (sans danger, se relance).';

    private const INDEX = ['idx_companies_ws_note_id', 'idx_companies_fermees_couvrant'];

    public function handle(): int
    {
        // Seul le propriétaire des tables peut poser un index, comme pour les migrations.
        [$manquants, $inutilisables, $statistiques] = DB::usingConnection('pgsql_owner', static function (): array {
            $avant = self::statistiquesPosees();
            (require database_path('migrations/2026_12_27_000897_vitesse_listes_segments.php'))->up();
            $manquants = array_filter(self::INDEX, static fn (string $nom): bool => ! (bool) DB::scalar('SELECT indisvalid FROM pg_index WHERE indexrelid = to_regclass(?)', [$nom]));

            return [
                $manquants,
                array_filter(array_diff(self::INDEX, $manquants), static fn (string $nom): bool => ! LectureParIndex::pret($nom)),
                self::statistiquesPosees() > $avant ? 'posées maintenant' : 'déjà là, recalculées',
            ];
        });

        if ($manquants !== []) {
            $this->error('Pas encore posé : ' . implode(', ', $manquants) . '. Relancer plus tard.');

            return self::FAILURE;
        }
        if ($inutilisables !== []) {
            $this->error('Posé mais pas encore utilisable : ' . implode(', ', $inutilisables) . '. Une transaction plus ancienne est ouverte ; les statistiques attendent. Relancer plus tard.');

            return self::FAILURE;
        }
        $this->info('Index des listes en place et utilisables. Statistiques : ' . $statistiques . '.');

        return self::SUCCESS;
    }

    private static function statistiquesPosees(): int
    {
        return (int) DB::scalar("SELECT count(*) FROM pg_statistic_ext WHERE stxname IN ('st_companies_espace', 'st_contacts_espace', 'st_company_tag_espace', 'st_contacts_refus_telephone')");
    }
}
