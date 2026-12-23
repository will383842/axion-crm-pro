<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * V2-36c — indicateurs des apporteurs (lus par le seul constructeur de segments) et journal des validations
 * de campagne (G5). ADDITIF. Aucune colonne bancaire, de taux, de palier ni de commission (G17).
 * DELETE et TRUNCATE refusés ; le journal est en ajout seul (UPDATE refusé par déclencheur, pour tout rôle). RLS forcée.
 *
 * Données personnelles : un apporteur peut être un particulier, et ses ventes par jour sont alors les siennes.
 * Conservation : aucune purge ; chaque message remplace l'état précédent ; la durée reste à fixer.
 * Vider sur demande (dans le contexte de l'espace) : UPDATE reseau_apporteurs_indicateurs
 * SET ventes = '[]', cooptations = 0, departement = NULL WHERE workspace_id = ? AND apporteur_id = ?.
 * L'émetteur doit cesser d'envoyer cet apporteur, sinon un message plus récent les réécrit.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS reseau_apporteurs_indicateurs (
                workspace_id  UUID        NOT NULL REFERENCES workspaces(id),
                apporteur_id  UUID        NOT NULL,
                departement   TEXT        NULL,
                cooptations   INTEGER     NOT NULL CHECK (cooptations >= 0),
                ventes        JSONB       NOT NULL DEFAULT '[]'::jsonb CHECK (jsonb_typeof(ventes) = 'array'),
                emis_le       TIMESTAMPTZ NOT NULL,
                modifie_le    TIMESTAMPTZ NOT NULL DEFAULT now(),
                PRIMARY KEY (workspace_id, apporteur_id),
                FOREIGN KEY (workspace_id, apporteur_id) REFERENCES reseau_apporteurs (workspace_id, id)
            )
            SQL);
        DB::statement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS reseau_campagnes_validations (
                id            UUID        PRIMARY KEY DEFAULT gen_random_uuid(),
                workspace_id  UUID        NOT NULL REFERENCES workspaces(id),
                nom           TEXT        NOT NULL,
                texte         TEXT        NOT NULL,
                criteres      JSONB       NOT NULL,
                flux          TEXT        NOT NULL DEFAULT 'reseau' CHECK (flux = 'reseau'),
                destinataires INTEGER     NOT NULL CHECK (destinataires > 0),
                avertissement TEXT        NULL,
                valide_par    UUID        NOT NULL,
                valide_le     TIMESTAMPTZ NOT NULL DEFAULT now()
            )
            SQL);

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION reseau_campagnes_validations_ajout_seul() RETURNS trigger AS $f$
            BEGIN
                RAISE EXCEPTION 'reseau_campagnes_validations : ajout seulement (UPDATE refusé)';
            END $f$ LANGUAGE plpgsql SET search_path = pg_catalog, public
            SQL);
        DB::statement('DROP TRIGGER IF EXISTS reseau_campagnes_validations_pas_de_update ON reseau_campagnes_validations');
        DB::statement('CREATE TRIGGER reseau_campagnes_validations_pas_de_update BEFORE UPDATE ON reseau_campagnes_validations
            FOR EACH ROW EXECUTE FUNCTION reseau_campagnes_validations_ajout_seul()');

        $roleApplicatif = (string) config('database.connections.pgsql_app.username', 'axion_app');
        $role = DB::selectOne('SELECT 1 AS e FROM pg_roles WHERE rolname = ?', [$roleApplicatif]) !== null
            ? '"' . str_replace('"', '""', $roleApplicatif) . '"'
            : null;

        foreach (['reseau_apporteurs_indicateurs' => 'SELECT, INSERT, UPDATE', 'reseau_campagnes_validations' => 'SELECT, INSERT'] as $table => $droits) {
            foreach (['DELETE' => 'FOR EACH ROW', 'TRUNCATE' => 'FOR EACH STATEMENT'] as $geste => $portee) {
                $nom = $table . '_pas_de_' . strtolower($geste);
                DB::statement("DROP TRIGGER IF EXISTS {$nom} ON {$table}");
                DB::statement("CREATE TRIGGER {$nom} BEFORE {$geste} ON {$table} {$portee} EXECUTE FUNCTION collecte_jamais_supprime()");
            }
            DB::statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
            DB::statement("ALTER TABLE {$table} FORCE ROW LEVEL SECURITY");
            DB::statement("DROP POLICY IF EXISTS {$table}_workspace_isolation ON {$table}");
            DB::statement("CREATE POLICY {$table}_workspace_isolation ON {$table} FOR ALL
                USING (workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), ''))
                WITH CHECK (workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), ''))");
            if ($role !== null) {
                DB::statement("REVOKE ALL ON public.{$table} FROM {$role}");
                DB::statement("GRANT {$droits} ON public.{$table} TO {$role}");
            }
        }
    }

    /** Retour arrière INERTE : aucune donnée effacée, aucune protection retirée. */
    public function down(): void
    {
        // Volontairement vide.
    }
};
