<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * ENV-L5B — trace des forçages du contrôle des liens, AJOUT SEUL : qui (identifiant immuable), quand, pourquoi, pour quelle
 * campagne, quel contenu et quel ensemble d'hôtes. RLS par espace. `down()` refuse d'effacer une trace existante.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE IF NOT EXISTS envoi_liens_forcages (
                id                BIGSERIAL   PRIMARY KEY,
                workspace_id      UUID        NOT NULL REFERENCES workspaces(id),
                campagne_id       UUID        NOT NULL,
                campagne_version  INTEGER     NOT NULL CHECK (campagne_version >= 1),
                empreinte_contenu CHAR(64)    NOT NULL,
                empreinte_hotes   CHAR(64)    NOT NULL,
                hotes             JSONB       NOT NULL CHECK (jsonb_typeof(hotes) = 'array'),
                force_par         UUID        NOT NULL,
                motif             TEXT        NOT NULL CHECK (char_length(motif) BETWEEN 10 AND 500),
                cree_le           TIMESTAMPTZ NOT NULL DEFAULT now(),
                FOREIGN KEY (campagne_id, workspace_id) REFERENCES envoi_campagnes (id, workspace_id)
            );
            CREATE INDEX IF NOT EXISTS envoi_liens_forcages_campagne ON envoi_liens_forcages (workspace_id, campagne_id, empreinte_hotes);
            CREATE OR REPLACE FUNCTION envoi_liens_forcages_ajout_seul() RETURNS trigger AS $f$
            BEGIN
                RAISE EXCEPTION 'envoi_liens_forcages : ajout seulement (UPDATE/DELETE/TRUNCATE refusés)';
            END $f$ LANGUAGE plpgsql SET search_path = pg_catalog, public;
            DROP TRIGGER IF EXISTS envoi_liens_forcages_ajout_seul ON envoi_liens_forcages;
            CREATE TRIGGER envoi_liens_forcages_ajout_seul BEFORE UPDATE OR DELETE ON envoi_liens_forcages
                FOR EACH ROW EXECUTE FUNCTION envoi_liens_forcages_ajout_seul();
            DROP TRIGGER IF EXISTS envoi_liens_forcages_pas_de_truncate ON envoi_liens_forcages;
            CREATE TRIGGER envoi_liens_forcages_pas_de_truncate BEFORE TRUNCATE ON envoi_liens_forcages
                FOR EACH STATEMENT EXECUTE FUNCTION envoi_liens_forcages_ajout_seul();
            ALTER TABLE envoi_liens_forcages ENABLE ROW LEVEL SECURITY;
            ALTER TABLE envoi_liens_forcages FORCE ROW LEVEL SECURITY;
            DROP POLICY IF EXISTS envoi_liens_forcages_workspace_isolation ON envoi_liens_forcages;
            CREATE POLICY envoi_liens_forcages_workspace_isolation ON envoi_liens_forcages FOR ALL
                USING (workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), ''))
                WITH CHECK (workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), ''));
        SQL);

        $roleApplicatif = (string) config('database.connections.pgsql_app.username', 'axion_app');
        if ($roleApplicatif !== '' && DB::selectOne('SELECT 1 AS e FROM pg_roles WHERE rolname = ?', [$roleApplicatif]) !== null) {
            $role = '"' . str_replace('"', '""', $roleApplicatif) . '"';
            DB::statement('REVOKE ALL ON public.envoi_liens_forcages FROM ' . $role);
            DB::statement('GRANT SELECT, INSERT ON public.envoi_liens_forcages TO ' . $role);
            DB::statement('GRANT USAGE, SELECT ON SEQUENCE public.envoi_liens_forcages_id_seq TO ' . $role);
        }
    }

    public function down(): void
    {
        if (DB::selectOne("SELECT to_regclass('public.envoi_liens_forcages') AS t")?->t === null) {
            return;
        }
        if (DB::table('envoi_liens_forcages')->exists()) {
            throw new RuntimeException('envoi_liens_forcages : des forçages sont tracés, retour refusé (aucune trace effacée).');
        }
        DB::unprepared('DROP TABLE envoi_liens_forcages; DROP FUNCTION IF EXISTS envoi_liens_forcages_ajout_seul();');
    }
};
