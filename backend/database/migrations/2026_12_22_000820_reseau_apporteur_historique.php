<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * V4-12 — `reseau_apporteur_historique` : l'historique des apporteurs par entreprise, reçu plus tard du site et lu
 * par le propriétaire. MIGRATION SEULE : rien ne la lit ni ne l'écrit encore. ADDITIF SEULEMENT.
 *
 * - Espace « reseau-apporteurs ». `apporteur_ref` = `site:apporteur:<uuid>`, SANS clé étrangère vers
 *   `reseau_apporteurs` (décision) : une ligne reçue avant la fiche de l'apporteur n'est jamais perdue. Le nom
 *   s'obtient par jointure à la lecture (« apporteur inconnu » sinon). Aucun nom, IBAN, pièce ni montant ici.
 * - `etat` : les 8 états d'attribution convenus avec le site (événement `reseau_attribution_historique`).
 * - Entreprise : `siren` obligatoire, `siret` facultatif (et alors de ce SIREN). Pas de clé vers `companies`, qui
 *   est dans un autre espace et peut ne pas connaître encore l'entreprise.
 * - `event_id` (présentation + état, texte opaque) unique par espace : un rejeu ne crée pas de doublon (`ON CONFLICT DO NOTHING`).
 * - Ajout seul : UPDATE, DELETE et TRUNCATE refusés ; le rôle applicatif n'a que SELECT et INSERT.
 * - `down()` retire la table SEULEMENT si elle est vide ; sinon il refuse : jamais de purge.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE IF NOT EXISTS reseau_apporteur_historique (
                id             BIGSERIAL   PRIMARY KEY,
                workspace_id   UUID        NOT NULL REFERENCES workspaces(id),
                event_id       TEXT        NOT NULL,
                apporteur_ref  TEXT        NOT NULL,
                siren          CHAR(9)     NOT NULL,
                siret          CHAR(14)    NULL,
                etat           TEXT        NOT NULL,
                survenu_le     TIMESTAMPTZ NOT NULL,
                recu_le        TIMESTAMPTZ NOT NULL DEFAULT now(),
                CONSTRAINT reseau_apporteur_historique_event_id_check CHECK (event_id ~ '^[A-Za-z0-9_:.-]{8,128}$'),
                CONSTRAINT reseau_apporteur_historique_apporteur_ref_check CHECK (apporteur_ref ~ '^site:apporteur:[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$'),
                CONSTRAINT reseau_apporteur_historique_siren_check CHECK (siren ~ '^[0-9]{9}$'),
                CONSTRAINT reseau_apporteur_historique_siret_check CHECK (siret IS NULL OR (siret ~ '^[0-9]{14}$' AND left(siret, 9) = siren)),
                CONSTRAINT reseau_apporteur_historique_etat_check CHECK (etat IN (
                    'declaree', 'reservee', 'validee', 'echue', 'reprise', 'etendue', 'affectee', 'forcee'
                )),
                CONSTRAINT reseau_apporteur_historique_survenu_le_check CHECK (isfinite(survenu_le)),
                CONSTRAINT reseau_apporteur_historique_evenement_unique UNIQUE (workspace_id, event_id)
            );
            CREATE INDEX IF NOT EXISTS reseau_apporteur_historique_entreprise
                ON reseau_apporteur_historique (workspace_id, siren, survenu_le DESC);
            COMMENT ON TABLE reseau_apporteur_historique IS 'V4-12 : historique des apporteurs par entreprise. Référence opaque seulement ; ajout seul ; jamais purgé.';

            CREATE OR REPLACE FUNCTION reseau_apporteur_historique_ajout_seul() RETURNS trigger AS $f$
            BEGIN
                RAISE EXCEPTION 'reseau_apporteur_historique : % refusé (ajout seul)', TG_OP;
            END $f$ LANGUAGE plpgsql SET search_path = pg_catalog, public;
            DROP TRIGGER IF EXISTS reseau_apporteur_historique_ajout_seul ON reseau_apporteur_historique;
            CREATE TRIGGER reseau_apporteur_historique_ajout_seul BEFORE UPDATE OR DELETE ON reseau_apporteur_historique
                FOR EACH ROW EXECUTE FUNCTION reseau_apporteur_historique_ajout_seul();
            DROP TRIGGER IF EXISTS reseau_apporteur_historique_pas_de_truncate ON reseau_apporteur_historique;
            CREATE TRIGGER reseau_apporteur_historique_pas_de_truncate BEFORE TRUNCATE ON reseau_apporteur_historique
                FOR EACH STATEMENT EXECUTE FUNCTION reseau_apporteur_historique_ajout_seul();

            ALTER TABLE reseau_apporteur_historique ENABLE ROW LEVEL SECURITY;
            ALTER TABLE reseau_apporteur_historique FORCE ROW LEVEL SECURITY;
            DROP POLICY IF EXISTS reseau_apporteur_historique_workspace_isolation ON reseau_apporteur_historique;
            CREATE POLICY reseau_apporteur_historique_workspace_isolation ON reseau_apporteur_historique FOR ALL
                USING (workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), ''))
                WITH CHECK (workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), ''));
            SQL);

        $roleApplicatif = (string) config('database.connections.pgsql_app.username', 'axion_app');
        if ($roleApplicatif !== '' && DB::selectOne('SELECT 1 AS e FROM pg_roles WHERE rolname = ?', [$roleApplicatif]) !== null) {
            $role = '"' . str_replace('"', '""', $roleApplicatif) . '"';
            DB::statement('REVOKE ALL ON public.reseau_apporteur_historique FROM ' . $role);
            DB::statement('GRANT SELECT, INSERT ON public.reseau_apporteur_historique TO ' . $role);
            DB::statement('GRANT USAGE ON SEQUENCE public.reseau_apporteur_historique_id_seq TO ' . $role);
        }
    }

    public function down(): void
    {
        DB::transaction(function (): void {
            if (DB::selectOne("SELECT to_regclass('public.reseau_apporteur_historique') AS t")->t === null) {
                return;
            }
            // Sans cela, un propriétaire non superutilisateur compterait 0 ligne (RLS forcée) et la table partirait pleine.
            DB::statement('ALTER TABLE reseau_apporteur_historique NO FORCE ROW LEVEL SECURITY');
            if (DB::table('reseau_apporteur_historique')->exists()) {
                throw new RuntimeException('Retour arrière refusé : reseau_apporteur_historique contient des événements.');
            }
            DB::statement('DROP TABLE reseau_apporteur_historique');
            DB::statement('DROP FUNCTION IF EXISTS reseau_apporteur_historique_ajout_seul()');
        });
    }
};
