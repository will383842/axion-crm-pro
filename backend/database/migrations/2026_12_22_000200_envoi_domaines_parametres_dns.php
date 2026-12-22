<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Envoi C4 (PR-10) — paramètres DNS ATTENDUS par domaine d'envoi et par espace, et dernier résultat du contrôle.
 * AJOUT SEUL : une table nouvelle, aucune donnée existante lue, réécrite ni effacée. Aucune fonction SQL (donc aucun
 * `search_path` à fixer). Le rôle applicatif lit, insère et met à jour : jamais de DELETE ni de TRUNCATE.
 * Une ligne par (espace, domaine, rôle) : TOUS les rôles du plan (spf, dkim, dmarc, helo, ptr, mta_sts, tls_rpt, bounce_mx, bounce_spf), pour que
 * `pret` porte sur le rapport complet. Table = DERNIER état seulement (l'historique reste dans `envoi_controles_dns`, ajout seul). `down()` inerte ; `up()` rejouable.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE IF NOT EXISTS envoi_domaines_parametres_dns (
                id               BIGSERIAL   PRIMARY KEY,
                workspace_id     UUID        NOT NULL REFERENCES workspaces(id),
                domaine          TEXT        NOT NULL,
                role             TEXT        NOT NULL CHECK (role IN ('spf', 'dkim', 'dmarc', 'helo', 'ptr', 'mta_sts', 'tls_rpt', 'bounce_mx', 'bounce_spf')),
                valeur_attendue  TEXT        NOT NULL DEFAULT '',
                selecteur_dkim   TEXT,
                valeur_lue       TEXT,
                conforme         BOOLEAN,
                points           TEXT        NOT NULL DEFAULT '{}', -- JSON en texte : code du point => statut (garde RGPD : pas de JSONB)
                controle_le      TIMESTAMPTZ,
                cree_le          TIMESTAMPTZ NOT NULL DEFAULT now(),
                UNIQUE (workspace_id, domaine, role)
            );
            ALTER TABLE envoi_domaines_parametres_dns ENABLE ROW LEVEL SECURITY;
            ALTER TABLE envoi_domaines_parametres_dns FORCE ROW LEVEL SECURITY;
            DROP POLICY IF EXISTS envoi_domaines_parametres_dns_workspace_isolation ON envoi_domaines_parametres_dns;
            CREATE POLICY envoi_domaines_parametres_dns_workspace_isolation ON envoi_domaines_parametres_dns FOR ALL
                USING (workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), ''))
                WITH CHECK (workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), ''));
        SQL);

        $roleApplicatif = (string) config('database.connections.pgsql_app.username', 'axion_app');
        if ($roleApplicatif !== '' && DB::selectOne('SELECT 1 AS e FROM pg_roles WHERE rolname = ?', [$roleApplicatif]) !== null) {
            $role = '"' . str_replace('"', '""', $roleApplicatif) . '"';
            DB::statement('REVOKE DELETE, TRUNCATE ON public.envoi_domaines_parametres_dns FROM ' . $role);
            DB::statement('GRANT SELECT, INSERT, UPDATE ON public.envoi_domaines_parametres_dns TO ' . $role);
            DB::statement('GRANT USAGE, SELECT ON SEQUENCE public.envoi_domaines_parametres_dns_id_seq TO ' . $role);
        }
    }

    /** Retour arrière INERTE : la table et ses lignes sont conservées. */
    public function down(): void {}
};
