<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Envoi M1 (PR-5) — registre des départs et anti-doublon. AJOUT SEUL.
 *  - `envoi_departs` : un départ par message ; UNIQUE (espace, clé de départ) ; index unique partiel (espace, destinataire, message)
 *    tant que l'issue n'est pas `abandonne`. UPDATE permis seulement en_cours → parti et en_cours → abandonne (motif exigé) ; `maj_le` est posé par le déclencheur.
 *  - `envoi_contenus_envoyes` : objet et texte TOUJOURS chiffrés (coffre de PR-4) ; seul `masque_le` peut être posé (NULL → date).
 *  - `envoi_registre_envois` : contrat PC 3 (+ `workspace_id`). UPDATE et DELETE refusés même au propriétaire ; `contenu_id` doit
 *    appartenir au MÊME départ (clé étrangère composite `(workspace_id, depart_id, contenu_id)`). Les identifiants de personne, entreprise, média, campagne… n'ont
 *    volontairement pas de clé étrangère : le registre doit survivre à la suppression de ces fiches.
 * DELETE et TRUNCATE refusés sur les 3 tables ; droits par colonne ; RLS ENABLE + FORCE par espace.
 * down() inerte : aucun DROP. up() rejouable.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE IF NOT EXISTS envoi_departs (
                id                     UUID        PRIMARY KEY DEFAULT gen_random_uuid(),
                workspace_id           UUID        NOT NULL REFERENCES workspaces(id),
                user_id                UUID        NOT NULL REFERENCES users(id),
                cle_depart             TEXT        NOT NULL CHECK (char_length(cle_depart) > 0),
                empreinte_destinataire CHAR(64)    NOT NULL CHECK (empreinte_destinataire ~ '^[0-9a-f]{64}$'),
                empreinte_message      CHAR(64)    NOT NULL CHECK (empreinte_message ~ '^[0-9a-f]{64}$'),
                issue                  TEXT        NOT NULL DEFAULT 'en_cours' CHECK (issue IN ('en_cours', 'parti', 'abandonne')),
                motif_abandon          TEXT        NULL,
                etape                  INTEGER     NULL,
                cree_le                TIMESTAMPTZ NOT NULL DEFAULT now(),
                maj_le                 TIMESTAMPTZ NOT NULL DEFAULT now(),
                CONSTRAINT envoi_departs_cle_unique UNIQUE (workspace_id, cle_depart),
                CONSTRAINT envoi_departs_espace_id UNIQUE (workspace_id, id),
                CONSTRAINT envoi_departs_motif CHECK ((issue = 'abandonne') = (char_length(btrim(coalesce(motif_abandon, ''))) > 0))
            );
            CREATE UNIQUE INDEX IF NOT EXISTS envoi_departs_anti_doublon
                ON envoi_departs (workspace_id, empreinte_destinataire, empreinte_message) WHERE issue <> 'abandonne';

            CREATE TABLE IF NOT EXISTS envoi_contenus_envoyes (
                id             UUID        PRIMARY KEY DEFAULT gen_random_uuid(),
                workspace_id   UUID        NOT NULL REFERENCES workspaces(id),
                depart_id      UUID        NOT NULL,
                objet_chiffre  TEXT        NOT NULL,
                texte_chiffre  TEXT        NOT NULL,
                masque_le      TIMESTAMPTZ NULL,
                CONSTRAINT envoi_contenus_envoyes_espace_id UNIQUE (workspace_id, id),
                CONSTRAINT envoi_contenus_envoyes_espace_depart_id UNIQUE (workspace_id, depart_id, id),
                CONSTRAINT envoi_contenus_envoyes_depart FOREIGN KEY (workspace_id, depart_id) REFERENCES envoi_departs (workspace_id, id)
            );

            CREATE TABLE IF NOT EXISTS envoi_registre_envois (
                id                     UUID        PRIMARY KEY DEFAULT gen_random_uuid(),
                workspace_id           UUID        NOT NULL REFERENCES workspaces(id),
                depart_id              UUID        NOT NULL,
                empreinte_destinataire CHAR(64)    NOT NULL CHECK (empreinte_destinataire ~ '^[0-9a-f]{64}$'),
                parti_le               TIMESTAMPTZ NOT NULL DEFAULT now(),
                contenu_id             UUID        NULL,
                origine                TEXT        NOT NULL CHECK (origine IN ('campagne', 'sequence', 'individuel', 'presse', 'boite_externe')),
                fournisseur            TEXT        NULL CHECK (fournisseur IN ('gmail', 'zoho')),
                contact_id             BIGINT      NULL,
                entreprise_id          BIGINT      NULL,
                journaliste_id         BIGINT      NULL,
                media_id               BIGINT      NULL,
                campagne_id            UUID        NULL,
                sequence_id            UUID        NULL,
                inscription_id         UUID        NULL,
                etape                  INTEGER     NULL,
                CONSTRAINT envoi_registre_envois_depart FOREIGN KEY (workspace_id, depart_id) REFERENCES envoi_departs (workspace_id, id),
                CONSTRAINT envoi_registre_envois_contenu FOREIGN KEY (workspace_id, depart_id, contenu_id) REFERENCES envoi_contenus_envoyes (workspace_id, depart_id, id)
            );
            CREATE INDEX IF NOT EXISTS envoi_registre_envois_depart_idx ON envoi_registre_envois (workspace_id, depart_id);
            CREATE INDEX IF NOT EXISTS envoi_registre_envois_dest_idx ON envoi_registre_envois (workspace_id, empreinte_destinataire, parti_le);

            CREATE OR REPLACE FUNCTION envoi_registre_garde() RETURNS trigger AS $f$
            BEGIN
                IF TG_OP = 'UPDATE' AND TG_TABLE_NAME = 'envoi_departs' THEN
                    IF OLD.issue = 'en_cours' AND NEW.issue IN ('parti', 'abandonne')
                       AND NEW.id = OLD.id AND NEW.workspace_id = OLD.workspace_id AND NEW.user_id = OLD.user_id
                       AND NEW.cle_depart = OLD.cle_depart AND NEW.empreinte_destinataire = OLD.empreinte_destinataire
                       AND NEW.empreinte_message = OLD.empreinte_message AND NEW.cree_le = OLD.cree_le THEN
                        NEW.maj_le := now();
                        RETURN NEW;
                    END IF;
                    RAISE EXCEPTION 'envoi_departs : transition refusée (seuls en_cours vers parti ou abandonne sont permis)';
                END IF;
                IF TG_OP = 'UPDATE' AND TG_TABLE_NAME = 'envoi_contenus_envoyes' THEN
                    IF OLD.masque_le IS NULL AND NEW.masque_le IS NOT NULL
                       AND NEW.id = OLD.id AND NEW.workspace_id = OLD.workspace_id AND NEW.depart_id = OLD.depart_id
                       AND NEW.objet_chiffre = OLD.objet_chiffre AND NEW.texte_chiffre = OLD.texte_chiffre THEN
                        RETURN NEW;
                    END IF;
                    RAISE EXCEPTION 'envoi_contenus_envoyes : modification refusée (seul masque_le peut être posé)';
                END IF;
                RAISE EXCEPTION '% : DELETE, TRUNCATE et UPDATE refus (ajout seul)', TG_TABLE_NAME;
            END $f$ LANGUAGE plpgsql SET search_path = pg_catalog, public;
        SQL);

        foreach (['envoi_departs', 'envoi_contenus_envoyes', 'envoi_registre_envois'] as $t) {
            DB::unprepared(<<<SQL
                ALTER TABLE {$t} ENABLE ROW LEVEL SECURITY;
                ALTER TABLE {$t} FORCE ROW LEVEL SECURITY;
                DROP POLICY IF EXISTS {$t}_workspace_isolation ON {$t};
                CREATE POLICY {$t}_workspace_isolation ON {$t} FOR ALL
                    USING (workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), ''))
                    WITH CHECK (workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), ''));
                DROP TRIGGER IF EXISTS {$t}_garde ON {$t};
                DROP TRIGGER IF EXISTS {$t}_pas_de_truncate ON {$t};
                CREATE TRIGGER {$t}_pas_de_truncate BEFORE TRUNCATE ON {$t} FOR EACH STATEMENT EXECUTE FUNCTION envoi_registre_garde();
            SQL);
        }
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER envoi_departs_garde BEFORE UPDATE OR DELETE ON envoi_departs FOR EACH ROW EXECUTE FUNCTION envoi_registre_garde();
            CREATE TRIGGER envoi_contenus_envoyes_garde BEFORE UPDATE OR DELETE ON envoi_contenus_envoyes FOR EACH ROW EXECUTE FUNCTION envoi_registre_garde();
            CREATE TRIGGER envoi_registre_envois_garde BEFORE UPDATE OR DELETE ON envoi_registre_envois FOR EACH ROW EXECUTE FUNCTION envoi_registre_garde();
        SQL);

        $roleApplicatif = (string) config('database.connections.pgsql_app.username', 'axion_app');
        if ($roleApplicatif !== '' && DB::selectOne('SELECT 1 AS e FROM pg_roles WHERE rolname = ?', [$roleApplicatif]) !== null) {
            $role = '"' . str_replace('"', '""', $roleApplicatif) . '"';
            // Rejouabilité : une migration ultérieure (000600) ajoute des colonnes à envoi_contenus_envoyes et donne UPDATE dessus.
            // Rejouer ce up() ne doit pas retirer ces droits : on les relève avant le REVOKE et on les redonne après. Les colonnes
            // d'origine (texte et objet chiffrés…) ne sont jamais concernées.
            $ajoutees = array_map(fn ($l) => (string) $l->c, DB::select(<<<'SQL'
                SELECT a.attname AS c FROM pg_attribute a
                WHERE a.attrelid = 'public.envoi_contenus_envoyes'::regclass AND a.attnum > 0 AND NOT a.attisdropped
                  AND a.attname NOT IN ('id', 'workspace_id', 'depart_id', 'objet_chiffre', 'texte_chiffre', 'masque_le')
                  AND has_column_privilege(?, a.attrelid, a.attnum, 'UPDATE')
            SQL, [$roleApplicatif]));
            foreach (['envoi_departs', 'envoi_contenus_envoyes', 'envoi_registre_envois'] as $t) {
                DB::statement("REVOKE ALL ON public.{$t} FROM {$role}");
                DB::statement("GRANT SELECT, INSERT ON public.{$t} TO {$role}");
            }
            DB::statement("GRANT UPDATE (issue, motif_abandon, etape, maj_le) ON public.envoi_departs TO {$role}");
            DB::statement("GRANT UPDATE (masque_le) ON public.envoi_contenus_envoyes TO {$role}");
            foreach ($ajoutees as $c) {
                DB::statement('GRANT UPDATE ("' . str_replace('"', '""', $c) . "\") ON public.envoi_contenus_envoyes TO {$role}");
            }
        }
    }

    /** Retour arrière INERTE : le registre des envois est conservé (aucun DROP). */
    public function down(): void {}
};
