<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * La cible d'une campagne telle qu'elle était au début de sa préparation : type, nom, critères, réglage « à qui écrire », délais appliqués, auteur.
 * AJOUT SEUL (UPDATE/DELETE/TRUNCATE refusés ; droits SELECT + INSERT), une ligne par campagne, sans aucune adresse (contrainte en base : aucun « @ », dans aucune colonne de texte).
 * PUREMENT ADDITIVE ; `down()` ne retire que les objets créés ici.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE IF NOT EXISTS envoi_campagnes_cibles_figees (
                id                     BIGSERIAL   PRIMARY KEY,
                workspace_id           UUID        NOT NULL REFERENCES workspaces(id),
                campagne_id            UUID        NOT NULL,
                type                   TEXT        NOT NULL CHECK (type IN ('liste', 'audience', 'etiquette', 'tous', 'carnet')),
                nom                    TEXT        NOT NULL CHECK (char_length(nom) <= 300),
                criteres               JSONB       NOT NULL DEFAULT '{}'::jsonb,
                reglage                JSONB       NOT NULL DEFAULT '{}'::jsonb,
                exclusions             JSONB       NOT NULL DEFAULT '{}'::jsonb,
                calcule_le             TIMESTAMPTZ NULL,
                membres                INTEGER     NULL CHECK (membres >= 0),
                delai_entreprise_jours INTEGER     NOT NULL CHECK (delai_entreprise_jours BETWEEN 0 AND 365),
                delai_personne_jours   INTEGER     NOT NULL CHECK (delai_personne_jours BETWEEN 0 AND 365),
                auteur                 TEXT        NOT NULL CHECK (char_length(auteur) BETWEEN 1 AND 100),
                cree_le                TIMESTAMPTZ NOT NULL DEFAULT now(),
                CONSTRAINT envoi_campagnes_cibles_figees_une_fois UNIQUE (workspace_id, campagne_id),
                CONSTRAINT envoi_campagnes_cibles_figees_campagne FOREIGN KEY (campagne_id, workspace_id) REFERENCES envoi_campagnes (id, workspace_id),
                CONSTRAINT envoi_campagnes_cibles_figees_sans_adresse CHECK (
                    strpos(concat_ws(' ', nom, criteres::text, reglage::text, exclusions::text, auteur), '@') = 0)
            );
            ALTER TABLE envoi_campagnes_cibles_figees ENABLE ROW LEVEL SECURITY;
            ALTER TABLE envoi_campagnes_cibles_figees FORCE ROW LEVEL SECURITY;
            DROP POLICY IF EXISTS envoi_campagnes_cibles_figees_workspace_isolation ON envoi_campagnes_cibles_figees;
            CREATE POLICY envoi_campagnes_cibles_figees_workspace_isolation ON envoi_campagnes_cibles_figees FOR ALL
                USING (workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), ''))
                WITH CHECK (workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), ''));
            CREATE OR REPLACE FUNCTION envoi_campagnes_cibles_figees_ajout_seul() RETURNS trigger AS $f$
            BEGIN
                RAISE EXCEPTION 'envoi_campagnes_cibles_figees : ajout seulement (UPDATE/DELETE/TRUNCATE refusés)';
            END $f$ LANGUAGE plpgsql SET search_path = pg_catalog, public;
            DROP TRIGGER IF EXISTS envoi_campagnes_cibles_figees_ajout_seul ON envoi_campagnes_cibles_figees;
            CREATE TRIGGER envoi_campagnes_cibles_figees_ajout_seul BEFORE UPDATE OR DELETE ON envoi_campagnes_cibles_figees
                FOR EACH ROW EXECUTE FUNCTION envoi_campagnes_cibles_figees_ajout_seul();
            DROP TRIGGER IF EXISTS envoi_campagnes_cibles_figees_pas_de_truncate ON envoi_campagnes_cibles_figees;
            CREATE TRIGGER envoi_campagnes_cibles_figees_pas_de_truncate BEFORE TRUNCATE ON envoi_campagnes_cibles_figees
                FOR EACH STATEMENT EXECUTE FUNCTION envoi_campagnes_cibles_figees_ajout_seul();
        SQL);

        $roleApplicatif = (string) config('database.connections.pgsql_app.username', 'axion_app');
        if ($roleApplicatif !== '' && DB::selectOne('SELECT 1 AS e FROM pg_roles WHERE rolname = ?', [$roleApplicatif]) !== null) {
            $role = '"' . str_replace('"', '""', $roleApplicatif) . '"';
            DB::statement('REVOKE ALL ON public.envoi_campagnes_cibles_figees FROM ' . $role);
            DB::statement('GRANT SELECT, INSERT ON public.envoi_campagnes_cibles_figees TO ' . $role);
            DB::statement('GRANT USAGE, SELECT ON SEQUENCE public.envoi_campagnes_cibles_figees_id_seq TO ' . $role);
        }
    }

    public function down(): void
    {
        DB::statement('DROP TABLE IF EXISTS envoi_campagnes_cibles_figees');
        DB::statement('DROP FUNCTION IF EXISTS envoi_campagnes_cibles_figees_ajout_seul()');
    }
};
