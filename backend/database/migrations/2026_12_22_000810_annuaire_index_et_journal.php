<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * V4-01 — annuaire de l'espace apporteur : l'index de recherche et le journal des appels. AJOUTS SEULS.
 *
 * INDEX `idx_companies_annuaire` (espace, NAF, code postal) sur les fiches non supprimées. `text_pattern_ops` :
 * le préfixe de code postal (`LIKE '38%'`) est servi quelle que soit la collation. Patron de 2026_08_20_160000 :
 * `CONCURRENTLY` hors transaction (aucune écriture bloquée ; un index resté INVALIDE est retiré puis reconstruit).
 *
 * TABLE `espace_apporteur_journal` : une ligne par appel authentifié de l'annuaire. AUCUNE colonne n'identifie un
 * apporteur, et rien qui permette de le recouper (ni adresse IP, ni clé, ni nonce, ni texte libre : chaque filtre
 * a sa forme fermée). `company_id` sans clé étrangère : le journal survit à la fiche. Jamais purgée : UPDATE,
 * DELETE et TRUNCATE refusés (`collecte_ajout_seul()`), RLS forcée, rôle applicatif SELECT et INSERT seulement.
 *
 * `down()` retire l'index (aucune donnée) et GARDE le journal. `up()` rejouable.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const INDEX = 'idx_companies_annuaire';

    /** En test (NR-17), up()/down() sont rejoués dans une transaction : forme ordinaire. */
    private static function concurremment(): string
    {
        return DB::transactionLevel() === 0 ? ' CONCURRENTLY' : '';
    }

    public function up(): void
    {
        $invalide = DB::selectOne(
            'SELECT 1 AS e FROM pg_index i JOIN pg_class c ON c.oid = i.indexrelid WHERE c.relname = ? AND NOT i.indisvalid',
            [self::INDEX],
        );
        if ($invalide !== null) {
            DB::statement('DROP INDEX' . self::concurremment() . ' IF EXISTS ' . self::INDEX);
        }
        DB::statement('CREATE INDEX' . self::concurremment() . ' IF NOT EXISTS ' . self::INDEX
            . ' ON companies (workspace_id, naf, postcode text_pattern_ops) WHERE deleted_at IS NULL');

        DB::transaction(function (): void {
            DB::statement(<<<'SQL'
                CREATE TABLE IF NOT EXISTS espace_apporteur_journal (
                    id            UUID        PRIMARY KEY DEFAULT gen_random_uuid(),
                    workspace_id  UUID        NOT NULL REFERENCES workspaces(id),
                    geste         TEXT        NOT NULL CHECK (geste IN ('recherche','fiche')),
                    statut        SMALLINT    NOT NULL CHECK (statut IN (200,400,404)),
                    nb_resultats  INTEGER     NULL CHECK (nb_resultats >= 0),
                    page          INTEGER     NULL CHECK (page >= 1),
                    naf           TEXT        NULL CHECK (naf ~ '^[0-9]{2}\.[0-9]{2}[A-Z]$'),
                    departement   TEXT        NULL CHECK (departement ~ '^([0-9]{2}|2[AB]|97[0-9])$'),
                    code_postal   TEXT        NULL CHECK (code_postal ~ '^[0-9]{5}$'),
                    company_id    BIGINT      NULL,
                    cree_le       TIMESTAMPTZ NOT NULL DEFAULT clock_timestamp()
                )
                SQL);
            DB::statement('CREATE INDEX IF NOT EXISTS espace_apporteur_journal_par_date ON espace_apporteur_journal (workspace_id, cree_le)');

            DB::statement('DROP TRIGGER IF EXISTS espace_apporteur_journal_ajout_seul ON espace_apporteur_journal');
            DB::statement('CREATE TRIGGER espace_apporteur_journal_ajout_seul BEFORE UPDATE OR DELETE ON espace_apporteur_journal FOR EACH ROW EXECUTE FUNCTION collecte_ajout_seul()');
            DB::statement('DROP TRIGGER IF EXISTS espace_apporteur_journal_pas_de_truncate ON espace_apporteur_journal');
            DB::statement('CREATE TRIGGER espace_apporteur_journal_pas_de_truncate BEFORE TRUNCATE ON espace_apporteur_journal FOR EACH STATEMENT EXECUTE FUNCTION collecte_ajout_seul()');

            DB::statement('ALTER TABLE espace_apporteur_journal ENABLE ROW LEVEL SECURITY');
            DB::statement('ALTER TABLE espace_apporteur_journal FORCE ROW LEVEL SECURITY');
            DB::statement('DROP POLICY IF EXISTS espace_apporteur_journal_workspace_isolation ON espace_apporteur_journal');
            DB::statement("CREATE POLICY espace_apporteur_journal_workspace_isolation ON espace_apporteur_journal FOR ALL
                USING (workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), ''))
                WITH CHECK (workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), ''))");
            DB::statement("COMMENT ON TABLE espace_apporteur_journal IS 'Appels de l''annuaire de l''espace apporteur, sans aucun identifiant d''apporteur. Ajout seul, jamais purgé.'");

            $roleApplicatif = (string) config('database.connections.pgsql_app.username', 'axion_app');
            if ($roleApplicatif !== '' && DB::selectOne('SELECT 1 AS e FROM pg_roles WHERE rolname = ?', [$roleApplicatif]) !== null) {
                $role = '"' . str_replace('"', '""', $roleApplicatif) . '"';
                DB::statement('REVOKE ALL ON public.espace_apporteur_journal FROM ' . $role);
                DB::statement('GRANT SELECT, INSERT ON public.espace_apporteur_journal TO ' . $role);
            }
        });
    }

    public function down(): void
    {
        DB::statement('DROP INDEX' . self::concurremment() . ' IF EXISTS ' . self::INDEX);
    }
};
