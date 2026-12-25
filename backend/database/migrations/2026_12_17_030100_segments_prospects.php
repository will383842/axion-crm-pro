<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * V2-13 — table `segments_prospects` : un segment de prospects apporteurs d'affaires, visé sur UN canal
 * (`email`, `telephone`, `sms`). Le canal `sms` est seulement PRÉPARÉ : aucun envoi n'existe. Le canal
 * `telephone` sert à constituer des listes : aucun appel n'est passé. ADDITIF SEULEMENT, `down()` inerte.
 *
 * - Espace de travail, RLS activée ET forcée.
 * - `criteres` : filtres en JSON (département, région, site…), objet obligatoire.
 * - Rien ne s'efface : un segment se range (`archive_le`), DELETE et TRUNCATE sont refusés en base.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS segments_prospects (
                id           UUID        PRIMARY KEY,
                workspace_id UUID        NOT NULL REFERENCES workspaces(id),
                nom          TEXT        NOT NULL CHECK (length(nom) BETWEEN 1 AND 200),
                canal        TEXT        NOT NULL CHECK (canal IN ('email','telephone','sms')),
                criteres     JSONB       NOT NULL DEFAULT '{}'::jsonb CHECK (jsonb_typeof(criteres) = 'object'),
                archive_le   TIMESTAMPTZ NULL,
                cree_le      TIMESTAMPTZ NOT NULL DEFAULT now(),
                modifie_le   TIMESTAMPTZ NOT NULL DEFAULT now(),
                CONSTRAINT segments_prospects_espace_nom UNIQUE (workspace_id, nom),
                CONSTRAINT segments_prospects_espace_id UNIQUE (workspace_id, id)
            )
            SQL);
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION segments_prospects_garde() RETURNS trigger AS $f$
            BEGIN
                RAISE EXCEPTION '% : suppression refusée (ranger le segment avec archive_le)', TG_TABLE_NAME;
            END $f$ LANGUAGE plpgsql SET search_path = pg_catalog, public, pg_temp
            SQL);
        DB::statement('DROP TRIGGER IF EXISTS segments_prospects_pas_de_suppression ON segments_prospects');
        DB::statement('CREATE TRIGGER segments_prospects_pas_de_suppression BEFORE DELETE ON segments_prospects FOR EACH ROW EXECUTE FUNCTION segments_prospects_garde()');
        DB::statement('DROP TRIGGER IF EXISTS segments_prospects_pas_de_truncate ON segments_prospects');
        DB::statement('CREATE TRIGGER segments_prospects_pas_de_truncate BEFORE TRUNCATE ON segments_prospects FOR EACH STATEMENT EXECUTE FUNCTION segments_prospects_garde()');

        DB::statement('ALTER TABLE segments_prospects ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE segments_prospects FORCE ROW LEVEL SECURITY');
        DB::statement('DROP POLICY IF EXISTS segments_prospects_workspace_isolation ON segments_prospects');
        DB::statement("CREATE POLICY segments_prospects_workspace_isolation ON segments_prospects FOR ALL
            USING (workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), ''))
            WITH CHECK (workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), ''))");
        DB::statement("COMMENT ON TABLE segments_prospects IS 'Segments de prospects par canal (email, telephone, sms prépare) ; jamais supprimés, rangés par archive_le.'");

        $roleApplicatif = (string) config('database.connections.pgsql_app.username', 'axion_app');
        if ($roleApplicatif !== '' && DB::selectOne('SELECT 1 AS e FROM pg_roles WHERE rolname = ?', [$roleApplicatif]) !== null) {
            $role = '"' . str_replace('"', '""', $roleApplicatif) . '"';
            DB::statement('REVOKE ALL ON public.segments_prospects FROM ' . $role);
            DB::statement('GRANT SELECT, INSERT, UPDATE ON public.segments_prospects TO ' . $role);
        }
    }

    /** Retour arrière INERTE : les segments sont conservés. */
    public function down(): void
    {
        // Volontairement vide.
    }
};
