<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * V2-35 — propositions de rapprochement entre candidats (anciens candidats arrivés avant le 19/09 : même
 * empreinte d'e-mail). ADDITIF SEULEMENT. `down()` inerte. JAMAIS de fusion automatique : une ligne est une
 * PROPOSITION `en_attente`, qu'un humain confirme ou refuse ; confirmer n'écrit rien d'autre ici.
 *
 * - L'empreinte est un sha256 de l'adresse normalisée : l'adresse elle-même n'est jamais recopiée.
 * - Jamais supprimé : DELETE et TRUNCATE refusés (fonction `collecte_jamais_supprime()` de V1-35).
 * - RLS forcée, même policy que les autres tables d'espace.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS candidats_rapprochements (
                id                      BIGSERIAL   PRIMARY KEY,
                workspace_id            UUID        NOT NULL REFERENCES workspaces(id),
                candidat_reference_id   BIGINT      NOT NULL REFERENCES candidates(id),
                candidat_doublon_id     BIGINT      NOT NULL REFERENCES candidates(id),
                empreinte_email         TEXT        NOT NULL CHECK (empreinte_email ~ '^[0-9a-f]{64}$'),
                statut                  TEXT        NOT NULL DEFAULT 'en_attente' CHECK (statut IN ('en_attente','confirmee','refusee')),
                decide_par              BIGINT      NULL,
                decide_le               TIMESTAMPTZ NULL,
                cree_le                 TIMESTAMPTZ NOT NULL DEFAULT now(),
                CONSTRAINT candidats_rapprochements_deux_fiches CHECK (candidat_reference_id <> candidat_doublon_id),
                CONSTRAINT candidats_rapprochements_une_paire UNIQUE (workspace_id, candidat_reference_id, candidat_doublon_id)
            )
            SQL);

        DB::statement('DROP TRIGGER IF EXISTS candidats_rapprochements_pas_de_suppression ON candidats_rapprochements');
        DB::statement('CREATE TRIGGER candidats_rapprochements_pas_de_suppression BEFORE DELETE ON candidats_rapprochements FOR EACH ROW EXECUTE FUNCTION collecte_jamais_supprime()');
        DB::statement('DROP TRIGGER IF EXISTS candidats_rapprochements_pas_de_truncate ON candidats_rapprochements');
        DB::statement('CREATE TRIGGER candidats_rapprochements_pas_de_truncate BEFORE TRUNCATE ON candidats_rapprochements FOR EACH STATEMENT EXECUTE FUNCTION collecte_jamais_supprime()');

        DB::statement('ALTER TABLE candidats_rapprochements ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE candidats_rapprochements FORCE ROW LEVEL SECURITY');
        DB::statement('DROP POLICY IF EXISTS candidats_rapprochements_workspace_isolation ON candidats_rapprochements');
        DB::statement("CREATE POLICY candidats_rapprochements_workspace_isolation ON candidats_rapprochements FOR ALL
            USING (workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), ''))
            WITH CHECK (workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), ''))");
        DB::statement("COMMENT ON TABLE candidats_rapprochements IS 'Propositions de rapprochement de candidats (V2-35) : jamais de fusion automatique, jamais supprimé.'");

        $roleApplicatif = (string) config('database.connections.pgsql_app.username', 'axion_app');
        if ($roleApplicatif !== '' && DB::selectOne('SELECT 1 AS e FROM pg_roles WHERE rolname = ?', [$roleApplicatif]) !== null) {
            $role = '"' . str_replace('"', '""', $roleApplicatif) . '"';
            DB::statement('REVOKE ALL ON public.candidats_rapprochements FROM ' . $role);
            DB::statement('GRANT SELECT, INSERT, UPDATE ON public.candidats_rapprochements TO ' . $role);
            DB::statement('GRANT USAGE, SELECT ON SEQUENCE public.candidats_rapprochements_id_seq TO ' . $role);
        }
    }

    /** Retour arrière INERTE : aucune proposition ni décision n'est effacée. */
    public function down(): void
    {
        // Volontairement vide.
    }
};
