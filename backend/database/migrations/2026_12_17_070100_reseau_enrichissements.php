<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * MC-01m — tables `reseau_enrichissements` (file « À valider » des contacts transmis par les apporteurs) et
 * `reseau_enrichissements_journal` (journal des gestes, base du retour arrière). Plan 14 §2.2.
 * MIGRATION SEULE : rien ne les lit ni ne les écrit encore. ADDITIF SEULEMENT. `down()` inerte.
 *
 * - Cloisonnement par espace : `workspace_id` NOT NULL, RLS ENABLE + FORCE, politique `<table>_workspace_isolation`.
 * - `reseau_enrichissements` : jamais supprimée (DELETE/TRUNCATE refusés par `collecte_jamais_supprime()`), les
 *   statuts changent par UPDATE ; à l'échéance la charge est vidée à la main, la ligne reste. Aucun index sur `apporteur_ref`.
 * - `reseau_enrichissements_journal` : ajout seul. UPDATE permis UNIQUEMENT pour remplacer `valeur_avant`/`valeur_apres`
 *   par `[effacé]` (ou NULL), via la fonction `reseau_enrichissements_journal_effacer()` ; DELETE/TRUNCATE refusés.
 * - Pas de nom d'apporteur : `apporteur_ref` est une référence opaque.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE IF NOT EXISTS reseau_enrichissements (
                id                        BIGSERIAL   PRIMARY KEY,
                workspace_id              UUID        NOT NULL REFERENCES workspaces(id),
                event_id                  UUID        NOT NULL,
                subject_ref               TEXT        NOT NULL CHECK (subject_ref ~ '^site:transmission:[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$'),
                apporteur_ref             TEXT        NOT NULL CHECK (apporteur_ref ~ '^site:apporteur:[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$'),
                type                      TEXT        NOT NULL CHECK (type IN ('entreprise', 'entreprise_interlocuteur', 'media')),
                charge                    JSONB       NOT NULL CHECK (jsonb_typeof(charge) = 'object'),
                candidats                 JSONB       NOT NULL DEFAULT '[]'::jsonb CHECK (jsonb_typeof(candidats) = 'array'),
                action_proposee           TEXT        NOT NULL CHECK (action_proposee IN ('creer', 'mettre_a_jour', 'a_arbitrer')),
                statut                    TEXT        NOT NULL DEFAULT 'a_valider'
                                          CHECK (statut IN ('a_valider', 'a_arbitrer', 'validee', 'refusee', 'opposee', 'remplacee', 'annulee', 'effacee')),
                cible_entreprise_id       BIGINT      NULL,
                cible_contact_id          BIGINT      NULL,
                lot_id                    UUID        NULL,
                information_tiers_version TEXT        NULL CHECK (information_tiers_version IS NULL OR information_tiers_version ~ '^information-article-14/v[0-9]{1,3}$'),
                decidee_par               UUID        NULL,
                decidee_le                TIMESTAMPTZ NULL,
                recu_le                   TIMESTAMPTZ NOT NULL DEFAULT now(),
                created_at                TIMESTAMPTZ NOT NULL DEFAULT now(),
                updated_at                TIMESTAMPTZ NOT NULL DEFAULT now(),
                CONSTRAINT reseau_enrichissements_decision_check CHECK (
                    (statut IN ('a_valider', 'a_arbitrer') AND decidee_par IS NULL AND decidee_le IS NULL)
                    OR (statut IN ('validee', 'refusee') AND decidee_par IS NOT NULL AND decidee_le IS NOT NULL)
                    OR statut IN ('opposee', 'remplacee', 'annulee', 'effacee')
                ),
                CONSTRAINT reseau_enrichissements_event_unique UNIQUE (workspace_id, event_id),
                CONSTRAINT reseau_enrichissements_espace_id UNIQUE (workspace_id, id)
            );
            CREATE INDEX IF NOT EXISTS reseau_enrichissements_file ON reseau_enrichissements (workspace_id, statut, recu_le);
            CREATE INDEX IF NOT EXISTS reseau_enrichissements_sujet ON reseau_enrichissements (workspace_id, subject_ref);
            COMMENT ON TABLE reseau_enrichissements IS 'MC-01m : file « À valider » des contacts transmis par les apporteurs. Jamais supprimée ; charge vidée à la main à l''échéance.';
            COMMENT ON COLUMN reseau_enrichissements.apporteur_ref IS 'Référence opaque ; jamais le nom ; aucun index ni requête par cette colonne.';

            DROP TRIGGER IF EXISTS reseau_enrichissements_pas_de_suppression ON reseau_enrichissements;
            CREATE TRIGGER reseau_enrichissements_pas_de_suppression BEFORE DELETE ON reseau_enrichissements
                FOR EACH ROW EXECUTE FUNCTION collecte_jamais_supprime();
            DROP TRIGGER IF EXISTS reseau_enrichissements_pas_de_truncate ON reseau_enrichissements;
            CREATE TRIGGER reseau_enrichissements_pas_de_truncate BEFORE TRUNCATE ON reseau_enrichissements
                FOR EACH STATEMENT EXECUTE FUNCTION collecte_jamais_supprime();

            -- Une opposition (ou un effacement) est DÉFINITIVE : le statut ne se rouvre jamais, et une ligne effacée ne reprend pas de charge.
            CREATE OR REPLACE FUNCTION reseau_enrichissements_statut_definitif() RETURNS trigger AS $f$
            BEGIN
                IF OLD.statut IN ('opposee', 'effacee') AND NEW.statut IS DISTINCT FROM OLD.statut THEN
                    RAISE EXCEPTION 'reseau_enrichissements : le statut % est définitif (une opposition ne se rouvre pas)', OLD.statut USING ERRCODE = 'check_violation';
                END IF;
                IF OLD.statut = 'effacee' AND NEW.charge IS DISTINCT FROM OLD.charge THEN
                    RAISE EXCEPTION 'reseau_enrichissements : une ligne effacée ne reprend aucune charge' USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END $f$ LANGUAGE plpgsql SET search_path = pg_catalog, public;
            DROP TRIGGER IF EXISTS reseau_enrichissements_statut_definitif ON reseau_enrichissements;
            CREATE TRIGGER reseau_enrichissements_statut_definitif BEFORE UPDATE ON reseau_enrichissements
                FOR EACH ROW EXECUTE FUNCTION reseau_enrichissements_statut_definitif();

            ALTER TABLE reseau_enrichissements ENABLE ROW LEVEL SECURITY;
            ALTER TABLE reseau_enrichissements FORCE ROW LEVEL SECURITY;
            DROP POLICY IF EXISTS reseau_enrichissements_workspace_isolation ON reseau_enrichissements;
            CREATE POLICY reseau_enrichissements_workspace_isolation ON reseau_enrichissements FOR ALL
                USING (workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), ''))
                WITH CHECK (workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), ''));

            CREATE TABLE IF NOT EXISTS reseau_enrichissements_journal (
                id                BIGSERIAL   PRIMARY KEY,
                workspace_id      UUID        NOT NULL REFERENCES workspaces(id),
                lot_id            UUID        NOT NULL,
                enrichissement_id BIGINT      NOT NULL,
                entite            TEXT        NOT NULL CHECK (entite IN ('entreprise', 'personne')),
                entite_id         BIGINT      NOT NULL,
                geste             TEXT        NOT NULL CHECK (geste IN ('fiche_creee', 'champ_rempli', 'champ_remplace', 'provenance_ajoutee', 'rattachement', 'annulation')),
                champ             TEXT        NULL CHECK (champ IS NULL OR champ ~ '^[a-z_]{1,64}$'),
                valeur_avant      TEXT        NULL CHECK (valeur_avant IS NULL OR char_length(valeur_avant) <= 2000),
                valeur_apres      TEXT        NULL CHECK (valeur_apres IS NULL OR char_length(valeur_apres) <= 2000),
                origine_avant     TEXT        NULL CHECK (origine_avant IS NULL OR char_length(origine_avant) <= 200),
                par               UUID        NULL,
                le                TIMESTAMPTZ NOT NULL DEFAULT now(),
                CONSTRAINT reseau_enrichissements_journal_fk FOREIGN KEY (workspace_id, enrichissement_id) REFERENCES reseau_enrichissements (workspace_id, id)
            );
            CREATE INDEX IF NOT EXISTS reseau_enrichissements_journal_lot ON reseau_enrichissements_journal (workspace_id, lot_id);
            CREATE INDEX IF NOT EXISTS reseau_enrichissements_journal_enrichissement ON reseau_enrichissements_journal (workspace_id, enrichissement_id);
            COMMENT ON TABLE reseau_enrichissements_journal IS 'MC-01m : journal des gestes (retour arrière). Ajout seul ; seul l''effacement des valeurs par reseau_enrichissements_journal_effacer() est permis.';

            CREATE OR REPLACE FUNCTION reseau_enrichissements_journal_ajout_seul() RETURNS trigger AS $f$
            BEGIN
                IF TG_OP = 'UPDATE'
                   AND current_setting('axion.effacement_journal', true) = 'on'
                   AND NEW.id = OLD.id AND NEW.workspace_id = OLD.workspace_id AND NEW.lot_id = OLD.lot_id
                   AND NEW.enrichissement_id = OLD.enrichissement_id AND NEW.entite = OLD.entite AND NEW.entite_id = OLD.entite_id
                   AND NEW.geste = OLD.geste AND NEW.champ IS NOT DISTINCT FROM OLD.champ
                   AND NEW.origine_avant IS NOT DISTINCT FROM OLD.origine_avant
                   AND NEW.par IS NOT DISTINCT FROM OLD.par AND NEW.le = OLD.le
                   AND (NEW.valeur_avant IS NULL OR NEW.valeur_avant = '[effacé]')
                   AND (NEW.valeur_apres IS NULL OR NEW.valeur_apres = '[effacé]') THEN
                    RETURN NEW;
                END IF;
                RAISE EXCEPTION 'reseau_enrichissements_journal : ajout seulement (seul l''effacement des valeurs par la fonction dédiée est permis ; DELETE/TRUNCATE refusés)';
            END $f$ LANGUAGE plpgsql SET search_path = pg_catalog, public;
            DROP TRIGGER IF EXISTS reseau_enrichissements_journal_ajout_seul ON reseau_enrichissements_journal;
            CREATE TRIGGER reseau_enrichissements_journal_ajout_seul BEFORE UPDATE OR DELETE ON reseau_enrichissements_journal
                FOR EACH ROW EXECUTE FUNCTION reseau_enrichissements_journal_ajout_seul();
            DROP TRIGGER IF EXISTS reseau_enrichissements_journal_pas_de_truncate ON reseau_enrichissements_journal;
            CREATE TRIGGER reseau_enrichissements_journal_pas_de_truncate BEFORE TRUNCATE ON reseau_enrichissements_journal
                FOR EACH STATEMENT EXECUTE FUNCTION reseau_enrichissements_journal_ajout_seul();

            -- Fonction dédiée (lancée à la main, à blanc d'abord) : efface les valeurs d'avant l'échéance, ou d'une file précise.
            CREATE OR REPLACE FUNCTION reseau_enrichissements_journal_effacer(p_avant TIMESTAMPTZ, p_enrichissement_id BIGINT DEFAULT NULL)
            RETURNS BIGINT AS $f$
            DECLARE n BIGINT;
            BEGIN
                PERFORM set_config('axion.effacement_journal', 'on', true);
                UPDATE reseau_enrichissements_journal
                   SET valeur_avant = CASE WHEN valeur_avant IS NULL THEN NULL ELSE '[effacé]' END,
                       valeur_apres = CASE WHEN valeur_apres IS NULL THEN NULL ELSE '[effacé]' END
                 WHERE le < p_avant AND (p_enrichissement_id IS NULL OR enrichissement_id = p_enrichissement_id)
                   AND (valeur_avant IS DISTINCT FROM '[effacé]' OR valeur_apres IS DISTINCT FROM '[effacé]');
                GET DIAGNOSTICS n = ROW_COUNT;
                PERFORM set_config('axion.effacement_journal', 'off', true);
                RETURN n;
            END $f$ LANGUAGE plpgsql SET search_path = pg_catalog, public;

            ALTER TABLE reseau_enrichissements_journal ENABLE ROW LEVEL SECURITY;
            ALTER TABLE reseau_enrichissements_journal FORCE ROW LEVEL SECURITY;
            DROP POLICY IF EXISTS reseau_enrichissements_journal_workspace_isolation ON reseau_enrichissements_journal;
            CREATE POLICY reseau_enrichissements_journal_workspace_isolation ON reseau_enrichissements_journal FOR ALL
                USING (workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), ''))
                WITH CHECK (workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), ''));
        SQL);

        $roleApplicatif = (string) config('database.connections.pgsql_app.username', 'axion_app');
        if ($roleApplicatif !== '' && DB::selectOne('SELECT 1 AS e FROM pg_roles WHERE rolname = ?', [$roleApplicatif]) !== null) {
            $role = '"' . str_replace('"', '""', $roleApplicatif) . '"';
            DB::statement('REVOKE DELETE, TRUNCATE ON public.reseau_enrichissements FROM ' . $role);
            DB::statement('REVOKE ALL ON public.reseau_enrichissements_journal FROM ' . $role);
            DB::statement('GRANT SELECT, INSERT ON public.reseau_enrichissements_journal TO ' . $role);
            DB::statement('GRANT UPDATE (valeur_avant, valeur_apres) ON public.reseau_enrichissements_journal TO ' . $role);
        }
    }

    /** Retour arrière INERTE : tables, lignes et protections sont conservées. */
    public function down(): void {}
};
