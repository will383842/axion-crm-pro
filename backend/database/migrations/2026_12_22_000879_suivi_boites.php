<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * EM-15 / EM-16 — boîtes reliées : la boîte Gmail ou Zoho d'un utilisateur, lue pour retrouver ce qu'il a envoyé. AJOUTS SEULS.
 *  - `suivi_boites` : une boîte appartient à UN utilisateur d'UN espace ; une seule branchée à la fois. Débranchée, elle le reste (historique).
 *  - `suivi_boites_acces` : mot de passe d'application chiffré par CRM_SUIVI_BOITES_KEY. Seul changement permis : le retirer (chiffré effacé, date posée).
 *  - `suivi_curseurs` : jusqu'où le dossier des messages envoyés a été lu.
 * `user_id` est porté par les trois tables, et la clé étrangère composite interdit de rattacher un accès ou un curseur à la boîte d'un autre.
 * Hôtes en liste fermée, port 993 imposé par le code. RLS ENABLE + FORCE par espace ; droits par colonne ; DELETE et TRUNCATE refusés.
 * down() inerte : aucun DROP, aucun DELETE. up() rejouable.
 */
return new class extends Migration
{
    private const TABLES = ['suivi_boites', 'suivi_boites_acces', 'suivi_curseurs'];

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE IF NOT EXISTS suivi_boites (
                id                 UUID        PRIMARY KEY DEFAULT gen_random_uuid(),
                workspace_id       UUID        NOT NULL REFERENCES workspaces(id),
                user_id            UUID        NOT NULL REFERENCES users(id),
                fournisseur        TEXT        NOT NULL,
                hote               TEXT        NOT NULL,
                adresse            TEXT        NOT NULL CHECK (char_length(adresse) BETWEEN 3 AND 254),
                texte_accepte_le   TIMESTAMPTZ NULL,
                lire_depuis        TIMESTAMPTZ NOT NULL,
                etat               TEXT        NOT NULL DEFAULT 'branchee' CHECK (etat IN ('branchee', 'en_panne', 'mot_de_passe_refuse', 'debranchee')),
                etat_le            TIMESTAMPTZ NOT NULL DEFAULT now(),
                pannes_de_suite    INTEGER     NOT NULL DEFAULT 0 CHECK (pannes_de_suite >= 0),
                derniere_releve_le TIMESTAMPTZ NULL,
                branchee_le        TIMESTAMPTZ NOT NULL DEFAULT now(),
                CONSTRAINT suivi_boites_hote CHECK ((fournisseur = 'gmail' AND hote = 'imap.gmail.com')
                    OR (fournisseur = 'zoho' AND hote IN ('imap.zoho.eu', 'imappro.zoho.eu', 'imap.zoho.com', 'imappro.zoho.com'))),
                CONSTRAINT suivi_boites_proprietaire UNIQUE (workspace_id, user_id, id)
            );
            CREATE UNIQUE INDEX IF NOT EXISTS suivi_boites_une_seule ON suivi_boites (workspace_id, user_id) WHERE etat <> 'debranchee';

            CREATE TABLE IF NOT EXISTS suivi_boites_acces (
                id             UUID        PRIMARY KEY DEFAULT gen_random_uuid(),
                workspace_id   UUID        NOT NULL REFERENCES workspaces(id),
                user_id        UUID        NOT NULL REFERENCES users(id),
                boite_id       UUID        NOT NULL,
                secret_chiffre TEXT        NULL,
                pose_le        TIMESTAMPTZ NOT NULL DEFAULT now(),
                retire_le      TIMESTAMPTZ NULL,
                CONSTRAINT suivi_boites_acces_boite FOREIGN KEY (workspace_id, user_id, boite_id) REFERENCES suivi_boites (workspace_id, user_id, id),
                CONSTRAINT suivi_boites_acces_forme CHECK ((retire_le IS NULL) = (secret_chiffre IS NOT NULL AND char_length(secret_chiffre) > 0))
            );
            CREATE UNIQUE INDEX IF NOT EXISTS suivi_boites_acces_un_seul ON suivi_boites_acces (workspace_id, boite_id) WHERE retire_le IS NULL;
            COMMENT ON COLUMN suivi_boites_acces.secret_chiffre IS 'Chiffré par CRM_SUIVI_BOITES_KEY, jamais en clair ; effacé quand la boîte est débranchée.';

            CREATE TABLE IF NOT EXISTS suivi_curseurs (
                id           UUID        PRIMARY KEY DEFAULT gen_random_uuid(),
                workspace_id UUID        NOT NULL REFERENCES workspaces(id),
                user_id      UUID        NOT NULL REFERENCES users(id),
                boite_id     UUID        NOT NULL,
                dossier      TEXT        NOT NULL CHECK (char_length(dossier) > 0),
                uid_validity BIGINT      NOT NULL,
                dernier_uid  BIGINT      NOT NULL DEFAULT 0 CHECK (dernier_uid >= 0),
                maj_le       TIMESTAMPTZ NOT NULL DEFAULT now(),
                CONSTRAINT suivi_curseurs_boite FOREIGN KEY (workspace_id, user_id, boite_id) REFERENCES suivi_boites (workspace_id, user_id, id),
                CONSTRAINT suivi_curseurs_un_par_dossier UNIQUE (workspace_id, boite_id, dossier)
            );

            CREATE OR REPLACE FUNCTION suivi_boites_garde() RETURNS trigger AS $f$
            BEGIN
                IF TG_OP = 'UPDATE' AND TG_TABLE_NAME = 'suivi_boites' THEN
                    IF OLD.etat = 'debranchee' THEN
                        RAISE EXCEPTION 'suivi_boites : une boîte débranchée ne change plus';
                    END IF;
                    RETURN NEW;
                END IF;
                IF TG_OP = 'UPDATE' AND TG_TABLE_NAME = 'suivi_boites_acces' THEN
                    IF OLD.retire_le IS NULL AND NEW.retire_le IS NOT NULL AND NEW.secret_chiffre IS NULL THEN
                        RETURN NEW;
                    END IF;
                    RAISE EXCEPTION 'suivi_boites_acces : modification refusée (un accès se retire, il ne se change pas)';
                END IF;
                RAISE EXCEPTION '% : DELETE et TRUNCATE refusés', TG_TABLE_NAME;
            END $f$ LANGUAGE plpgsql SET search_path = pg_catalog, public;
        SQL);

        foreach (self::TABLES as $t) {
            $quand = $t === 'suivi_curseurs' ? 'DELETE' : 'UPDATE OR DELETE';
            DB::unprepared(<<<SQL
                ALTER TABLE {$t} ENABLE ROW LEVEL SECURITY;
                ALTER TABLE {$t} FORCE ROW LEVEL SECURITY;
                DROP POLICY IF EXISTS {$t}_workspace_isolation ON {$t};
                CREATE POLICY {$t}_workspace_isolation ON {$t} FOR ALL
                    USING (workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), ''))
                    WITH CHECK (workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), ''));
                DROP TRIGGER IF EXISTS {$t}_garde ON {$t};
                DROP TRIGGER IF EXISTS {$t}_pas_de_truncate ON {$t};
                CREATE TRIGGER {$t}_garde BEFORE {$quand} ON {$t} FOR EACH ROW EXECUTE FUNCTION suivi_boites_garde();
                CREATE TRIGGER {$t}_pas_de_truncate BEFORE TRUNCATE ON {$t} FOR EACH STATEMENT EXECUTE FUNCTION suivi_boites_garde();
            SQL);
        }

        $roleApplicatif = (string) config('database.connections.pgsql_app.username', 'axion_app');
        if ($roleApplicatif !== '' && DB::selectOne('SELECT 1 AS e FROM pg_roles WHERE rolname = ?', [$roleApplicatif]) !== null) {
            $role = '"' . str_replace('"', '""', $roleApplicatif) . '"';
            foreach (self::TABLES as $t) {
                DB::statement("REVOKE ALL ON public.{$t} FROM {$role}");
                DB::statement("GRANT SELECT, INSERT ON public.{$t} TO {$role}");
            }
            DB::statement("GRANT UPDATE (texte_accepte_le, etat, etat_le, pannes_de_suite, derniere_releve_le) ON public.suivi_boites TO {$role}");
            DB::statement("GRANT UPDATE (secret_chiffre, retire_le) ON public.suivi_boites_acces TO {$role}");
            DB::statement("GRANT UPDATE (uid_validity, dernier_uid, maj_le) ON public.suivi_curseurs TO {$role}");
        }
    }

    /** Retour arrière INERTE : boîtes, accès et curseurs sont conservés. */
    public function down(): void {}
};
