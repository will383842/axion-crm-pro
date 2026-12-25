<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * EM-14 — clés DKIM PUBLIQUES des domaines d'envoi. La clé privée est créée sur le serveur d'envoi et n'arrive jamais ici : le CHECK
 * n'admet que la forme exacte d'une clé publique RSA 2048 (DER en base64, 392 caractères), dans laquelle une clé privée ne tient pas.
 * Une ligne = une demande (son `commande_id` sert au rejeu), complétée UNE fois par la clé reçue. Rien n'est supprimé.
 * RLS ENABLE + FORCE par espace. `down()` INERTE ; `up()` rejouable, sans aucun retrait.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE IF NOT EXISTS envoi_dkim_publiques (
                id           BIGSERIAL    PRIMARY KEY,
                workspace_id UUID         NOT NULL REFERENCES workspaces(id),
                domaine      VARCHAR(253) NOT NULL CHECK (domaine = lower(domaine)),
                role         TEXT         NOT NULL CHECK (role IN ('principal', 'secours')),
                selecteur    TEXT         NOT NULL CHECK (selecteur ~ '^[a-z0-9]([a-z0-9-]{0,30}[a-z0-9])?$'),
                commande_id  UUID         NOT NULL,
                demande_par  UUID         NOT NULL,
                demande_le   TIMESTAMPTZ  NOT NULL DEFAULT now(),
                publique     TEXT         NULL CHECK (publique ~ '^MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEA[A-Za-z0-9+/]{255}[A-Za-z0-9+/]{87}IDAQAB$'),
                recue_le     TIMESTAMPTZ  NULL,
                CHECK ((publique IS NULL) = (recue_le IS NULL)),
                UNIQUE (workspace_id, commande_id)
            );
            CREATE UNIQUE INDEX IF NOT EXISTS envoi_dkim_publiques_role ON envoi_dkim_publiques (workspace_id, domaine, role) WHERE publique IS NOT NULL;
            CREATE UNIQUE INDEX IF NOT EXISTS envoi_dkim_publiques_selecteur ON envoi_dkim_publiques (workspace_id, domaine, selecteur) WHERE publique IS NOT NULL;
            CREATE OR REPLACE FUNCTION envoi_dkim_publiques_garde() RETURNS trigger AS $f$
            BEGIN
                IF TG_OP = 'UPDATE' AND OLD.publique IS NULL AND NEW.publique IS NOT NULL
                   AND (to_jsonb(NEW) - 'publique' - 'recue_le') = (to_jsonb(OLD) - 'publique' - 'recue_le') THEN
                    RETURN NEW;
                END IF;
                RAISE EXCEPTION 'envoi_dkim_publiques : % refusé (une clé reçue ne change pas, rien n''est effacé)', TG_OP;
            END $f$ LANGUAGE plpgsql SET search_path = pg_catalog, public;
            CREATE OR REPLACE TRIGGER envoi_dkim_publiques_garde BEFORE UPDATE OR DELETE ON envoi_dkim_publiques
                FOR EACH ROW EXECUTE FUNCTION envoi_dkim_publiques_garde();
            CREATE OR REPLACE TRIGGER envoi_dkim_publiques_pas_de_truncate BEFORE TRUNCATE ON envoi_dkim_publiques
                FOR EACH STATEMENT EXECUTE FUNCTION envoi_dkim_publiques_garde();
            ALTER TABLE envoi_dkim_publiques ENABLE ROW LEVEL SECURITY;
            ALTER TABLE envoi_dkim_publiques FORCE ROW LEVEL SECURITY;
            DO $d$ BEGIN
                IF NOT EXISTS (SELECT 1 FROM pg_policies WHERE schemaname = 'public' AND tablename = 'envoi_dkim_publiques') THEN
                    CREATE POLICY envoi_dkim_publiques_workspace_isolation ON envoi_dkim_publiques FOR ALL
                        USING (workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), ''))
                        WITH CHECK (workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), ''));
                END IF;
            END $d$;
        SQL);

        $nom = (string) config('database.connections.pgsql_app.username', 'axion_app');
        if ($nom !== '' && DB::selectOne('SELECT 1 AS e FROM pg_roles WHERE rolname = ?', [$nom]) !== null) {
            $role = '"' . str_replace('"', '""', $nom) . '"';
            DB::statement('REVOKE ALL ON public.envoi_dkim_publiques FROM ' . $role);
            DB::statement('GRANT SELECT, INSERT, UPDATE (publique, recue_le) ON public.envoi_dkim_publiques TO ' . $role);
            DB::statement('GRANT USAGE, SELECT ON SEQUENCE public.envoi_dkim_publiques_id_seq TO ' . $role);
        }
    }

    /** Retour arrière INERTE : la table, ses lignes et la protection sont conservées. */
    public function down(): void {}
};
