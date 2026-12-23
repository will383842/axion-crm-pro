<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * ENV-L5B — surveillance des hôtes de liens. `envoi_liens_hotes` : état courant par espace (mis à jour, jamais supprimé).
 * `envoi_liens_controles` : journal en AJOUT SEUL (contrôles, suspensions, reprises et leur auteur). RLS par espace.
 * Un hôte est un nom de domaine, jamais une donnée de personne. `down()` refuse d'effacer des lignes.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE IF NOT EXISTS envoi_liens_hotes (
                id                BIGSERIAL    PRIMARY KEY,
                workspace_id      UUID         NOT NULL REFERENCES workspaces(id),
                hote              VARCHAR(253) NOT NULL CHECK (hote = lower(hote) AND hote LIKE '%.%'),
                vu_le             TIMESTAMPTZ  NOT NULL DEFAULT now(),
                liste_statut      TEXT         NOT NULL DEFAULT 'inconnu' CHECK (liste_statut IN ('inconnu', 'non_liste', 'liste', 'douteux')),
                liste_zone        TEXT         NULL,
                liste_controle_le TIMESTAMPTZ  NULL,
                non_liste_le      TIMESTAMPTZ  NULL,
                suspendu_le       TIMESTAMPTZ  NULL,
                suspension_motif  TEXT         NULL,
                sonde_statut      TEXT         NOT NULL DEFAULT 'inconnu' CHECK (sonde_statut IN ('inconnu', 'joignable', 'injoignable', 'douteux')),
                sonde_echecs      INTEGER      NOT NULL DEFAULT 0 CHECK (sonde_echecs >= 0),
                sonde_detail      TEXT         NULL,
                sonde_controle_le TIMESTAMPTZ  NULL,
                joignable_le      TIMESTAMPTZ  NULL,
                repris_le         TIMESTAMPTZ  NULL,
                repris_par        UUID         NULL,
                cree_le           TIMESTAMPTZ  NOT NULL DEFAULT now(),
                UNIQUE (workspace_id, hote),
                UNIQUE (id, workspace_id)
            );
            CREATE TABLE IF NOT EXISTS envoi_liens_controles (
                id           BIGSERIAL   PRIMARY KEY,
                workspace_id UUID        NOT NULL REFERENCES workspaces(id),
                hote_id      BIGINT      NOT NULL,
                nature       TEXT        NOT NULL CHECK (nature IN ('listes', 'sonde', 'suspension', 'reprise')),
                resultat     TEXT        NOT NULL,
                detail       TEXT        NULL,
                auteur       UUID        NULL,
                motif        TEXT        NULL CHECK (char_length(motif) BETWEEN 10 AND 500),
                controle_le  TIMESTAMPTZ NOT NULL DEFAULT now(),
                CHECK (nature <> 'reprise' OR (auteur IS NOT NULL AND motif IS NOT NULL)),
                FOREIGN KEY (hote_id, workspace_id) REFERENCES envoi_liens_hotes (id, workspace_id)
            );
            CREATE INDEX IF NOT EXISTS envoi_liens_controles_hote ON envoi_liens_controles (workspace_id, hote_id, nature, id DESC);
            CREATE OR REPLACE FUNCTION envoi_liens_surveillance_garde() RETURNS trigger AS $f$
            BEGIN
                RAISE EXCEPTION '% : % refusé (rien n''est effacé)', TG_TABLE_NAME, TG_OP;
            END $f$ LANGUAGE plpgsql SET search_path = pg_catalog, public;
            DROP TRIGGER IF EXISTS envoi_liens_controles_ajout_seul ON envoi_liens_controles;
            CREATE TRIGGER envoi_liens_controles_ajout_seul BEFORE UPDATE OR DELETE ON envoi_liens_controles
                FOR EACH ROW EXECUTE FUNCTION envoi_liens_surveillance_garde();
            DROP TRIGGER IF EXISTS envoi_liens_controles_pas_de_truncate ON envoi_liens_controles;
            CREATE TRIGGER envoi_liens_controles_pas_de_truncate BEFORE TRUNCATE ON envoi_liens_controles
                FOR EACH STATEMENT EXECUTE FUNCTION envoi_liens_surveillance_garde();
            DROP TRIGGER IF EXISTS envoi_liens_hotes_jamais_supprime ON envoi_liens_hotes;
            CREATE TRIGGER envoi_liens_hotes_jamais_supprime BEFORE DELETE ON envoi_liens_hotes
                FOR EACH ROW EXECUTE FUNCTION envoi_liens_surveillance_garde();
            DROP TRIGGER IF EXISTS envoi_liens_hotes_pas_de_truncate ON envoi_liens_hotes;
            CREATE TRIGGER envoi_liens_hotes_pas_de_truncate BEFORE TRUNCATE ON envoi_liens_hotes
                FOR EACH STATEMENT EXECUTE FUNCTION envoi_liens_surveillance_garde();
        SQL);

        $roleApplicatif = (string) config('database.connections.pgsql_app.username', 'axion_app');
        $role = $roleApplicatif !== '' && DB::selectOne('SELECT 1 AS e FROM pg_roles WHERE rolname = ?', [$roleApplicatif]) !== null
            ? '"' . str_replace('"', '""', $roleApplicatif) . '"' : null;
        foreach (['envoi_liens_hotes' => 'SELECT, INSERT, UPDATE', 'envoi_liens_controles' => 'SELECT, INSERT'] as $table => $droits) {
            DB::unprepared(<<<SQL
                ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY;
                ALTER TABLE {$table} FORCE ROW LEVEL SECURITY;
                DROP POLICY IF EXISTS {$table}_workspace_isolation ON {$table};
                CREATE POLICY {$table}_workspace_isolation ON {$table} FOR ALL
                    USING (workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), ''))
                    WITH CHECK (workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), ''));
            SQL);
            if ($role !== null) {
                DB::statement("REVOKE ALL ON public.{$table} FROM {$role}");
                DB::statement("GRANT {$droits} ON public.{$table} TO {$role}");
                DB::statement("GRANT USAGE, SELECT ON SEQUENCE public.{$table}_id_seq TO {$role}");
            }
        }
    }

    public function down(): void
    {
        foreach (['envoi_liens_controles', 'envoi_liens_hotes'] as $table) {
            if (DB::selectOne('SELECT to_regclass(?) AS t', ['public.' . $table])?->t !== null && DB::table($table)->exists()) {
                throw new RuntimeException("{$table} : des lignes existent, retour refusé (aucune trace effacée).");
            }
        }
        DB::unprepared('DROP TABLE IF EXISTS envoi_liens_controles; DROP TABLE IF EXISTS envoi_liens_hotes; DROP FUNCTION IF EXISTS envoi_liens_surveillance_garde();');
    }
};
