<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Envoi M2 (PR-6) — masquage et journal des lectures. AJOUT SEUL.
 *  - `envoi_contenus_envoyes` : colonnes `masque_par` et `masque_motif` (`masque_le` existe depuis PR-5). Elles ne se posent qu'avec `masque_le`.
 *  - `envoi_lectures_contenu` : une ligne par déchiffrement (qui, quand, quel contenu, motif), JAMAIS le texte. UPDATE, DELETE et TRUNCATE refusés.
 * Mêmes gardes que 000500 : RLS ENABLE + FORCE par espace, droits par colonne, up() rejouable, down() inerte (aucun DROP).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE envoi_contenus_envoyes ADD COLUMN IF NOT EXISTS masque_par UUID NULL;
            ALTER TABLE envoi_contenus_envoyes ADD COLUMN IF NOT EXISTS masque_motif TEXT NULL;
            DO $c$ BEGIN
                IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'envoi_contenus_envoyes_masque_complet') THEN
                    ALTER TABLE envoi_contenus_envoyes ADD CONSTRAINT envoi_contenus_envoyes_masque_complet
                        CHECK (masque_le IS NOT NULL OR (masque_par IS NULL AND masque_motif IS NULL));
                END IF;
            END $c$;
            -- Règle inverse tenue par la base (et plus seulement par MasquageRegistre) : un masquage porte un auteur et un motif de 1 à 200 caractères.
            DO $c$ BEGIN
                IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'envoi_contenus_envoyes_masque_regle') THEN
                    ALTER TABLE envoi_contenus_envoyes ADD CONSTRAINT envoi_contenus_envoyes_masque_regle
                        CHECK (masque_le IS NULL OR (masque_par IS NOT NULL AND masque_motif IS NOT NULL AND char_length(btrim(masque_motif)) BETWEEN 1 AND 200));
                END IF;
                IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'envoi_contenus_envoyes_masque_par_fk') THEN
                    ALTER TABLE envoi_contenus_envoyes ADD CONSTRAINT envoi_contenus_envoyes_masque_par_fk FOREIGN KEY (masque_par) REFERENCES users (id);
                END IF;
            END $c$;

            CREATE TABLE IF NOT EXISTS envoi_lectures_contenu (
                id           UUID        PRIMARY KEY DEFAULT gen_random_uuid(),
                workspace_id UUID        NOT NULL REFERENCES workspaces(id),
                user_id      UUID        NOT NULL REFERENCES users(id),
                contenu_id   UUID        NOT NULL,
                portee       TEXT        NOT NULL CHECK (portee IN ('objet', 'objet_texte')),
                motif        TEXT        NOT NULL CHECK (char_length(btrim(motif)) > 0 AND char_length(motif) <= 200),
                lu_le        TIMESTAMPTZ NOT NULL DEFAULT now(),
                CONSTRAINT envoi_lectures_contenu_contenu FOREIGN KEY (workspace_id, contenu_id) REFERENCES envoi_contenus_envoyes (workspace_id, id)
            );
            CREATE INDEX IF NOT EXISTS envoi_lectures_contenu_contenu_idx ON envoi_lectures_contenu (workspace_id, contenu_id, lu_le);

            ALTER TABLE envoi_lectures_contenu ENABLE ROW LEVEL SECURITY;
            ALTER TABLE envoi_lectures_contenu FORCE ROW LEVEL SECURITY;
            DROP POLICY IF EXISTS envoi_lectures_contenu_workspace_isolation ON envoi_lectures_contenu;
            CREATE POLICY envoi_lectures_contenu_workspace_isolation ON envoi_lectures_contenu FOR ALL
                USING (workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), ''))
                WITH CHECK (workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), ''));
            DROP TRIGGER IF EXISTS envoi_lectures_contenu_garde ON envoi_lectures_contenu;
            DROP TRIGGER IF EXISTS envoi_lectures_contenu_pas_de_truncate ON envoi_lectures_contenu;
            CREATE TRIGGER envoi_lectures_contenu_garde BEFORE UPDATE OR DELETE ON envoi_lectures_contenu FOR EACH ROW EXECUTE FUNCTION envoi_registre_garde();
            CREATE TRIGGER envoi_lectures_contenu_pas_de_truncate BEFORE TRUNCATE ON envoi_lectures_contenu FOR EACH STATEMENT EXECUTE FUNCTION envoi_registre_garde();
        SQL);

        $roleApplicatif = (string) config('database.connections.pgsql_app.username', 'axion_app');
        if ($roleApplicatif !== '' && DB::selectOne('SELECT 1 AS e FROM pg_roles WHERE rolname = ?', [$roleApplicatif]) !== null) {
            $role = '"' . str_replace('"', '""', $roleApplicatif) . '"';
            DB::statement("REVOKE ALL ON public.envoi_lectures_contenu FROM {$role}");
            DB::statement("GRANT SELECT, INSERT ON public.envoi_lectures_contenu TO {$role}");
            DB::statement("GRANT UPDATE (masque_le, masque_par, masque_motif) ON public.envoi_contenus_envoyes TO {$role}");
        }
    }

    /** Retour arrière INERTE : le journal des lectures est conservé (aucun DROP). */
    public function down(): void {}
};
