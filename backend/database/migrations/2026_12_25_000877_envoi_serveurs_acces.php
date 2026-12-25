<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * EM-13 (ADR K0, D7 bis) — accès au serveur d'envoi enregistré depuis le CRM. Une ligne = une DEMANDE de changement : elle naît « en_attente »,
 * porte l'empreinte HMAC de son code (jamais le code) et l'accès chiffré par une clé d'application SÉPARÉE ; le bon code la rend « actif ».
 * Au plus une ligne active et une en attente par serveur. Une ligne close perd son contenu chiffré et ne se rouvre jamais.
 * RLS par espace, aucune suppression. `down()` refuse d'effacer une ligne existante.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE IF NOT EXISTS envoi_serveurs_acces (
                id             UUID        PRIMARY KEY DEFAULT gen_random_uuid(),
                workspace_id   UUID        NOT NULL REFERENCES workspaces(id),
                source         TEXT        NOT NULL CHECK (source ~ '^[a-z0-9_-]{1,64}$'),
                geste          TEXT        NOT NULL CHECK (geste IN ('pose', 'retire')),
                etat           TEXT        NOT NULL DEFAULT 'en_attente' CHECK (etat IN ('en_attente', 'actif', 'clos')),
                acces_chiffre  TEXT        NULL,
                cle_empreinte  TEXT        NULL,
                demande_par    UUID        NOT NULL REFERENCES users(id),
                code_empreinte TEXT        NOT NULL CHECK (length(code_empreinte) > 0),
                tentatives     SMALLINT    NOT NULL DEFAULT 0 CHECK (tentatives BETWEEN 0 AND 5),
                expire_le      TIMESTAMPTZ NOT NULL,
                confirme_le    TIMESTAMPTZ NULL,
                clos_le        TIMESTAMPTZ NULL,
                cree_le        TIMESTAMPTZ NOT NULL DEFAULT now(),
                CONSTRAINT envoi_serveurs_acces_forme CHECK (
                    (acces_chiffre IS NOT NULL) = (geste = 'pose' AND etat <> 'clos')
                    AND (acces_chiffre IS NULL OR cle_empreinte IS NOT NULL)
                    AND (etat <> 'actif' OR (geste = 'pose' AND confirme_le IS NOT NULL))
                    AND (etat = 'clos') = (clos_le IS NOT NULL))
            );
            COMMENT ON COLUMN envoi_serveurs_acces.acces_chiffre IS 'AES-256-GCM, clé ENVOI_SERVEUR_ACCES_CLE (jamais APP_KEY). Jamais en clair, jamais rendu par une route.';
            CREATE UNIQUE INDEX IF NOT EXISTS envoi_serveurs_acces_un_actif ON envoi_serveurs_acces (workspace_id, source) WHERE etat = 'actif';
            CREATE UNIQUE INDEX IF NOT EXISTS envoi_serveurs_acces_une_demande ON envoi_serveurs_acces (workspace_id, source) WHERE etat = 'en_attente';
            CREATE INDEX IF NOT EXISTS envoi_serveurs_acces_recents ON envoi_serveurs_acces (workspace_id, cree_le DESC);
            ALTER TABLE envoi_serveurs_acces ENABLE ROW LEVEL SECURITY;
            ALTER TABLE envoi_serveurs_acces FORCE ROW LEVEL SECURITY;
            DROP POLICY IF EXISTS envoi_serveurs_acces_workspace_isolation ON envoi_serveurs_acces;
            CREATE POLICY envoi_serveurs_acces_workspace_isolation ON envoi_serveurs_acces FOR ALL
                USING (workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), ''))
                WITH CHECK (workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), ''));
            CREATE OR REPLACE FUNCTION envoi_serveurs_acces_garde() RETURNS trigger AS $f$
            BEGIN
                IF TG_OP = 'INSERT' THEN
                    IF NEW.etat <> 'en_attente' OR NEW.tentatives <> 0 OR NEW.confirme_le IS NOT NULL THEN
                        RAISE EXCEPTION 'envoi_serveurs_acces : une ligne naît en attente de son code';
                    END IF;
                    RETURN NEW;
                ELSIF TG_OP = 'UPDATE' THEN
                    IF OLD.etat = 'clos' OR (OLD.etat = 'actif' AND NEW.etat = 'en_attente')
                        OR (NEW.acces_chiffre IS NOT NULL AND NEW.acces_chiffre IS DISTINCT FROM OLD.acces_chiffre) THEN
                        RAISE EXCEPTION 'envoi_serveurs_acces : ligne close, retour en arrière ou contenu modifié refusés';
                    END IF;
                    RETURN NEW;
                END IF;
                RAISE EXCEPTION 'envoi_serveurs_acces : DELETE/TRUNCATE refusés';
            END $f$ LANGUAGE plpgsql SET search_path = pg_catalog, public;
            DROP TRIGGER IF EXISTS envoi_serveurs_acces_garde ON envoi_serveurs_acces;
            CREATE TRIGGER envoi_serveurs_acces_garde BEFORE INSERT OR UPDATE OR DELETE ON envoi_serveurs_acces
                FOR EACH ROW EXECUTE FUNCTION envoi_serveurs_acces_garde();
            DROP TRIGGER IF EXISTS envoi_serveurs_acces_pas_de_truncate ON envoi_serveurs_acces;
            CREATE TRIGGER envoi_serveurs_acces_pas_de_truncate BEFORE TRUNCATE ON envoi_serveurs_acces
                FOR EACH STATEMENT EXECUTE FUNCTION envoi_serveurs_acces_garde();
        SQL);

        $roleApplicatif = (string) config('database.connections.pgsql_app.username', 'axion_app');
        if ($roleApplicatif !== '' && DB::selectOne('SELECT 1 AS e FROM pg_roles WHERE rolname = ?', [$roleApplicatif]) !== null) {
            $role = '"' . str_replace('"', '""', $roleApplicatif) . '"';
            DB::statement('REVOKE ALL ON public.envoi_serveurs_acces FROM ' . $role);
            DB::statement('GRANT SELECT, INSERT ON public.envoi_serveurs_acces TO ' . $role);
            DB::statement('GRANT UPDATE (etat, acces_chiffre, tentatives, confirme_le, clos_le) ON public.envoi_serveurs_acces TO ' . $role);
        }
    }

    public function down(): void
    {
        if (DB::selectOne("SELECT to_regclass('public.envoi_serveurs_acces') AS t")?->t === null) {
            return;
        }
        if (DB::table('envoi_serveurs_acces')->exists()) {
            throw new RuntimeException('envoi_serveurs_acces : des accès sont enregistrés, retour refusé (rien n’est effacé).');
        }
        DB::unprepared('DROP TABLE envoi_serveurs_acces; DROP FUNCTION IF EXISTS envoi_serveurs_acces_garde();');
    }
};
