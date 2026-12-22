<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Envoi M0 (PR-4) — clé de chiffrement PAR PERSONNE, enveloppée par la clé de l'application (Crypt::encryptString).
 * AJOUT SEUL : DELETE et TRUNCATE refusés ; UPDATE permis seulement de `detruite_le` NULL vers une date, avec `decision_ref`
 * non vide, `cle_enveloppee` devenant alors une chaîne vide (destruction de la clé = effacement cryptographique, sur décision écrite).
 * RLS ENABLE + FORCE par espace. `empreinte_personne` = sha256 de l'adresse normalisée et du sel de l'espace (jamais l'adresse).
 * down() inerte : aucun DROP (les clés posées sont conservées). up() rejouable.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE IF NOT EXISTS envoi_cles_personnes (
                id                 BIGSERIAL   PRIMARY KEY,
                workspace_id       UUID        NOT NULL REFERENCES workspaces(id),
                empreinte_personne CHAR(64)    NOT NULL CHECK (empreinte_personne ~ '^[0-9a-f]{64}$'),
                cle_enveloppee     TEXT        NOT NULL,
                creee_le           TIMESTAMPTZ NOT NULL DEFAULT now(),
                detruite_le        TIMESTAMPTZ NULL,
                detruite_par       TEXT        NULL,
                decision_ref       TEXT        NULL,
                CONSTRAINT envoi_cles_personnes_unique UNIQUE (workspace_id, empreinte_personne),
                CONSTRAINT envoi_cles_personnes_forme CHECK (
                    (detruite_le IS NULL AND char_length(cle_enveloppee) > 0 AND decision_ref IS NULL)
                 OR (detruite_le IS NOT NULL AND cle_enveloppee = '' AND char_length(btrim(coalesce(decision_ref, ''))) > 0))
            );
            COMMENT ON COLUMN envoi_cles_personnes.cle_enveloppee IS 'Crypt::encryptString(clé de données). Jamais la clé en clair ; vide une fois détruite.';
            ALTER TABLE envoi_cles_personnes ENABLE ROW LEVEL SECURITY;
            ALTER TABLE envoi_cles_personnes FORCE ROW LEVEL SECURITY;
            DROP POLICY IF EXISTS envoi_cles_personnes_workspace_isolation ON envoi_cles_personnes;
            CREATE POLICY envoi_cles_personnes_workspace_isolation ON envoi_cles_personnes FOR ALL
                USING (workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), ''))
                WITH CHECK (workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), ''));
            CREATE OR REPLACE FUNCTION envoi_cles_personnes_garde() RETURNS trigger AS $f$
            BEGIN
                IF TG_OP = 'UPDATE' THEN
                    IF OLD.detruite_le IS NULL AND NEW.detruite_le IS NOT NULL
                       AND char_length(btrim(coalesce(NEW.decision_ref, ''))) > 0 AND NEW.cle_enveloppee = ''
                       AND NEW.id = OLD.id AND NEW.workspace_id = OLD.workspace_id
                       AND NEW.empreinte_personne = OLD.empreinte_personne AND NEW.creee_le = OLD.creee_le THEN
                        RETURN NEW;
                    END IF;
                    RAISE EXCEPTION 'envoi_cles_personnes : seule la destruction décidée par écrit (decision_ref) est permise';
                END IF;
                RAISE EXCEPTION 'envoi_cles_personnes : DELETE et TRUNCATE refusés (ajout seul)';
            END $f$ LANGUAGE plpgsql SET search_path = pg_catalog, public;
            DROP TRIGGER IF EXISTS envoi_cles_personnes_garde ON envoi_cles_personnes;
            CREATE TRIGGER envoi_cles_personnes_garde BEFORE UPDATE OR DELETE ON envoi_cles_personnes
                FOR EACH ROW EXECUTE FUNCTION envoi_cles_personnes_garde();
            DROP TRIGGER IF EXISTS envoi_cles_personnes_pas_de_truncate ON envoi_cles_personnes;
            CREATE TRIGGER envoi_cles_personnes_pas_de_truncate BEFORE TRUNCATE ON envoi_cles_personnes
                FOR EACH STATEMENT EXECUTE FUNCTION envoi_cles_personnes_garde();
        SQL);

        $roleApplicatif = (string) config('database.connections.pgsql_app.username', 'axion_app');
        if ($roleApplicatif !== '' && DB::selectOne('SELECT 1 AS e FROM pg_roles WHERE rolname = ?', [$roleApplicatif]) !== null) {
            $role = '"' . str_replace('"', '""', $roleApplicatif) . '"';
            DB::statement('REVOKE DELETE, TRUNCATE ON public.envoi_cles_personnes FROM ' . $role);
            DB::statement('GRANT SELECT, INSERT, UPDATE ON public.envoi_cles_personnes TO ' . $role);
            DB::statement('GRANT USAGE, SELECT ON SEQUENCE public.envoi_cles_personnes_id_seq TO ' . $role);
        }
    }

    /** Retour arrière INERTE : les clés posées sont conservées (les perdre rendrait des données illisibles pour toujours). */
    public function down(): void {}
};
