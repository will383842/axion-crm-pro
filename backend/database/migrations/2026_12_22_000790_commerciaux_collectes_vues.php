<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * V3-10 — dernière vue d'un commercial collecté, PAR SITE (`commerciaux_collectes_vues`). ADDITIF SEULEMENT. `down()` inerte.
 *
 * Aucune colonne existante ne convenait : les sources sont en ajout seul et `modifie_le` bouge aussi à la correction manuelle.
 * « N'est plus sur le site » reste `commerciaux_collectes.absente_depuis` (déjà là), posée quand AUCUN site ne montre plus la fiche.
 * Identifiants et dates seulement (aucune coordonnée). Sans clé étrangère vers la fiche (la fusion de doublons en supprime).
 * Rien ne se supprime : DELETE et TRUNCATE refusés. RLS activée et forcée.
 */
return new class extends Migration
{
    public function up(): void
    {
        $t = 'commerciaux_collectes_vues';
        DB::statement(<<<SQL
            CREATE TABLE IF NOT EXISTS {$t} (
                workspace_id        UUID        NOT NULL REFERENCES workspaces(id),
                commercial_id       UUID        NOT NULL,
                site_id             UUID        NOT NULL,
                vue_le              TIMESTAMPTZ NULL,
                disparue_le         TIMESTAMPTZ NULL,
                passage_id          UUID        NULL,
                premier_passage_id  UUID        NULL,
                revenue_passage_id  UUID        NULL,
                PRIMARY KEY (workspace_id, commercial_id, site_id)
            )
            SQL);
        DB::statement(<<<SQL
            CREATE OR REPLACE FUNCTION {$t}_jamais_purge() RETURNS trigger AS \$f\$
            BEGIN
                RAISE EXCEPTION '% : DELETE/TRUNCATE refusés', TG_TABLE_NAME;
            END \$f\$ LANGUAGE plpgsql SET search_path = pg_catalog, public, pg_temp
            SQL);
        DB::statement("DROP TRIGGER IF EXISTS {$t}_pas_de_suppression ON {$t}");
        DB::statement("CREATE TRIGGER {$t}_pas_de_suppression BEFORE DELETE ON {$t} FOR EACH ROW EXECUTE FUNCTION {$t}_jamais_purge()");
        DB::statement("DROP TRIGGER IF EXISTS {$t}_pas_de_truncate ON {$t}");
        DB::statement("CREATE TRIGGER {$t}_pas_de_truncate BEFORE TRUNCATE ON {$t} FOR EACH STATEMENT EXECUTE FUNCTION {$t}_jamais_purge()");

        DB::statement("ALTER TABLE {$t} ENABLE ROW LEVEL SECURITY");
        DB::statement("ALTER TABLE {$t} FORCE ROW LEVEL SECURITY");
        DB::statement("DROP POLICY IF EXISTS {$t}_workspace_isolation ON {$t}");
        DB::statement("CREATE POLICY {$t}_workspace_isolation ON {$t} FOR ALL
            USING (workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), ''))
            WITH CHECK (workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), ''))");

        $roleApplicatif = (string) config('database.connections.pgsql_app.username', 'axion_app');
        if ($roleApplicatif !== '' && DB::selectOne('SELECT 1 AS e FROM pg_roles WHERE rolname = ?', [$roleApplicatif]) !== null) {
            $role = '"' . str_replace('"', '""', $roleApplicatif) . '"';
            DB::statement("REVOKE ALL ON public.{$t} FROM " . $role);
            DB::statement("GRANT SELECT, INSERT, UPDATE ON public.{$t} TO " . $role);
        }
    }

    /** Retour arrière INERTE : dates conservées. */
    public function down(): void
    {
        // Volontairement vide.
    }
};
