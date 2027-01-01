<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * « Sans contact depuis plus de 3 ans » (AJOUT SEUL) : la liste préparée chaque mois et les décisions prises.
 * La table ne porte ni nom ni adresse : seulement la fiche visée, la date retenue et la décision.
 * DELETE et TRUNCATE refusés au rôle applicatif ; isolement par espace forcé.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Les clés étrangères verrouillent un instant contacts, users et rgpd_requests : attente courte, sinon échec sans rien poser.
        DB::statement("SET LOCAL lock_timeout = '5s'");
        DB::statement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS liste_trois_ans (
                workspace_id       UUID        NOT NULL REFERENCES workspaces(id) ON DELETE CASCADE,
                contact_id         BIGINT      NOT NULL REFERENCES contacts(id) ON DELETE CASCADE,
                dernier_contact_le TIMESTAMPTZ NULL,
                nature             TEXT        NULL,
                retenu             BOOLEAN     NOT NULL DEFAULT true,
                prepare_le         TIMESTAMPTZ NOT NULL,
                decision           TEXT        NULL CHECK (decision IN ('garder', 'effacer', 'a_effacer')),
                decide_le          TIMESTAMPTZ NULL,
                decide_par         UUID        NULL REFERENCES users(id) ON DELETE SET NULL,
                reparait_le        DATE        NULL,
                demande_id         BIGINT      NULL REFERENCES rgpd_requests(id) ON DELETE SET NULL,
                PRIMARY KEY (contact_id, workspace_id)
            )
            SQL);
        DB::statement('CREATE INDEX IF NOT EXISTS liste_trois_ans_ecran ON liste_trois_ans (workspace_id, dernier_contact_le, contact_id) WHERE retenu');

        DB::statement('ALTER TABLE liste_trois_ans ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE liste_trois_ans FORCE ROW LEVEL SECURITY');
        DB::statement('DROP POLICY IF EXISTS liste_trois_ans_workspace_isolation ON liste_trois_ans');
        DB::statement("CREATE POLICY liste_trois_ans_workspace_isolation ON liste_trois_ans FOR ALL
            USING (workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), ''))
            WITH CHECK (workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), ''))");

        $roleApplicatif = (string) config('database.connections.pgsql_app.username', 'axion_app');
        if ($roleApplicatif !== '' && DB::selectOne('SELECT 1 AS e FROM pg_roles WHERE rolname = ?', [$roleApplicatif]) !== null) {
            $role = '"' . str_replace('"', '""', $roleApplicatif) . '"';
            DB::statement('REVOKE ALL ON public.liste_trois_ans FROM ' . $role);
            DB::statement('GRANT SELECT, INSERT, UPDATE ON public.liste_trois_ans TO ' . $role);
        }
    }

    /** Retour arrière réel, refusé dès qu'une décision est enregistrée. */
    public function down(): void
    {
        DB::statement('SET LOCAL row_security = off');
        DB::statement("SET LOCAL lock_timeout = '5s'");
        if (DB::selectOne("SELECT to_regclass('public.liste_trois_ans') AS t")->t === null) {
            return;
        }
        if (DB::table('liste_trois_ans')->whereNotNull('decision')->exists()) {
            throw new RuntimeException('Retour arrière refusé : des décisions sont enregistrées dans liste_trois_ans.');
        }
        DB::statement('DROP TABLE liste_trois_ans');
    }
};
