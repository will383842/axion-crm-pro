<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * V2-17b — table `collecte_travaux` : la file des travaux que l'exécuteur de collecte TIRE (canal signé collecte/v1).
 * ADDITIF SEULEMENT. `down()` inerte (un retour arrière effacerait la file et son historique).
 *
 * - Jamais purgée : DELETE et TRUNCATE refusés par déclencheur ET par droits. UPDATE permis seulement selon la machine à états (en_attente → tire → termine/echec), colonnes d'identité figées.
 * - `resultat` : nombres seulement (aucune adresse e-mail, taille bornée). Les fiches collectées n'y passent pas.
 * - RLS forcée par espace.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS collecte_travaux (
                id            UUID        PRIMARY KEY,
                workspace_id  UUID        NOT NULL REFERENCES workspaces(id),
                systeme       TEXT        NOT NULL CHECK (systeme ~ '^[a-z][a-z0-9_]{1,49}$'),
                site_id       UUID        NULL,
                domaine       CITEXT      NOT NULL CHECK (length(domaine) <= 253),
                statut        TEXT        NOT NULL DEFAULT 'en_attente' CHECK (statut IN ('en_attente','tire','termine','echec')),
                executeur     TEXT        NULL CHECK (executeur IS NULL OR executeur ~ '^[A-Za-z0-9_.-]{1,64}$'),
                cree_le       TIMESTAMPTZ NOT NULL DEFAULT now(),
                tire_le       TIMESTAMPTZ NULL,
                fin_le        TIMESTAMPTZ NULL,
                resultat      JSONB       NOT NULL DEFAULT '{}' CHECK (jsonb_typeof(resultat) = 'object' AND octet_length(resultat::text) <= 4096 AND position('@' IN resultat::text) = 0),
                CONSTRAINT collecte_travaux_espace_id UNIQUE (workspace_id, id),
                CONSTRAINT collecte_travaux_site_fk FOREIGN KEY (workspace_id, site_id) REFERENCES collecte_sites (workspace_id, id)
            )
            SQL);
        DB::statement("CREATE INDEX IF NOT EXISTS collecte_travaux_a_tirer ON collecte_travaux (workspace_id, cree_le) WHERE statut = 'en_attente'");

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION collecte_travaux_jamais_purge() RETURNS trigger AS $f$
            BEGIN
                RAISE EXCEPTION '% : file jamais purgée (DELETE/TRUNCATE refusés)', TG_TABLE_NAME;
            END $f$ LANGUAGE plpgsql SET search_path = pg_catalog, public, pg_temp
            SQL);
        // Machine à états : en_attente → tire ; tire → termine | echec. Rien d'autre (pas de saut en_attente → echec, états finaux figés),
        // et toutes les autres colonnes d'identité sont figées. Un site inactif passe donc par « tire » puis « echec ».
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION collecte_travaux_transitions() RETURNS trigger AS $f$
            BEGIN
                IF NEW.id IS DISTINCT FROM OLD.id OR NEW.workspace_id IS DISTINCT FROM OLD.workspace_id OR NEW.systeme IS DISTINCT FROM OLD.systeme
                   OR NEW.site_id IS DISTINCT FROM OLD.site_id OR NEW.domaine IS DISTINCT FROM OLD.domaine OR NEW.cree_le IS DISTINCT FROM OLD.cree_le THEN
                    RAISE EXCEPTION 'collecte_travaux : colonnes d''identité figées';
                END IF;
                IF OLD.statut = 'en_attente' AND NEW.statut = 'tire' THEN
                    RETURN NEW;
                ELSIF OLD.statut = 'tire' AND NEW.statut IN ('termine', 'echec') THEN
                    IF NEW.executeur IS DISTINCT FROM OLD.executeur OR NEW.tire_le IS DISTINCT FROM OLD.tire_le THEN
                        RAISE EXCEPTION 'collecte_travaux : executeur et tire_le figés après le tirage';
                    END IF;
                    RETURN NEW;
                END IF;
                RAISE EXCEPTION 'collecte_travaux : transition % → % refusée', OLD.statut, NEW.statut;
            END $f$ LANGUAGE plpgsql SET search_path = pg_catalog, public, pg_temp
            SQL);
        DB::statement('DROP TRIGGER IF EXISTS collecte_travaux_transitions ON collecte_travaux');
        DB::statement('CREATE TRIGGER collecte_travaux_transitions BEFORE UPDATE ON collecte_travaux FOR EACH ROW EXECUTE FUNCTION collecte_travaux_transitions()');
        DB::statement('DROP TRIGGER IF EXISTS collecte_travaux_pas_de_suppression ON collecte_travaux');
        DB::statement('CREATE TRIGGER collecte_travaux_pas_de_suppression BEFORE DELETE ON collecte_travaux FOR EACH ROW EXECUTE FUNCTION collecte_travaux_jamais_purge()');
        DB::statement('DROP TRIGGER IF EXISTS collecte_travaux_pas_de_truncate ON collecte_travaux');
        DB::statement('CREATE TRIGGER collecte_travaux_pas_de_truncate BEFORE TRUNCATE ON collecte_travaux FOR EACH STATEMENT EXECUTE FUNCTION collecte_travaux_jamais_purge()');

        DB::statement('ALTER TABLE collecte_travaux ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE collecte_travaux FORCE ROW LEVEL SECURITY');
        DB::statement('DROP POLICY IF EXISTS collecte_travaux_workspace_isolation ON collecte_travaux');
        DB::statement("CREATE POLICY collecte_travaux_workspace_isolation ON collecte_travaux FOR ALL
            USING (workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), ''))
            WITH CHECK (workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), ''))");
        DB::statement("COMMENT ON TABLE collecte_travaux IS 'File des travaux de collecte tirés par l''exécuteur (canal collecte/v1) : jamais purgée, aucune donnée personnelle.'");

        $roleApplicatif = (string) config('database.connections.pgsql_app.username', 'axion_app');
        if ($roleApplicatif !== '' && DB::selectOne('SELECT 1 AS e FROM pg_roles WHERE rolname = ?', [$roleApplicatif]) !== null) {
            $role = '"' . str_replace('"', '""', $roleApplicatif) . '"';
            DB::statement('REVOKE ALL ON public.collecte_travaux FROM ' . $role);
            DB::statement('GRANT SELECT, INSERT, UPDATE ON public.collecte_travaux TO ' . $role);
        }
    }

    /** Retour arrière INERTE : la file est conservée (jamais purgée), aucune protection retirée. */
    public function down(): void
    {
        // Volontairement vide.
    }
};
