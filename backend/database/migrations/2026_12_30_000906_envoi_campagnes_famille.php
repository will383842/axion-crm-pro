<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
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

    /** Attente de la pose `CONCURRENTLY`. Publique : raccourcie seulement par l'essai. */
    public string $attente = '15s';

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
            $this->poserIndex();
        } finally {
            DB::statement('RESET lock_timeout');
        }
    }

    private function poserIndex(): void
    {
        $creer = 'CREATE INDEX%s IF NOT EXISTS ' . self::INDEX . ' ON envoi_campagnes (workspace_id, famille_id)';
        // Une pose interrompue laisse un index invalide, qu'IF NOT EXISTS prendrait pour posé.
        if (DB::selectOne('SELECT 1 AS x FROM pg_index WHERE indexrelid = to_regclass(?) AND NOT indisvalid', [self::INDEX]) !== null) {
            DB::statement('DROP INDEX IF EXISTS ' . self::INDEX);
        }
        try {
            DB::statement("SET lock_timeout = '" . $this->attente . "'");
            DB::statement(sprintf($creer, self::concurremment()));
        } catch (QueryException $e) {
            // 55P03 : `CONCURRENTLY` attend la fin de TOUTE transaction déjà ouverte, même sur une autre table. Une ligne par campagne : la pose
            // simple ne retient la table que quelques millisecondes.
            if (($e->errorInfo[0] ?? null) !== '55P03' || DB::transactionLevel() !== 0) {
                throw $e;
            }
            DB::statement("SET lock_timeout = '30s'");
            DB::statement('DROP INDEX IF EXISTS ' . self::INDEX);
            DB::statement(sprintf($creer, ''));
        }
    }

    public function down(): void
    {
        DB::statement("SET lock_timeout = '30s'");
        try {
            DB::statement('DROP INDEX IF EXISTS ' . self::INDEX); // table courte : `CONCURRENTLY` attendrait les transactions des autres tables
            DB::statement('ALTER TABLE IF EXISTS envoi_campagnes DROP COLUMN IF EXISTS famille_id');
        } finally {
            DB::statement('RESET lock_timeout');
        }
    }
};
