<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * ENV-POOL-A (ADR-K0 §10, lot K19) — pool d'envoi rotatif : `envoi_pools`, `envoi_pool_membres`, `envoi_affectations`.
 * MIGRATION SEULE : rien ne la lit encore. `envoi_ips` et `envoi_domaines.ip_id` existent déjà (FINI-M0A).
 * AJOUT SEUL, RLS forcée par espace, rôle applicatif sans DELETE/TRUNCATE.
 *  - envoi_pools : un ou plusieurs par espace ; fermeture par `ferme_le` (NULL → non NULL seulement).
 *  - envoi_pool_membres : type ip|domaine|boite ; état actif|pause|retire ; plafond par jour ; date d'entrée.
 *    Seuls `etat` et `plafond_jour` peuvent changer ; `retire` est TERMINAL (jamais de retour en arrière).
 *  - envoi_affectations : UN triplet (domaine, IP, boîte) par inscription, fixé au premier message, JAMAIS modifié.
 * Triggers de cohérence : affectation = IP, domaine et boîte membres non retirés du MÊME pool ouvert, boîte @domaine, ip_id du domaine respecté,
 *   flux (IP, domaine) = flux du pool ; membre : flux identique au pool, pool fermé = ni INSERT ni retour à actif.
 * Aucune donnée n'est effacée. `down()` inerte.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE IF NOT EXISTS envoi_pools (
                id           UUID        PRIMARY KEY,
                workspace_id UUID        NOT NULL REFERENCES workspaces(id),
                nom          TEXT        NOT NULL CHECK (btrim(nom) <> ''),
                flux         TEXT        NOT NULL CHECK (flux IN ('prospection', 'lettre')),
                auteur       TEXT        NOT NULL,
                cree_le      TIMESTAMPTZ NOT NULL DEFAULT now(),
                ferme_le     TIMESTAMPTZ NULL,
                UNIQUE (workspace_id, nom),
                UNIQUE (workspace_id, id)
            );
            COMMENT ON TABLE envoi_pools IS 'ENV-POOL-A : pools d''envoi par espace. Ajout seul ; seul ferme_le NULL -> non NULL est permis.';

            CREATE TABLE IF NOT EXISTS envoi_pool_membres (
                id           UUID        PRIMARY KEY,
                workspace_id UUID        NOT NULL REFERENCES workspaces(id),
                pool_id      UUID        NOT NULL,
                type         TEXT        NOT NULL CHECK (type IN ('ip', 'domaine', 'boite')),
                ip_id        UUID        NULL,
                domaine_nom  TEXT        NULL,
                boite_id     UUID        NULL,
                etat         TEXT        NOT NULL DEFAULT 'actif' CHECK (etat IN ('actif', 'pause', 'retire')),
                plafond_jour INTEGER     NULL CHECK (plafond_jour IS NULL OR plafond_jour >= 0),
                entre_le     DATE        NOT NULL DEFAULT CURRENT_DATE,
                auteur       TEXT        NOT NULL,
                cree_le      TIMESTAMPTZ NOT NULL DEFAULT now(),
                UNIQUE (workspace_id, id),
                FOREIGN KEY (workspace_id, pool_id)     REFERENCES envoi_pools (workspace_id, id),
                FOREIGN KEY (workspace_id, ip_id)       REFERENCES envoi_ips (workspace_id, id),
                FOREIGN KEY (workspace_id, domaine_nom) REFERENCES envoi_domaines (workspace_id, nom),
                FOREIGN KEY (workspace_id, boite_id)    REFERENCES envoi_boites (workspace_id, id),
                CHECK (
                    (type = 'ip'      AND ip_id IS NOT NULL AND domaine_nom IS NULL     AND boite_id IS NULL) OR
                    (type = 'domaine' AND ip_id IS NULL     AND domaine_nom IS NOT NULL AND boite_id IS NULL) OR
                    (type = 'boite'   AND ip_id IS NULL     AND domaine_nom IS NULL     AND boite_id IS NOT NULL)
                )
            );
            CREATE UNIQUE INDEX IF NOT EXISTS envoi_pool_membres_ip_unique ON envoi_pool_membres (pool_id, ip_id) WHERE ip_id IS NOT NULL;
            CREATE UNIQUE INDEX IF NOT EXISTS envoi_pool_membres_domaine_unique ON envoi_pool_membres (pool_id, domaine_nom) WHERE domaine_nom IS NOT NULL;
            CREATE UNIQUE INDEX IF NOT EXISTS envoi_pool_membres_boite_unique ON envoi_pool_membres (pool_id, boite_id) WHERE boite_id IS NOT NULL;
            COMMENT ON TABLE envoi_pool_membres IS 'ENV-POOL-A : membres d''un pool (ip, domaine ou boite). Seuls etat et plafond_jour changent ; retire est terminal.';

            CREATE TABLE IF NOT EXISTS envoi_affectations (
                id             UUID        PRIMARY KEY,
                workspace_id   UUID        NOT NULL REFERENCES workspaces(id),
                inscription_id UUID        NOT NULL,
                pool_id        UUID        NOT NULL,
                ip_id          UUID        NOT NULL,
                domaine_nom    TEXT        NOT NULL,
                boite_id       UUID        NOT NULL,
                auteur         TEXT        NOT NULL,
                cree_le        TIMESTAMPTZ NOT NULL DEFAULT now(),
                UNIQUE (workspace_id, inscription_id),
                FOREIGN KEY (workspace_id, inscription_id) REFERENCES envoi_inscriptions (workspace_id, id),
                FOREIGN KEY (workspace_id, pool_id)        REFERENCES envoi_pools (workspace_id, id),
                FOREIGN KEY (workspace_id, ip_id)          REFERENCES envoi_ips (workspace_id, id),
                FOREIGN KEY (workspace_id, domaine_nom)    REFERENCES envoi_domaines (workspace_id, nom),
                FOREIGN KEY (workspace_id, boite_id)       REFERENCES envoi_boites (workspace_id, id)
            );
            COMMENT ON TABLE envoi_affectations IS 'ENV-POOL-A : triplet (domaine, IP, boite) fixé par inscription au premier message. Ajout seul, jamais modifié.';

            ALTER TABLE envoi_pools ENABLE ROW LEVEL SECURITY;
            ALTER TABLE envoi_pools FORCE ROW LEVEL SECURITY;
            DROP POLICY IF EXISTS envoi_pools_workspace_isolation ON envoi_pools;
            CREATE POLICY envoi_pools_workspace_isolation ON envoi_pools FOR ALL
                USING (workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), ''))
                WITH CHECK (workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), ''));
            ALTER TABLE envoi_pool_membres ENABLE ROW LEVEL SECURITY;
            ALTER TABLE envoi_pool_membres FORCE ROW LEVEL SECURITY;
            DROP POLICY IF EXISTS envoi_pool_membres_workspace_isolation ON envoi_pool_membres;
            CREATE POLICY envoi_pool_membres_workspace_isolation ON envoi_pool_membres FOR ALL
                USING (workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), ''))
                WITH CHECK (workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), ''));
            ALTER TABLE envoi_affectations ENABLE ROW LEVEL SECURITY;
            ALTER TABLE envoi_affectations FORCE ROW LEVEL SECURITY;
            DROP POLICY IF EXISTS envoi_affectations_workspace_isolation ON envoi_affectations;
            CREATE POLICY envoi_affectations_workspace_isolation ON envoi_affectations FOR ALL
                USING (workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), ''))
                WITH CHECK (workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), ''));

            CREATE OR REPLACE FUNCTION envoi_pools_ajout_seul() RETURNS trigger AS $f$
            BEGIN
                IF TG_OP = 'UPDATE'
                   AND OLD.ferme_le IS NULL AND NEW.ferme_le IS NOT NULL
                   AND NEW.id = OLD.id AND NEW.workspace_id = OLD.workspace_id AND NEW.nom = OLD.nom
                   AND NEW.flux = OLD.flux AND NEW.auteur = OLD.auteur AND NEW.cree_le = OLD.cree_le THEN
                    RETURN NEW;
                END IF;
                RAISE EXCEPTION 'envoi_pools : ajout seulement (seule la fermeture, ferme_le NULL vers non NULL, est permise ; DELETE/TRUNCATE refusés)';
            END $f$ LANGUAGE plpgsql SET search_path = pg_catalog, public;
            DROP TRIGGER IF EXISTS envoi_pools_ajout_seul ON envoi_pools;
            CREATE TRIGGER envoi_pools_ajout_seul BEFORE UPDATE OR DELETE ON envoi_pools
                FOR EACH ROW EXECUTE FUNCTION envoi_pools_ajout_seul();
            DROP TRIGGER IF EXISTS envoi_pools_pas_de_truncate ON envoi_pools;
            CREATE TRIGGER envoi_pools_pas_de_truncate BEFORE TRUNCATE ON envoi_pools
                FOR EACH STATEMENT EXECUTE FUNCTION envoi_pools_ajout_seul();

            CREATE OR REPLACE FUNCTION envoi_pool_membres_ajout_seul() RETURNS trigger AS $f$
            BEGIN
                IF TG_OP = 'UPDATE'
                   AND OLD.etat <> 'retire'
                   AND NEW.id = OLD.id AND NEW.workspace_id = OLD.workspace_id AND NEW.pool_id = OLD.pool_id
                   AND NEW.type = OLD.type AND NEW.ip_id IS NOT DISTINCT FROM OLD.ip_id
                   AND NEW.domaine_nom IS NOT DISTINCT FROM OLD.domaine_nom AND NEW.boite_id IS NOT DISTINCT FROM OLD.boite_id
                   AND NEW.entre_le = OLD.entre_le AND NEW.auteur = OLD.auteur AND NEW.cree_le = OLD.cree_le THEN
                    RETURN NEW;
                END IF;
                RAISE EXCEPTION 'envoi_pool_membres : seuls etat et plafond_jour changent, un membre retiré est définitif ; DELETE/TRUNCATE refusés';
            END $f$ LANGUAGE plpgsql SET search_path = pg_catalog, public;
            DROP TRIGGER IF EXISTS envoi_pool_membres_ajout_seul ON envoi_pool_membres;
            CREATE TRIGGER envoi_pool_membres_ajout_seul BEFORE UPDATE OR DELETE ON envoi_pool_membres
                FOR EACH ROW EXECUTE FUNCTION envoi_pool_membres_ajout_seul();
            DROP TRIGGER IF EXISTS envoi_pool_membres_pas_de_truncate ON envoi_pool_membres;
            CREATE TRIGGER envoi_pool_membres_pas_de_truncate BEFORE TRUNCATE ON envoi_pool_membres
                FOR EACH STATEMENT EXECUTE FUNCTION envoi_pool_membres_ajout_seul();

            CREATE OR REPLACE FUNCTION envoi_affectations_ajout_seul() RETURNS trigger AS $f$
            BEGIN
                RAISE EXCEPTION 'envoi_affectations : ajout seulement, le triplet d''un fil ne change jamais ; UPDATE/DELETE/TRUNCATE refusés';
            END $f$ LANGUAGE plpgsql SET search_path = pg_catalog, public;
            DROP TRIGGER IF EXISTS envoi_affectations_ajout_seul ON envoi_affectations;
            CREATE TRIGGER envoi_affectations_ajout_seul BEFORE UPDATE OR DELETE ON envoi_affectations
                FOR EACH ROW EXECUTE FUNCTION envoi_affectations_ajout_seul();
            DROP TRIGGER IF EXISTS envoi_affectations_pas_de_truncate ON envoi_affectations;
            CREATE TRIGGER envoi_affectations_pas_de_truncate BEFORE TRUNCATE ON envoi_affectations
                FOR EACH STATEMENT EXECUTE FUNCTION envoi_affectations_ajout_seul();
            -- Règles de cohérence : fermeture du pool, flux croisé, triplet d'affectation.
            CREATE OR REPLACE FUNCTION envoi_pool_membres_coherence() RETURNS trigger AS $f$
            DECLARE
                v_ferme TIMESTAMPTZ;
                v_flux  TEXT;
                v_autre TEXT;
                v_trouve BOOLEAN := true;
            BEGIN
                SELECT p.ferme_le, p.flux INTO v_ferme, v_flux
                  FROM envoi_pools p WHERE p.workspace_id = NEW.workspace_id AND p.id = NEW.pool_id;
                v_trouve := FOUND; -- pool d'un autre espace : la clé étrangère composite le refuse (23503)
                IF v_ferme IS NOT NULL THEN
                    IF TG_OP = 'INSERT' THEN
                        RAISE EXCEPTION 'envoi_pool_membres : pool fermé, aucun membre ne peut y être ajouté' USING ERRCODE = '23514';
                    ELSIF NEW.etat = 'actif' AND OLD.etat IS DISTINCT FROM 'actif' THEN
                        RAISE EXCEPTION 'envoi_pool_membres : pool fermé, un membre ne peut pas repasser à actif' USING ERRCODE = '23514';
                    END IF;
                END IF;
                IF TG_OP = 'INSERT' THEN
                    IF NEW.type = 'ip' THEN
                        SELECT i.flux INTO v_autre FROM envoi_ips i WHERE i.workspace_id = NEW.workspace_id AND i.id = NEW.ip_id;
                        v_trouve := v_trouve AND FOUND;
                    ELSIF NEW.type = 'domaine' THEN
                        SELECT d.flux INTO v_autre FROM envoi_domaines d WHERE d.workspace_id = NEW.workspace_id AND d.nom = NEW.domaine_nom;
                        v_trouve := v_trouve AND FOUND;
                    ELSE
                        v_autre := v_flux; -- envoi_boites n'a pas de colonne flux : le flux d'une boîte suit son domaine (voir affectations)
                    END IF;
                    -- IP ou domaine introuvable dans CET espace : la clé étrangère composite le refuse (23503), pas de doublon d'erreur.
                    IF v_trouve AND v_autre IS DISTINCT FROM v_flux THEN
                        RAISE EXCEPTION 'envoi_pool_membres : le flux du membre (%) diffère de celui du pool (%)', COALESCE(v_autre, 'non défini'), v_flux USING ERRCODE = '23514';
                    END IF;
                END IF;
                RETURN NEW;
            END $f$ LANGUAGE plpgsql SET search_path = pg_catalog, public;
            DROP TRIGGER IF EXISTS envoi_pool_membres_coherence_ins ON envoi_pool_membres;
            CREATE TRIGGER envoi_pool_membres_coherence_ins BEFORE INSERT ON envoi_pool_membres
                FOR EACH ROW EXECUTE FUNCTION envoi_pool_membres_coherence();
            DROP TRIGGER IF EXISTS envoi_pool_membres_coherence_upd ON envoi_pool_membres;
            CREATE TRIGGER envoi_pool_membres_coherence_upd BEFORE UPDATE OF etat ON envoi_pool_membres
                FOR EACH ROW EXECUTE FUNCTION envoi_pool_membres_coherence();

            CREATE OR REPLACE FUNCTION envoi_affectations_coherence() RETURNS trigger AS $f$
            DECLARE
                v_ferme  TIMESTAMPTZ;
                v_flux   TEXT;
                v_adr    TEXT;
                v_dflux  TEXT;
                v_dip    UUID;
                v_iflux  TEXT;
            BEGIN
                SELECT p.ferme_le, p.flux INTO v_ferme, v_flux
                  FROM envoi_pools p WHERE p.workspace_id = NEW.workspace_id AND p.id = NEW.pool_id;
                IF NOT FOUND OR v_ferme IS NOT NULL THEN
                    RAISE EXCEPTION 'envoi_affectations : pool inconnu ou fermé' USING ERRCODE = '23514';
                END IF;
                IF NOT EXISTS (SELECT 1 FROM envoi_pool_membres m WHERE m.workspace_id = NEW.workspace_id AND m.pool_id = NEW.pool_id
                               AND m.type = 'ip' AND m.ip_id = NEW.ip_id AND m.etat <> 'retire') THEN
                    RAISE EXCEPTION 'envoi_affectations : l''IP n''est pas un membre non retiré de ce pool' USING ERRCODE = '23514';
                END IF;
                IF NOT EXISTS (SELECT 1 FROM envoi_pool_membres m WHERE m.workspace_id = NEW.workspace_id AND m.pool_id = NEW.pool_id
                               AND m.type = 'domaine' AND m.domaine_nom = NEW.domaine_nom AND m.etat <> 'retire') THEN
                    RAISE EXCEPTION 'envoi_affectations : le domaine n''est pas un membre non retiré de ce pool' USING ERRCODE = '23514';
                END IF;
                IF NOT EXISTS (SELECT 1 FROM envoi_pool_membres m WHERE m.workspace_id = NEW.workspace_id AND m.pool_id = NEW.pool_id
                               AND m.type = 'boite' AND m.boite_id = NEW.boite_id AND m.etat <> 'retire') THEN
                    RAISE EXCEPTION 'envoi_affectations : la boîte n''est pas un membre non retiré de ce pool' USING ERRCODE = '23514';
                END IF;
                SELECT b.adresse INTO v_adr FROM envoi_boites b WHERE b.workspace_id = NEW.workspace_id AND b.id = NEW.boite_id;
                IF v_adr IS NULL OR right(lower(v_adr), length(NEW.domaine_nom) + 1) <> '@' || lower(NEW.domaine_nom) THEN
                    RAISE EXCEPTION 'envoi_affectations : l''adresse de la boîte ne se termine pas par @domaine' USING ERRCODE = '23514';
                END IF;
                SELECT d.flux, d.ip_id INTO v_dflux, v_dip FROM envoi_domaines d WHERE d.workspace_id = NEW.workspace_id AND d.nom = NEW.domaine_nom;
                IF v_dip IS NOT NULL AND v_dip <> NEW.ip_id THEN
                    RAISE EXCEPTION 'envoi_affectations : l''IP diffère de l''IP posée sur le domaine' USING ERRCODE = '23514';
                END IF;
                SELECT i.flux INTO v_iflux FROM envoi_ips i WHERE i.workspace_id = NEW.workspace_id AND i.id = NEW.ip_id;
                IF v_iflux IS DISTINCT FROM v_flux OR v_dflux IS DISTINCT FROM v_flux THEN
                    RAISE EXCEPTION 'envoi_affectations : le flux de l''IP ou du domaine diffère de celui du pool (%)', v_flux USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END $f$ LANGUAGE plpgsql SET search_path = pg_catalog, public;
            DROP TRIGGER IF EXISTS envoi_affectations_coherence ON envoi_affectations;
            CREATE TRIGGER envoi_affectations_coherence BEFORE INSERT ON envoi_affectations
                FOR EACH ROW EXECUTE FUNCTION envoi_affectations_coherence();
        SQL);

        // Clés vers `envoi_boites` : repose si le retour de 2026_11_10_000040 les a retirées (aller-retour NR-17).
        DB::unprepared(<<<'SQL'
            DO $$
            BEGIN
                IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE contype = 'f' AND conrelid = 'envoi_pool_membres'::regclass AND confrelid = 'envoi_boites'::regclass) THEN
                    ALTER TABLE envoi_pool_membres ADD CONSTRAINT envoi_pool_membres_workspace_id_boite_id_fkey
                        FOREIGN KEY (workspace_id, boite_id) REFERENCES envoi_boites (workspace_id, id);
                END IF;
                IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE contype = 'f' AND conrelid = 'envoi_affectations'::regclass AND confrelid = 'envoi_boites'::regclass) THEN
                    ALTER TABLE envoi_affectations ADD CONSTRAINT envoi_affectations_workspace_id_boite_id_fkey
                        FOREIGN KEY (workspace_id, boite_id) REFERENCES envoi_boites (workspace_id, id);
                END IF;
            END $$;
        SQL);

        $roleApplicatif = (string) config('database.connections.pgsql_app.username', 'axion_app');
        if ($roleApplicatif !== '' && DB::selectOne('SELECT 1 AS e FROM pg_roles WHERE rolname = ?', [$roleApplicatif]) !== null) {
            $role = '"' . str_replace('"', '""', $roleApplicatif) . '"';
            foreach (['envoi_pools', 'envoi_pool_membres', 'envoi_affectations'] as $table) {
                DB::statement("REVOKE UPDATE, DELETE, TRUNCATE ON public.{$table} FROM {$role}");
                DB::statement("GRANT SELECT, INSERT ON public.{$table} TO {$role}");
            }
            DB::statement("GRANT UPDATE (ferme_le) ON public.envoi_pools TO {$role}");
            DB::statement("GRANT UPDATE (etat, plafond_jour) ON public.envoi_pool_membres TO {$role}");
        }
    }

    /** Retour arrière INERTE : tables, lignes et protections sont conservées. */
    public function down(): void {}
};
