<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * CRM v2 · Lot 8 · L8-01 — `business_events` devient « ajout seul » et gagne l'index du journal.
 *
 * AJOUT SEUL : le déclencheur refuse DELETE et TRUNCATE, et tout UPDATE sauf deux exceptions :
 *  (a) `resource_id` seul (la fusion de doublons, `FusionFiches`, ré-oriente et défait) ;
 *  (b) `actor_user_id` passé à NULL (action `ON DELETE SET NULL` de la clé étrangère).
 * Aucune ligne n'est lue, modifiée ni supprimée par cette migration.
 * Index `(workspace_id, created_at DESC, id DESC)` : lire tout le journal d'un espace par date, sans filtre d'action.
 * up() rejouable ; down() réel (retire l'index, le déclencheur et la fonction : aucune donnée touchée).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE INDEX IF NOT EXISTS idx_business_events_journal
                ON business_events (workspace_id, created_at DESC, id DESC);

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

            DROP TRIGGER IF EXISTS business_events_ajout_seul ON business_events;
            CREATE TRIGGER business_events_ajout_seul BEFORE UPDATE OR DELETE ON business_events
                FOR EACH ROW EXECUTE FUNCTION business_events_ajout_seul();
            DROP TRIGGER IF EXISTS business_events_pas_de_truncate ON business_events;
            CREATE TRIGGER business_events_pas_de_truncate BEFORE TRUNCATE ON business_events
                FOR EACH STATEMENT EXECUTE FUNCTION business_events_ajout_seul();
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS business_events_pas_de_truncate ON business_events;
            DROP TRIGGER IF EXISTS business_events_ajout_seul ON business_events;
            DROP FUNCTION IF EXISTS business_events_ajout_seul();
            DROP INDEX IF EXISTS idx_business_events_journal;
        SQL);
    }
};
