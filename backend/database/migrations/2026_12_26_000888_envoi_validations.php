<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Demandes de validation d'expéditeur (filtres anti-spam). ADDITIVE : la liste des classes de retour gagne `validation_demandee`, et une table garde
 * ce qui est à valider à la main puis la décision. Une ligne sans décision = relances en attente. Le lien porte un jeton : chiffré. RLS par espace,
 * aucune suppression, une décision ne se change pas. `down()` refuse d'effacer une ligne existante.
 */
return new class extends Migration
{
    private const CLASSES = "'reponse_humaine','auto_reponse','desinscription','hostile','rebond_dur','rebond_mou'";

    public function up(): void
    {
        $this->classes(self::CLASSES . ",'validation_demandee'");
        DB::unprepared(<<<'SQL'
            CREATE TABLE IF NOT EXISTS envoi_validations (
                id             BIGSERIAL   PRIMARY KEY,
                workspace_id   UUID        NOT NULL REFERENCES workspaces(id),
                evenement_id   BIGINT      NOT NULL UNIQUE REFERENCES envoi_evenements(id),
                inscription_id UUID,
                filtre         TEXT        NOT NULL,
                lien_chiffre   TEXT,
                cree_le        TIMESTAMPTZ NOT NULL DEFAULT now(),
                decision       TEXT        CHECK (decision IN ('valide', 'abandonne', 'reponse')),
                decidee_par    UUID,
                decidee_le     TIMESTAMPTZ,
                FOREIGN KEY (workspace_id, inscription_id) REFERENCES envoi_inscriptions (workspace_id, id),
                CHECK ((decision IS NULL) = (decidee_le IS NULL))
            );
            CREATE UNIQUE INDEX IF NOT EXISTS envoi_validations_en_attente ON envoi_validations (inscription_id) WHERE decision IS NULL;
            CREATE INDEX IF NOT EXISTS envoi_validations_a_traiter ON envoi_validations (workspace_id) WHERE decision IS NULL;
            CREATE OR REPLACE FUNCTION envoi_validations_garde() RETURNS trigger AS $f$
            BEGIN
                IF TG_OP = 'UPDATE' AND OLD.decision IS NULL THEN
                    RETURN NEW;
                END IF;
                RAISE EXCEPTION 'envoi_validations : décision déjà prise, ou suppression refusée';
            END $f$ LANGUAGE plpgsql SET search_path = pg_catalog, public;
            DROP TRIGGER IF EXISTS envoi_validations_garde ON envoi_validations;
            CREATE TRIGGER envoi_validations_garde BEFORE UPDATE OR DELETE ON envoi_validations FOR EACH ROW EXECUTE FUNCTION envoi_validations_garde();
            DROP TRIGGER IF EXISTS envoi_validations_pas_de_truncate ON envoi_validations;
            CREATE TRIGGER envoi_validations_pas_de_truncate BEFORE TRUNCATE ON envoi_validations FOR EACH STATEMENT EXECUTE FUNCTION envoi_validations_garde();
            ALTER TABLE envoi_validations ENABLE ROW LEVEL SECURITY;
            ALTER TABLE envoi_validations FORCE ROW LEVEL SECURITY;
            DROP POLICY IF EXISTS envoi_validations_workspace_isolation ON envoi_validations;
            CREATE POLICY envoi_validations_workspace_isolation ON envoi_validations FOR ALL
                USING (workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), ''))
                WITH CHECK (workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), ''));
        SQL);
        $role = (string) config('database.connections.pgsql_app.username', 'axion_app');
        if ($role !== '' && DB::selectOne('SELECT 1 AS e FROM pg_roles WHERE rolname = ?', [$role]) !== null) {
            $role = '"' . str_replace('"', '""', $role) . '"';
            DB::statement('REVOKE ALL ON public.envoi_validations FROM ' . $role);
            DB::statement('GRANT SELECT, INSERT, UPDATE (decision, decidee_par, decidee_le) ON public.envoi_validations TO ' . $role);
            DB::statement('GRANT USAGE, SELECT ON SEQUENCE public.envoi_validations_id_seq TO ' . $role);
        }
    }

    public function down(): void
    {
        if (DB::selectOne("SELECT to_regclass('public.envoi_validations') AS t")?->t !== null) {
            if (DB::table('envoi_validations')->exists() || DB::table('envoi_evenements')->where('classe', 'validation_demandee')->exists()) {
                throw new RuntimeException('envoi_validations : des demandes existent, retour refusé (rien n’est effacé).');
            }
            DB::unprepared('DROP TABLE envoi_validations; DROP FUNCTION IF EXISTS envoi_validations_garde();');
        }
        $this->classes(self::CLASSES);
    }

    private function classes(string $liste): void
    {
        DB::unprepared("ALTER TABLE envoi_evenements DROP CONSTRAINT IF EXISTS envoi_evenements_classe_check;
            ALTER TABLE envoi_evenements ADD CONSTRAINT envoi_evenements_classe_check CHECK (classe IN ({$liste}));");
    }
};
