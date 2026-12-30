<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Famille de campagne : une copie « pour les nouveaux » reste la même campagne. `famille_id` porte la campagne d'origine ; vide, la campagne
 * est sa propre famille (aucune reprise des données). Le rôle applicatif la pose à la création et ne peut pas la changer ensuite.
 * PUREMENT ADDITIVE : colonne sans valeur par défaut (verrou bref), index posé sans bloquer ; `down()` ne retire que ces deux objets.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const INDEX = 'idx_envoi_campagnes_famille';

    /**
     * `CONCURRENTLY` est refusé dans une transaction : le filet NR-17 rejoue up()/down() dans celle du test.
     *
     * @phpstan-impure
     */
    private static function concurremment(): string
    {
        return DB::transactionLevel() === 0 ? ' CONCURRENTLY' : '';
    }

    public function up(): void
    {
        if (! Schema::hasTable('envoi_campagnes')) {
            return;
        }
        DB::statement("SET lock_timeout = '30s'");
        try {
            DB::statement('ALTER TABLE envoi_campagnes ADD COLUMN IF NOT EXISTS famille_id uuid NULL');
            $role = (string) config('database.connections.pgsql_app.username', 'axion_app');
            if ($role !== '' && DB::selectOne('SELECT 1 AS e FROM pg_roles WHERE rolname = ?', [$role]) !== null) {
                DB::statement('GRANT INSERT (famille_id) ON public.envoi_campagnes TO "' . str_replace('"', '""', $role) . '"');
            }
            // Une pose interrompue laisse un index invalide, qu'IF NOT EXISTS prendrait pour posé.
            if (DB::selectOne('SELECT 1 AS x FROM pg_index WHERE indexrelid = to_regclass(?) AND NOT indisvalid', [self::INDEX]) !== null) {
                DB::statement('DROP INDEX' . self::concurremment() . ' IF EXISTS ' . self::INDEX);
            }
            DB::statement('CREATE INDEX' . self::concurremment() . ' IF NOT EXISTS ' . self::INDEX . ' ON envoi_campagnes (workspace_id, famille_id)');
        } finally {
            DB::statement('RESET lock_timeout');
        }
    }

    public function down(): void
    {
        DB::statement("SET lock_timeout = '30s'");
        try {
            DB::statement('DROP INDEX' . self::concurremment() . ' IF EXISTS ' . self::INDEX);
            DB::statement('ALTER TABLE IF EXISTS envoi_campagnes DROP COLUMN IF EXISTS famille_id');
        } finally {
            DB::statement('RESET lock_timeout');
        }
    }
};
