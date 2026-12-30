<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Relations LinkedIn, table d'ATTENTE à part (AJOUT SEUL). Une relation sans entreprise n'est pas un contact : elle le
 * devient le jour où on la rattache. Aucun lecteur d'envoi, de campagne, de segment, de liste ni d'export ne la lit.
 *
 * - une personne par profil et par propriétaire (`profil_empreinte` ; sans lien sûr : empreinte du nom et de la date) ;
 * - `etat` : `a_rattacher`, `a_trancher`, `rattachee` (le nom est alors sur le contact), `retiree` (nom et profil vidés,
 *   l'empreinte reste pour que la personne ne revienne pas) ;
 * - DELETE et TRUNCATE refusés ; isolement par espace forcé. `up()` rejouable, `down()` inerte.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS relations_linkedin (
                id               BIGSERIAL   PRIMARY KEY,
                workspace_id     UUID        NOT NULL REFERENCES workspaces(id),
                utilisateur_id   UUID        NOT NULL REFERENCES users(id),
                profil           TEXT        NULL,
                profil_empreinte TEXT        NOT NULL CHECK (profil_empreinte <> ''),
                prenom           TEXT        NULL,
                nom              TEXT        NULL,
                relation_le      DATE        NULL,
                etat             TEXT        NOT NULL CHECK (etat IN ('a_rattacher','a_trancher','rattachee','retiree')),
                contact_id       BIGINT      NULL REFERENCES contacts(id) ON DELETE SET NULL,
                vue_le           TIMESTAMPTZ NOT NULL DEFAULT now(),
                lot              UUID        NOT NULL,
                created_at       TIMESTAMPTZ NOT NULL DEFAULT now(),
                updated_at       TIMESTAMPTZ NOT NULL DEFAULT now(),
                CONSTRAINT relations_linkedin_une_par_profil UNIQUE (workspace_id, utilisateur_id, profil_empreinte),
                CONSTRAINT relations_linkedin_retiree_vide CHECK (etat <> 'retiree' OR (prenom IS NULL AND nom IS NULL AND profil IS NULL))
            )
            SQL);
        DB::statement('CREATE INDEX IF NOT EXISTS relations_linkedin_liste ON relations_linkedin (workspace_id, utilisateur_id, etat, relation_le DESC, id DESC)');
        DB::statement('CREATE INDEX IF NOT EXISTS relations_linkedin_contact ON relations_linkedin (contact_id) WHERE contact_id IS NOT NULL');

        foreach (['DELETE' => 'FOR EACH ROW', 'TRUNCATE' => 'FOR EACH STATEMENT'] as $geste => $portee) {
            $nom = 'relations_linkedin_pas_de_' . strtolower($geste);
            DB::statement("DROP TRIGGER IF EXISTS {$nom} ON relations_linkedin");
            DB::statement("CREATE TRIGGER {$nom} BEFORE {$geste} ON relations_linkedin {$portee} EXECUTE FUNCTION collecte_jamais_supprime()");
        }
        DB::statement('ALTER TABLE relations_linkedin ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE relations_linkedin FORCE ROW LEVEL SECURITY');
        DB::statement('DROP POLICY IF EXISTS relations_linkedin_workspace_isolation ON relations_linkedin');
        DB::statement("CREATE POLICY relations_linkedin_workspace_isolation ON relations_linkedin FOR ALL
            USING (workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), ''))
            WITH CHECK (workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), ''))");
        DB::statement("COMMENT ON TABLE relations_linkedin IS 'Relations LinkedIn en attente de rattachement : jamais lues par l''envoi, les campagnes, les segments, les listes ni les exports.'");

        $roleApplicatif = (string) config('database.connections.pgsql_app.username', 'axion_app');
        if ($roleApplicatif !== '' && DB::selectOne('SELECT 1 AS e FROM pg_roles WHERE rolname = ?', [$roleApplicatif]) !== null) {
            $role = '"' . str_replace('"', '""', $roleApplicatif) . '"';
            DB::statement('REVOKE ALL ON public.relations_linkedin FROM ' . $role);
            DB::statement('GRANT SELECT, INSERT, UPDATE ON public.relations_linkedin TO ' . $role);
            DB::statement('GRANT USAGE, SELECT ON SEQUENCE public.relations_linkedin_id_seq TO ' . $role);
        }
    }

    /** Retour arrière INERTE : aucune donnée effacée. */
    public function down(): void {}
};
