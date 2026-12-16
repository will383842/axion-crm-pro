<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * V2-38 — table `entreprises_ne_pas_demarcher` : les entreprises à ne pas démarcher (liste reçue, signée).
 * ADDITIF SEULEMENT. `down()` inerte.
 *
 * - Une ligne par déclaration reçue : SIREN (9 chiffres), SIRET facultatif (14 chiffres, son SIREN en tête), date de fin
 *   facultative (`fin_le`, incluse ; absente = sans fin). AUCUN motif : la liste ne dit jamais pourquoi.
 * - Ajout seul : UPDATE, DELETE et TRUNCATE refusés par déclencheur (fonction `collecte_ajout_seul()` de V1-35). Une levée ou une
 *   prolongation est une NOUVELLE ligne ; la plus récente d'un même (SIREN, SIRET) fait foi. Rien n'est jamais effacé.
 * - `empreinte` : sha256 de « siren|siret|fin_le », à titre d'indication SEULEMENT. Elle n'est PAS unique : exclure, lever, puis
 *   ré-exclure produit trois fois la même empreinte pour la première et la troisième ligne, et la troisième doit s'écrire.
 *   Un rejeu n'écrit rien de plus parce que la dernière ligne connue du même (SIREN, SIRET) porte déjà la même `fin_le`
 *   (voir `NePasDemarcher::recevoir`), pas à cause d'une contrainte d'unicité.
 * - RLS forcée : ÉCRITURE cantonnée à son espace (policy habituelle). LECTURE commune à tous les espaces (policy SELECT
 *   seule) : la liste exclut pour tous les espaces, sans ouvrir aucune écriture hors du sien. Le rôle applicatif n'a que
 *   SELECT et INSERT.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS entreprises_ne_pas_demarcher (
                id            UUID        PRIMARY KEY DEFAULT gen_random_uuid(),
                workspace_id  UUID        NOT NULL REFERENCES workspaces(id),
                siren         CHAR(9)     NOT NULL CHECK (siren ~ '^[0-9]{9}$'),
                siret         CHAR(14)    NULL CHECK (siret IS NULL OR (siret ~ '^[0-9]{14}$' AND left(siret, 9) = siren)),
                fin_le        DATE        NULL,
                empreinte     TEXT        NOT NULL CHECK (empreinte ~ '^[0-9a-f]{64}$'),
                recu_le       TIMESTAMPTZ NOT NULL DEFAULT clock_timestamp()
            )
            SQL);
        DB::statement('CREATE INDEX IF NOT EXISTS entreprises_ne_pas_demarcher_par_siren ON entreprises_ne_pas_demarcher (siren, recu_le DESC)');

        DB::statement('DROP TRIGGER IF EXISTS entreprises_ne_pas_demarcher_ajout_seul ON entreprises_ne_pas_demarcher');
        DB::statement('CREATE TRIGGER entreprises_ne_pas_demarcher_ajout_seul BEFORE UPDATE OR DELETE ON entreprises_ne_pas_demarcher FOR EACH ROW EXECUTE FUNCTION collecte_ajout_seul()');
        DB::statement('DROP TRIGGER IF EXISTS entreprises_ne_pas_demarcher_pas_de_truncate ON entreprises_ne_pas_demarcher');
        DB::statement('CREATE TRIGGER entreprises_ne_pas_demarcher_pas_de_truncate BEFORE TRUNCATE ON entreprises_ne_pas_demarcher FOR EACH STATEMENT EXECUTE FUNCTION collecte_ajout_seul()');

        DB::statement('ALTER TABLE entreprises_ne_pas_demarcher ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE entreprises_ne_pas_demarcher FORCE ROW LEVEL SECURITY');
        DB::statement('DROP POLICY IF EXISTS entreprises_ne_pas_demarcher_workspace_isolation ON entreprises_ne_pas_demarcher');
        DB::statement("CREATE POLICY entreprises_ne_pas_demarcher_workspace_isolation ON entreprises_ne_pas_demarcher FOR ALL
            USING (workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), ''))
            WITH CHECK (workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), ''))");
        // Lecture commune (la liste vaut pour tous les espaces) ; les policies se cumulent (OU) : l'écriture reste celle ci-dessus.
        DB::statement('DROP POLICY IF EXISTS entreprises_ne_pas_demarcher_lecture_commune ON entreprises_ne_pas_demarcher');
        DB::statement('CREATE POLICY entreprises_ne_pas_demarcher_lecture_commune ON entreprises_ne_pas_demarcher FOR SELECT USING (true)');
        DB::statement("COMMENT ON TABLE entreprises_ne_pas_demarcher IS 'Entreprises à ne pas démarcher (liste reçue, sans motif), ajout seul (UPDATE/DELETE/TRUNCATE refusés).'");

        $roleApplicatif = (string) config('database.connections.pgsql_app.username', 'axion_app');
        if ($roleApplicatif !== '' && DB::selectOne('SELECT 1 AS e FROM pg_roles WHERE rolname = ?', [$roleApplicatif]) !== null) {
            $role = '"' . str_replace('"', '""', $roleApplicatif) . '"';
            DB::statement('REVOKE ALL ON public.entreprises_ne_pas_demarcher FROM ' . $role);
            DB::statement('GRANT SELECT, INSERT ON public.entreprises_ne_pas_demarcher TO ' . $role);
        }
    }

    /** Retour arrière INERTE : la liste est conservée (ajout seul), aucune protection retirée. */
    public function down(): void
    {
        // Volontairement vide.
    }
};
