<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * V2-06 — classement des commerciaux collectés (secteur, cible, qualité de la personne, confiance). ADDITIF SEULEMENT. `down()` inerte.
 *
 * Une ligne par commercial. Le classement AUTOMATIQUE (`auto_*`, par règles, sans IA) et la CORRECTION MANUELLE (`manuel_*`) sont
 * dans des colonnes séparées : le classeur n'écrit jamais `manuel_*`, et la base refuse de les remettre à NULL une fois posées.
 * Pas de clé étrangère vers `commerciaux_collectes` (la fusion de doublons supprime des lignes : le classement survit).
 * Rien ne se supprime : DELETE et TRUNCATE refusés. RLS activée et forcée. Données fictives seulement.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS commerciaux_collectes_classement (
                workspace_id          UUID        NOT NULL REFERENCES workspaces(id),
                commercial_id         UUID        NOT NULL,
                auto_secteur          TEXT        NULL CHECK (auto_secteur IS NULL OR length(auto_secteur) BETWEEN 1 AND 100),
                auto_cible            TEXT        NULL CHECK (auto_cible IS NULL OR auto_cible IN ('particuliers','entreprises','mixte','non_determinee')),
                auto_qualite_personne TEXT        NULL CHECK (auto_qualite_personne IS NULL OR auto_qualite_personne IN ('agent_commercial','courtier','conseiller','dirigeant','inconnue')),
                auto_confiance        TEXT        NULL CHECK (auto_confiance IS NULL OR auto_confiance IN ('haute','moyenne','basse')),
                auto_regles           JSONB       NOT NULL DEFAULT '[]'::jsonb,
                auto_le               TIMESTAMPTZ NULL,
                manuel_secteur        TEXT        NULL CHECK (manuel_secteur IS NULL OR length(manuel_secteur) BETWEEN 1 AND 100),
                manuel_cible          TEXT        NULL CHECK (manuel_cible IS NULL OR manuel_cible IN ('particuliers','entreprises','mixte','non_determinee')),
                manuel_qualite_personne TEXT      NULL CHECK (manuel_qualite_personne IS NULL OR manuel_qualite_personne IN ('agent_commercial','courtier','conseiller','dirigeant','inconnue')),
                manuel_le             TIMESTAMPTZ NULL,
                cree_le               TIMESTAMPTZ NOT NULL DEFAULT now(),
                PRIMARY KEY (workspace_id, commercial_id)
            )
            SQL);
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION commerciaux_collectes_classement_garde() RETURNS trigger AS $f$
            BEGIN
                IF TG_OP = 'UPDATE' THEN
                    -- Une correction manuelle se remplace par une autre, jamais par du vide, et le classement automatique ne la touche pas.
                    IF OLD.manuel_le IS NOT NULL AND (NEW.manuel_le IS NULL
                        OR (NEW.manuel_secteur IS NULL AND OLD.manuel_secteur IS NOT NULL)
                        OR (NEW.manuel_cible IS NULL AND OLD.manuel_cible IS NOT NULL)
                        OR (NEW.manuel_qualite_personne IS NULL AND OLD.manuel_qualite_personne IS NOT NULL)) THEN
                        RAISE EXCEPTION 'commerciaux_collectes_classement : une correction manuelle ne se retire pas';
                    END IF;
                    RETURN NEW;
                END IF;
                RAISE EXCEPTION 'commerciaux_collectes_classement : DELETE/TRUNCATE refusés';
            END $f$ LANGUAGE plpgsql SET search_path = pg_catalog, public, pg_temp
            SQL);
        DB::statement('DROP TRIGGER IF EXISTS commerciaux_collectes_classement_garde_ligne ON commerciaux_collectes_classement');
        DB::statement('CREATE TRIGGER commerciaux_collectes_classement_garde_ligne BEFORE UPDATE OR DELETE ON commerciaux_collectes_classement FOR EACH ROW EXECUTE FUNCTION commerciaux_collectes_classement_garde()');
        DB::statement('DROP TRIGGER IF EXISTS commerciaux_collectes_classement_pas_de_truncate ON commerciaux_collectes_classement');
        DB::statement('CREATE TRIGGER commerciaux_collectes_classement_pas_de_truncate BEFORE TRUNCATE ON commerciaux_collectes_classement FOR EACH STATEMENT EXECUTE FUNCTION commerciaux_collectes_classement_garde()');

        $t = 'commerciaux_collectes_classement';
        DB::statement("ALTER TABLE {$t} ENABLE ROW LEVEL SECURITY");
        DB::statement("ALTER TABLE {$t} FORCE ROW LEVEL SECURITY");
        DB::statement("DROP POLICY IF EXISTS {$t}_workspace_isolation ON {$t}");
        DB::statement("CREATE POLICY {$t}_workspace_isolation ON {$t} FOR ALL
            USING (workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), ''))
            WITH CHECK (workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), ''))");
        DB::statement("COMMENT ON TABLE {$t} IS 'Classement des commerciaux collectés : auto_* par règles, manuel_* jamais écrasé ; rien ne se supprime.'");

        $roleApplicatif = (string) config('database.connections.pgsql_app.username', 'axion_app');
        if ($roleApplicatif !== '' && DB::selectOne('SELECT 1 AS e FROM pg_roles WHERE rolname = ?', [$roleApplicatif]) !== null) {
            $role = '"' . str_replace('"', '""', $roleApplicatif) . '"';
            DB::statement("REVOKE ALL ON public.{$t} FROM " . $role);
            DB::statement("GRANT SELECT, INSERT, UPDATE ON public.{$t} TO " . $role);
        }
    }

    /** Retour arrière INERTE : classement conservé. */
    public function down(): void
    {
        // Volontairement vide.
    }
};
