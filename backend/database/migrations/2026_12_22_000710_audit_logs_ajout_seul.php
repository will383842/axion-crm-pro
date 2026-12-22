<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * CRM v2 · Lot 8 · L8-02 — `audit_logs` devient « ajout seul ».
 *
 * La table est partitionnée (pg_partman) : le déclencheur de ligne est posé sur la MÈRE ; PostgreSQL le clone sur
 * chaque partition existante ET sur toute partition créée plus tard (maintenance `db:partman-maintenir`).
 * ATTENTION : PostgreSQL ne clone sur les partitions que les déclencheurs de LIGNE. Le déclencheur TRUNCATE (instruction)
 * posé sur la mère ne bloque donc pas `TRUNCATE audit_logs_pXXXX`. La fonction `audit_logs_garder_partitions()` pose le
 * même déclencheur TRUNCATE sur chaque partition (rejouable) : appelée ici pour les partitions existantes, puis par
 * `db:partman-maintenir` après chaque maintenance pour les partitions créées plus tard.
 * Refus : DELETE, TRUNCATE (mère et partitions) et tout UPDATE, sauf deux exceptions :
 *  (a) `ip` seul : l'anonymisation RGPD (`AnonymizeOldIps`) réduit les adresses anciennes ;
 *  (b) `user_id` passé à NULL (action `ON DELETE SET NULL` de la clé étrangère vers `users`).
 * La RLS par `workspace_id` existe déjà (migration `2026_08_14_000001`) : aucune table nouvelle, aucune policy ajoutée.
 * La rétention (pg_partman, 24 mois, `retention_keep_table`) détache des partitions entières sans DELETE : non modifiée ici.
 * Aucune ligne n'est lue, modifiée ni supprimée par cette migration. up() rejouable.
 * down() INERTE VOULU : retirer le déclencheur rouvrirait la falsification du journal (fichier listé dans NR17_RETOUR_INERTE_VOULU).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('audit_logs')) {
            return;
        }

        DB::statement("SET LOCAL lock_timeout = '30s'");
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION audit_logs_ajout_seul() RETURNS trigger AS $f$
            BEGIN
                IF TG_OP = 'UPDATE' THEN
                    IF NEW.id = OLD.id
                       AND NEW.workspace_id IS NOT DISTINCT FROM OLD.workspace_id
                       AND NEW.event_type = OLD.event_type
                       AND NEW.path IS NOT DISTINCT FROM OLD.path
                       AND NEW.status_code IS NOT DISTINCT FROM OLD.status_code
                       AND NEW.user_agent IS NOT DISTINCT FROM OLD.user_agent
                       AND NEW.payload_hash IS NOT DISTINCT FROM OLD.payload_hash
                       AND NEW.prev_hash = OLD.prev_hash
                       AND NEW.current_hash = OLD.current_hash
                       AND NEW.created_at = OLD.created_at
                       AND (NEW.user_id IS NOT DISTINCT FROM OLD.user_id
                            OR (OLD.user_id IS NOT NULL AND NEW.user_id IS NULL)) THEN
                        RETURN NEW;
                    END IF;
                    RAISE EXCEPTION 'audit_logs : ajout seul (seuls ip et user_id vers NULL sont modifiables)';
                END IF;
                RAISE EXCEPTION 'audit_logs : % refusé (ajout seul)', TG_OP;
            END $f$ LANGUAGE plpgsql SET search_path = pg_catalog, public;
        SQL);
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION audit_logs_garder_partitions() RETURNS integer AS $f$
            DECLARE
                p regclass;
                n integer := 0;
            BEGIN
                FOR p IN SELECT i.inhrelid::regclass FROM pg_inherits i WHERE i.inhparent = 'public.audit_logs'::regclass LOOP
                    IF NOT EXISTS (SELECT 1 FROM pg_trigger t WHERE t.tgrelid = p AND t.tgname = 'audit_logs_pas_de_truncate' AND NOT t.tgisinternal) THEN
                        EXECUTE format('CREATE TRIGGER audit_logs_pas_de_truncate BEFORE TRUNCATE ON %s FOR EACH STATEMENT EXECUTE FUNCTION public.audit_logs_ajout_seul()', p);
                        n := n + 1;
                    END IF;
                END LOOP;
                RETURN n;
            END $f$ LANGUAGE plpgsql SET search_path = pg_catalog, public;
        SQL);
        DB::statement('DROP TRIGGER IF EXISTS audit_logs_ajout_seul ON audit_logs');
        DB::statement('CREATE TRIGGER audit_logs_ajout_seul BEFORE UPDATE OR DELETE ON audit_logs FOR EACH ROW EXECUTE FUNCTION audit_logs_ajout_seul()');
        DB::statement('DROP TRIGGER IF EXISTS audit_logs_pas_de_truncate ON audit_logs');
        DB::statement('CREATE TRIGGER audit_logs_pas_de_truncate BEFORE TRUNCATE ON audit_logs FOR EACH STATEMENT EXECUTE FUNCTION audit_logs_ajout_seul()');
        DB::select('SELECT audit_logs_garder_partitions()');
    }

    public function down(): void
    {
        // Inerte voulu : ni DROP TRIGGER ni DROP FUNCTION (voir l'en-tête).
    }
};
