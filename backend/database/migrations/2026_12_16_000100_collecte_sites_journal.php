<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * V1-40 — table `collecte_sites_journal` : journal PAR SITE des changements de réglages.
 * MIGRATION SEULE : rien ne l'écrit encore (ReglagesSite l'écrira dans une PR suivante). ADDITIF SEULEMENT. `down()` inerte.
 *
 * - Une ligne par champ modifié : `champ`, valeur `avant`, valeur `apres` (JSONB, 2 048 octets au plus chacune), auteur `par`,
 *   décision citée `decision_ref` (D1, D2…), horodatage `le`.
 * - Ajout seul : UPDATE, DELETE et TRUNCATE refusés par déclencheur (fonction `collecte_ajout_seul()` de V1-35) ; le rôle
 *   applicatif n'a que SELECT et INSERT.
 * - `par` sans clé étrangère vers `users` : un ON DELETE SET NULL serait une mise à jour, refusée par l'ajout seul, et
 *   bloquerait l'effacement d'un utilisateur ; le journal garde l'uuid tel quel.
 * - `site_id` : clé étrangère composite (workspace_id, site_id) vers `collecte_sites` (un site d'un autre espace est refusé).
 * - RLS forcée, même policy que les autres tables de l'espace (`app.current_workspace_id`).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS collecte_sites_journal (
                id            UUID        PRIMARY KEY DEFAULT gen_random_uuid(),
                workspace_id  UUID        NOT NULL REFERENCES workspaces(id),
                site_id       UUID        NOT NULL,
                champ         TEXT        NOT NULL CHECK (champ IN ('nom','reseau','statut','secteur_defaut','cible_defaut','qualite_defaut',
                                              'clic_autorise','respect_robots','plafond_jour','plafond_passage','delai_ms','concurrence',
                                              'plage_horaire','jours','cgu_lues_le')),
                avant         JSONB       NULL CHECK (avant IS NULL OR octet_length(avant::TEXT) <= 2048),
                apres         JSONB       NULL CHECK (apres IS NULL OR octet_length(apres::TEXT) <= 2048),
                par           UUID        NOT NULL,
                decision_ref  TEXT        NULL CHECK (decision_ref IS NULL OR decision_ref ~ '^D[0-9]{1,3}$'),
                le            TIMESTAMPTZ NOT NULL DEFAULT now(),
                CONSTRAINT collecte_sites_journal_site_fk FOREIGN KEY (workspace_id, site_id) REFERENCES collecte_sites (workspace_id, id)
            )
            SQL);
        DB::statement('CREATE INDEX IF NOT EXISTS collecte_sites_journal_par_site ON collecte_sites_journal (workspace_id, site_id, le DESC)');

        DB::statement('DROP TRIGGER IF EXISTS collecte_sites_journal_ajout_seul ON collecte_sites_journal');
        DB::statement('CREATE TRIGGER collecte_sites_journal_ajout_seul BEFORE UPDATE OR DELETE ON collecte_sites_journal FOR EACH ROW EXECUTE FUNCTION collecte_ajout_seul()');
        DB::statement('DROP TRIGGER IF EXISTS collecte_sites_journal_pas_de_truncate ON collecte_sites_journal');
        DB::statement('CREATE TRIGGER collecte_sites_journal_pas_de_truncate BEFORE TRUNCATE ON collecte_sites_journal FOR EACH STATEMENT EXECUTE FUNCTION collecte_ajout_seul()');

        DB::statement('ALTER TABLE collecte_sites_journal ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE collecte_sites_journal FORCE ROW LEVEL SECURITY');
        DB::statement('DROP POLICY IF EXISTS collecte_sites_journal_workspace_isolation ON collecte_sites_journal');
        DB::statement("CREATE POLICY collecte_sites_journal_workspace_isolation ON collecte_sites_journal FOR ALL
            USING (workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), ''))
            WITH CHECK (workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), ''))");
        DB::statement("COMMENT ON TABLE collecte_sites_journal IS 'Journal par site des changements de réglages, ajout seul (UPDATE/DELETE/TRUNCATE refusés).'");

        $roleApplicatif = (string) config('database.connections.pgsql_app.username', 'axion_app');
        if ($roleApplicatif !== '' && DB::selectOne('SELECT 1 AS e FROM pg_roles WHERE rolname = ?', [$roleApplicatif]) !== null) {
            $role = '"' . str_replace('"', '""', $roleApplicatif) . '"';
            DB::statement('REVOKE ALL ON public.collecte_sites_journal FROM ' . $role);
            DB::statement('GRANT SELECT, INSERT ON public.collecte_sites_journal TO ' . $role);
        }
    }

    /** Retour arrière INERTE : le journal est conservé (ajout seul), aucune protection retirée. */
    public function down(): void
    {
        // Volontairement vide.
    }
};
