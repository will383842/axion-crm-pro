<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * V1-20 — table `collecte_passages` : journal commun de TOUTES les collectes (mode essai ou réel).
 * MIGRATION SEULE : rien ne la lit ni ne l'écrit encore. ADDITIF SEULEMENT. `down()` inerte.
 *
 * - Jamais purgée : DELETE et TRUNCATE refusés par déclencheur ET par droits (rôle applicatif sans DELETE).
 *   L'UPDATE reste permis : un passage naît « en_cours » puis reçoit sa fin, son issue et ses compteurs.
 * - `systeme` : forme d'une clé du registre (`App\Crm\Collecte\RegistreCollectes`) ; la liste fermée des clés est tenue
 *   par ce registre dans le code (une clé de plus ne demande alors pas de migration).
 * - `site_id` : pas de clé étrangère dans CETTE migration (la table `collecte_sites` n'existait pas encore) ; les clés composites (workspace_id, site_id) et (site_id, recette_version) sont posées ensuite par `2026_12_14_000200_collecte_sites_recettes.php` (V1-35).
 * - `compteurs` : nombres seulement, aucune donnée personnelle (taille bornée, aucune adresse e-mail).
 */
return new class extends Migration
{
    public function up(): void
    {
        $issues = "'en_cours','reussi','echec','arrete_plafond_jour','arrete_plafond_passage','arrete_refus_site','arrete_recette_cassee','arrete_manuel','pause'";

        DB::statement(<<<SQL
            CREATE TABLE IF NOT EXISTS collecte_passages (
                id                       UUID        PRIMARY KEY,
                workspace_id             UUID        NOT NULL REFERENCES workspaces(id),
                systeme                  TEXT        NOT NULL CHECK (systeme ~ '^[a-z][a-z0-9_]{1,49}$'),
                site_id                  UUID        NULL,
                recette_version          INTEGER     NULL CHECK (recette_version > 0),
                mode                     TEXT        NOT NULL CHECK (mode IN ('essai','reel')),
                moteur                   TEXT        NULL CHECK (moteur IN ('http','navigateur')),
                declencheur              TEXT        NOT NULL CHECK (declencheur IN ('planifie','ecran','commande','workflow','externe')),
                lance_par                UUID        NULL REFERENCES users(id) ON DELETE SET NULL,
                debut_le                 TIMESTAMPTZ NOT NULL DEFAULT now(),
                fin_le                   TIMESTAMPTZ NULL,
                issue                    TEXT        NOT NULL DEFAULT 'en_cours' CHECK (issue IN ({$issues})),
                compteurs                JSONB       NOT NULL DEFAULT '{}' CHECK (jsonb_typeof(compteurs) = 'object' AND octet_length(compteurs::text) <= 4096 AND position('@' IN compteurs::text) = 0),
                motif_arret              TEXT        NULL CHECK (motif_arret IS NULL OR (length(motif_arret) <= 300 AND position('@' IN motif_arret) = 0)),
                premier_contact_prevu_le DATE        NULL,
                dedup_key                TEXT        NULL CHECK (dedup_key IS NULL OR length(dedup_key) BETWEEN 8 AND 128),
                CONSTRAINT collecte_passages_fin_apres_debut CHECK (fin_le IS NULL OR fin_le >= debut_le),
                CONSTRAINT collecte_passages_un_par_double_clic UNIQUE (workspace_id, dedup_key),
                CONSTRAINT collecte_passages_espace_id UNIQUE (workspace_id, id)
            )
            SQL);
        DB::statement('CREATE INDEX IF NOT EXISTS collecte_passages_par_systeme ON collecte_passages (workspace_id, systeme, debut_le DESC)');

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION collecte_passages_jamais_purge() RETURNS trigger AS $f$
            BEGIN
                RAISE EXCEPTION '% : journal jamais purgé (DELETE/TRUNCATE refusés)', TG_TABLE_NAME;
            END $f$ LANGUAGE plpgsql SET search_path = pg_catalog, public, pg_temp
            SQL);
        DB::statement('DROP TRIGGER IF EXISTS collecte_passages_pas_de_suppression ON collecte_passages');
        DB::statement('CREATE TRIGGER collecte_passages_pas_de_suppression BEFORE DELETE ON collecte_passages FOR EACH ROW EXECUTE FUNCTION collecte_passages_jamais_purge()');
        DB::statement('DROP TRIGGER IF EXISTS collecte_passages_pas_de_truncate ON collecte_passages');
        DB::statement('CREATE TRIGGER collecte_passages_pas_de_truncate BEFORE TRUNCATE ON collecte_passages FOR EACH STATEMENT EXECUTE FUNCTION collecte_passages_jamais_purge()');

        DB::statement('ALTER TABLE collecte_passages ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE collecte_passages FORCE ROW LEVEL SECURITY');
        DB::statement('DROP POLICY IF EXISTS collecte_passages_workspace_isolation ON collecte_passages');
        DB::statement("CREATE POLICY collecte_passages_workspace_isolation ON collecte_passages FOR ALL
            USING (workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), ''))
            WITH CHECK (workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), ''))");
        DB::statement("COMMENT ON TABLE collecte_passages IS 'Journal commun de toutes les collectes (essai ou réel) : jamais purgé, aucune donnée personnelle.'");

        $roleApplicatif = (string) config('database.connections.pgsql_app.username', 'axion_app');
        if ($roleApplicatif !== '' && DB::selectOne('SELECT 1 AS e FROM pg_roles WHERE rolname = ?', [$roleApplicatif]) !== null) {
            $role = '"' . str_replace('"', '""', $roleApplicatif) . '"';
            DB::statement('REVOKE ALL ON public.collecte_passages FROM ' . $role);
            DB::statement('GRANT SELECT, INSERT, UPDATE ON public.collecte_passages TO ' . $role);
        }
    }

    /** Retour arrière INERTE : le journal est conservé (jamais purgé), aucune protection retirée. */
    public function down(): void
    {
        // Volontairement vide.
    }
};
