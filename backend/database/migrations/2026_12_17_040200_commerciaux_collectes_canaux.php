<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * V2-46 / V2-48 / V2-47 — canaux de contact d'un commercial collecté. ADDITIF SEULEMENT, rien n'est supprimé. `down()` inerte.
 *
 * - V2-46 : `email_empreinte` (sha256 de l'adresse normalisée, jamais l'adresse) et `canaux_disponibles` (tableau, DÉRIVÉ par déclencheur,
 *   jamais posé à la main) : `email` si une empreinte existe ; `appel` si un téléphone existe ; `sms` si ce téléphone est un mobile français
 *   (+336/+337) — le SMS n'est que PRÉPARÉ, rien ne part. Un canal opposé est retiré de la liste ; une fiche opposée (`oppose_le`) ou effacée (`efface_le`) n'a AUCUN canal.
 * - V2-48 : `commerciaux_collectes_bases` — base légale (intérêt légitime B2B, consentement daté, contrat) PAR CANAL, en ajout seul :
 *   un changement de base ajoute une ligne, la plus récente fait foi, l'historique reste.
 * - V2-47 : `commerciaux_collectes_oppositions_canaux` — opposition PAR CANAL (email | sms | appel), en ajout seul, une par (commercial, canal).
 *   Une opposition ne supprime ni le commercial ni ses coordonnées : elle retire le canal de `canaux_disponibles`.
 * - RLS activée ET forcée ; droits du rôle applicatif : SELECT + INSERT seulement sur les deux nouvelles tables.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE commerciaux_collectes ADD COLUMN IF NOT EXISTS email_empreinte CHAR(64) NULL');
        DB::statement('ALTER TABLE commerciaux_collectes DROP CONSTRAINT IF EXISTS commerciaux_collectes_email_empreinte_check');
        DB::statement("ALTER TABLE commerciaux_collectes ADD CONSTRAINT commerciaux_collectes_email_empreinte_check CHECK (email_empreinte IS NULL OR email_empreinte ~ '^[0-9a-f]{64}$')");
        DB::statement("ALTER TABLE commerciaux_collectes ADD COLUMN IF NOT EXISTS canaux_disponibles TEXT[] NOT NULL DEFAULT '{}'");
        DB::statement('ALTER TABLE commerciaux_collectes DROP CONSTRAINT IF EXISTS commerciaux_collectes_canaux_check');
        DB::statement("ALTER TABLE commerciaux_collectes ADD CONSTRAINT commerciaux_collectes_canaux_check CHECK (canaux_disponibles <@ ARRAY['email','sms','appel']::TEXT[])");

        DB::statement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS commerciaux_collectes_oppositions_canaux (
                id            BIGSERIAL   PRIMARY KEY,
                workspace_id  UUID        NOT NULL REFERENCES workspaces(id),
                commercial_id UUID        NOT NULL,
                canal         TEXT        NOT NULL CHECK (canal IN ('email', 'sms', 'appel')),
                source        TEXT        NOT NULL CHECK (char_length(source) BETWEEN 1 AND 100 AND position('@' IN source) = 0),
                cree_le       TIMESTAMPTZ NOT NULL DEFAULT now(),
                CONSTRAINT commerciaux_collectes_oppositions_canaux_une UNIQUE (commercial_id, canal),
                CONSTRAINT commerciaux_collectes_oppositions_canaux_fk FOREIGN KEY (workspace_id, commercial_id) REFERENCES commerciaux_collectes (workspace_id, id)
            )
            SQL);
        DB::statement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS commerciaux_collectes_bases (
                id              BIGSERIAL   PRIMARY KEY,
                workspace_id    UUID        NOT NULL REFERENCES workspaces(id),
                commercial_id   UUID        NOT NULL,
                canal           TEXT        NOT NULL CHECK (canal IN ('email', 'sms', 'appel')),
                base_legale     TEXT        NOT NULL CHECK (base_legale IN ('interet_legitime_b2b', 'consentement', 'contrat')),
                consentement_le TIMESTAMPTZ NULL,
                preuve          TEXT        NULL CHECK (preuve IS NULL OR (char_length(preuve) <= 500 AND position('@' IN preuve) = 0)),
                cree_le         TIMESTAMPTZ NOT NULL DEFAULT now(),
                CONSTRAINT commerciaux_collectes_bases_consentement CHECK ((base_legale = 'consentement') = (consentement_le IS NOT NULL)),
                CONSTRAINT commerciaux_collectes_bases_fk FOREIGN KEY (workspace_id, commercial_id) REFERENCES commerciaux_collectes (workspace_id, id)
            )
            SQL);
        DB::statement('CREATE INDEX IF NOT EXISTS commerciaux_collectes_bases_par_canal ON commerciaux_collectes_bases (commercial_id, canal, id DESC)');

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION commerciaux_collectes_calcule_canaux() RETURNS trigger AS $f$
            DECLARE liste TEXT[] := '{}';
            BEGIN
                -- Fiche opposée (oppose_le) ou effacée (efface_le) : aucun canal, jamais contactable.
                IF NEW.oppose_le IS NOT NULL OR NEW.efface_le IS NOT NULL THEN
                    -- Cas unique où la garde V2-01 refuserait un changement : effacement posé sur une fiche non opposée.
                    -- La liste reste alors celle d'avant ; les lectures filtrent de toute façon oppose_le / efface_le.
                    IF TG_OP = 'UPDATE' AND NEW.efface_le IS NOT NULL AND OLD.efface_le IS NULL AND OLD.oppose_le IS NULL THEN
                        NEW.canaux_disponibles := OLD.canaux_disponibles;
                    ELSE
                        NEW.canaux_disponibles := '{}';
                    END IF;
                    RETURN NEW;
                END IF;
                IF NEW.email_empreinte IS NOT NULL THEN liste := array_append(liste, 'email'); END IF;
                IF NEW.telephone IS NOT NULL THEN
                    liste := array_append(liste, 'appel');
                    IF NEW.telephone ~ '^\+33[67]' THEN liste := array_append(liste, 'sms'); END IF;
                END IF;
                NEW.canaux_disponibles := ARRAY(
                    SELECT x FROM unnest(liste) AS x
                    WHERE NOT EXISTS (SELECT 1 FROM commerciaux_collectes_oppositions_canaux o WHERE o.workspace_id = NEW.workspace_id AND o.commercial_id = NEW.id AND o.canal = x)
                    ORDER BY x);
                RETURN NEW;
            END $f$ LANGUAGE plpgsql SET search_path = pg_catalog, public, pg_temp
            SQL);
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION commerciaux_collectes_opposition_recalcule() RETURNS trigger AS $f$
            BEGIN
                UPDATE commerciaux_collectes SET modifie_le = now() WHERE workspace_id = NEW.workspace_id AND id = NEW.commercial_id AND efface_le IS NULL;
                RETURN NULL;
            END $f$ LANGUAGE plpgsql SET search_path = pg_catalog, public, pg_temp
            SQL);
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION commerciaux_collectes_canaux_ajout_seul() RETURNS trigger AS $f$
            BEGIN
                RAISE EXCEPTION '% : ajout seulement (UPDATE/DELETE/TRUNCATE refusés)', TG_TABLE_NAME;
            END $f$ LANGUAGE plpgsql SET search_path = pg_catalog, public, pg_temp
            SQL);

        $declencheurs = [
            ['commerciaux_collectes_canaux_calcul', 'commerciaux_collectes', 'BEFORE INSERT OR UPDATE', 'ROW', 'commerciaux_collectes_calcule_canaux'],
            ['commerciaux_collectes_oppositions_canaux_recalcul', 'commerciaux_collectes_oppositions_canaux', 'AFTER INSERT', 'ROW', 'commerciaux_collectes_opposition_recalcule'],
            ['commerciaux_collectes_oppositions_canaux_ajout_seul', 'commerciaux_collectes_oppositions_canaux', 'BEFORE UPDATE OR DELETE', 'ROW', 'commerciaux_collectes_canaux_ajout_seul'],
            ['commerciaux_collectes_oppositions_canaux_pas_de_truncate', 'commerciaux_collectes_oppositions_canaux', 'BEFORE TRUNCATE', 'STATEMENT', 'commerciaux_collectes_canaux_ajout_seul'],
            ['commerciaux_collectes_bases_ajout_seul', 'commerciaux_collectes_bases', 'BEFORE UPDATE OR DELETE', 'ROW', 'commerciaux_collectes_canaux_ajout_seul'],
            ['commerciaux_collectes_bases_pas_de_truncate', 'commerciaux_collectes_bases', 'BEFORE TRUNCATE', 'STATEMENT', 'commerciaux_collectes_canaux_ajout_seul'],
        ];
        foreach ($declencheurs as [$nom, $table, $quand, $pour, $fonction]) {
            DB::statement("DROP TRIGGER IF EXISTS {$nom} ON {$table}");
            DB::statement("CREATE TRIGGER {$nom} {$quand} ON {$table} FOR EACH {$pour} EXECUTE FUNCTION {$fonction}()");
        }

        // Rattrapage des lignes déjà présentes (téléphone connu) : recalcul par le déclencheur, aucune autre colonne touchée.
        DB::statement('UPDATE commerciaux_collectes SET modifie_le = modifie_le WHERE efface_le IS NULL');

        foreach (['commerciaux_collectes_oppositions_canaux', 'commerciaux_collectes_bases'] as $t) {
            DB::statement("ALTER TABLE {$t} ENABLE ROW LEVEL SECURITY");
            DB::statement("ALTER TABLE {$t} FORCE ROW LEVEL SECURITY");
            DB::statement("DROP POLICY IF EXISTS {$t}_workspace_isolation ON {$t}");
            DB::statement("CREATE POLICY {$t}_workspace_isolation ON {$t} FOR ALL
                USING (workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), ''))
                WITH CHECK (workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), ''))");
        }
        DB::statement("COMMENT ON TABLE commerciaux_collectes_oppositions_canaux IS 'V2-47 : opposition par canal (email|sms|appel), ajout seul ; ne supprime rien.'");
        DB::statement("COMMENT ON TABLE commerciaux_collectes_bases IS 'V2-48 : base légale et consentement par canal, ajout seul (la plus récente fait foi).'");

        $roleApplicatif = (string) config('database.connections.pgsql_app.username', 'axion_app');
        if ($roleApplicatif !== '' && DB::selectOne('SELECT 1 AS e FROM pg_roles WHERE rolname = ?', [$roleApplicatif]) !== null) {
            $role = '"' . str_replace('"', '""', $roleApplicatif) . '"';
            DB::statement('REVOKE ALL ON public.commerciaux_collectes_oppositions_canaux, public.commerciaux_collectes_bases FROM ' . $role);
            DB::statement('GRANT SELECT, INSERT ON public.commerciaux_collectes_oppositions_canaux, public.commerciaux_collectes_bases TO ' . $role);
            DB::statement('GRANT USAGE, SELECT ON SEQUENCE public.commerciaux_collectes_oppositions_canaux_id_seq, public.commerciaux_collectes_bases_id_seq TO ' . $role);
        }
    }

    /** Retour arrière INERTE : oppositions, bases légales et empreintes conservées. */
    public function down(): void
    {
        // Volontairement vide.
    }
};
