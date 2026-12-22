<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * CRM v2 · Lot 8 · L8-01 — `business_events` devient « ajout seul » et gagne l'index du journal.
 *
 * AJOUT SEUL : le déclencheur refuse DELETE et TRUNCATE, et tout UPDATE sauf deux exceptions :
 *  (a) `resource_id` seul (la fusion de doublons, `FusionFiches`, ré-oriente et défait) ;
 *  (b) `actor_user_id` passé à NULL (action `ON DELETE SET NULL` de la clé étrangère).
 * Aucune ligne n'est lue, modifiée ni supprimée par cette migration.
 * Index `(workspace_id, created_at DESC, id DESC)` : lire tout le journal d'un espace par date, sans filtre d'action.
 * Verrous : index `CONCURRENTLY` hors transaction (aucune écriture bloquée ; un index resté INVALIDE est retiré puis reconstruit) ;
 * `lock_timeout` posé avant les déclencheurs (une longue transaction ne fait pas file d'attente sur le verrou exclusif).
 * up() rejouable ; down() réel (retire l'index, le déclencheur et la fonction : aucune donnée touchée).
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public const INDEX = 'idx_business_events_journal';

    /**
     * `CONCURRENTLY` est refusé DANS une transaction. En production la migration tourne hors transaction
     * (`$withinTransaction = false`) ; le filet NR-17 rejoue up()/down() dans la transaction de test : forme ordinaire.
     */
    private static function concurremment(): string
    {
        return DB::transactionLevel() === 0 ? ' CONCURRENTLY' : '';
    }

    public function up(): void
    {
        if (! Schema::hasTable('business_events')) {
            return;
        }

        DB::statement("SET lock_timeout = '30s'");
        try {
            $invalide = DB::selectOne(
                'SELECT NOT i.indisvalid AS invalide FROM pg_index i JOIN pg_class c ON c.oid = i.indexrelid WHERE c.relname = ?',
                [self::INDEX],
            );
            if ($invalide !== null && (bool) $invalide->invalide) {
                DB::statement('DROP INDEX' . self::concurremment() . ' IF EXISTS ' . self::INDEX);
            }
            DB::statement('CREATE INDEX' . self::concurremment() . ' IF NOT EXISTS ' . self::INDEX . ' ON business_events (workspace_id, created_at DESC, id DESC)');

            DB::unprepared(<<<'SQL'
                CREATE OR REPLACE FUNCTION business_events_ajout_seul() RETURNS trigger AS $f$
                BEGIN
                    IF TG_OP = 'UPDATE' THEN
                        IF NEW.id = OLD.id
                           AND NEW.workspace_id = OLD.workspace_id
                           AND NEW.action = OLD.action
                           AND NEW.resource_type IS NOT DISTINCT FROM OLD.resource_type
                           AND NEW.context IS NOT DISTINCT FROM OLD.context
                           AND NEW.created_at = OLD.created_at
                           AND (NEW.actor_user_id IS NOT DISTINCT FROM OLD.actor_user_id
                                OR (OLD.actor_user_id IS NOT NULL AND NEW.actor_user_id IS NULL)) THEN
                            RETURN NEW;
                        END IF;
                        RAISE EXCEPTION 'business_events : ajout seul (seuls resource_id et actor_user_id vers NULL sont modifiables)';
                    END IF;
                    RAISE EXCEPTION 'business_events : % refusé (ajout seul)', TG_OP;
                END $f$ LANGUAGE plpgsql SET search_path = pg_catalog, public;
            SQL);

            // Hors transaction de migration : on regroupe les déclencheurs dans une courte transaction (pas de fenêtre sans protection),
            // son verrou exclusif est borné par lock_timeout.
            DB::transaction(function (): void {
                DB::statement('DROP TRIGGER IF EXISTS business_events_ajout_seul ON business_events');
                DB::statement('CREATE TRIGGER business_events_ajout_seul BEFORE UPDATE OR DELETE ON business_events FOR EACH ROW EXECUTE FUNCTION business_events_ajout_seul()');
                DB::statement('DROP TRIGGER IF EXISTS business_events_pas_de_truncate ON business_events');
                DB::statement('CREATE TRIGGER business_events_pas_de_truncate BEFORE TRUNCATE ON business_events FOR EACH STATEMENT EXECUTE FUNCTION business_events_ajout_seul()');
            });
        } finally {
            DB::statement('RESET lock_timeout');
        }
    }

    public function down(): void
    {
        DB::statement("SET lock_timeout = '30s'");
        try {
            DB::unprepared(<<<'SQL'
                DROP TRIGGER IF EXISTS business_events_pas_de_truncate ON business_events;
                DROP TRIGGER IF EXISTS business_events_ajout_seul ON business_events;
                DROP FUNCTION IF EXISTS business_events_ajout_seul();
            SQL);
            DB::statement('DROP INDEX' . self::concurremment() . ' IF EXISTS ' . self::INDEX);
        } finally {
            DB::statement('RESET lock_timeout');
        }
    }
};
