<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * V2-04 (reste) — d'où vient chaque information d'un commercial collecté, et de quoi décider. ADDITIF SEULEMENT. `down()` inerte.
 *
 * - `commerciaux_collectes_valeurs` : une ligne par valeur VUE (champ, valeur, page ou saisie à la main), qu'elle soit retenue ou non.
 *   `vu_le` / `passage_id` = première fois ; `revu_le` = dernière fois (avance seulement). La valeur ne change jamais ; seul
 *   l'effacement décidé (`efface_le`) la vide, par déclencheur. Les numéros vus entrent au registre d'opposition dès l'opposition ou
 *   l'effacement de la fiche, sauf ceux d'une AUTRE fiche vivante (sa collecte ne doit pas être bloquée).
 * - `commerciaux_collectes_propositions` : un désaccord (« conflit ») ou un doublon possible (« fusion ») à décider par une personne.
 *   Aucune donnée personnelle ici : la valeur proposée est lue dans `valeurs`. Une décision est définitive (garde en base :
 *   deux décisions simultanées ne passent pas) ; « plus tard » pose seulement `reporte_le`.
 * - Rien ne se supprime (DELETE/TRUNCATE refusés). RLS forcée, clés composites avec l'espace. Pas de clé vers `users` : la trace survit au compte.
 * - Index des homonymes (réserve de la relecture de #1012), lu à chaque fiche créée par la collecte.
 */
return new class extends Migration
{
    private const VALEURS = 'commerciaux_collectes_valeurs';

    private const PROPOSITIONS = 'commerciaux_collectes_propositions';

    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS commerciaux_collectes_valeurs (
                id            BIGSERIAL   PRIMARY KEY,
                workspace_id  UUID        NOT NULL REFERENCES workspaces(id),
                commercial_id UUID        NOT NULL,
                champ         TEXT        NOT NULL CHECK (champ IN ('telephone', 'nom', 'code_postal', 'departement', 'region')),
                valeur        TEXT        NULL CHECK (valeur IS NULL OR length(valeur) BETWEEN 1 AND 200), -- NULL seulement après effacement décidé
                origine       TEXT        NOT NULL CHECK (origine IN ('collecte', 'manuelle')),
                source_id     UUID        NULL REFERENCES commerciaux_collectes_sources(id),
                passage_id    UUID        NULL,
                saisi_par     UUID        NULL,
                vu_le         TIMESTAMPTZ NOT NULL DEFAULT now(),
                revu_le       TIMESTAMPTZ NOT NULL DEFAULT now(),
                CONSTRAINT commerciaux_collectes_valeurs_espace_id UNIQUE (workspace_id, id),
                CONSTRAINT commerciaux_collectes_valeurs_origine_page CHECK ((origine = 'collecte') = (source_id IS NOT NULL)),
                CONSTRAINT commerciaux_collectes_valeurs_saisie CHECK (origine = 'manuelle' OR saisi_par IS NULL),
                CONSTRAINT commerciaux_collectes_valeurs_commercial_fk FOREIGN KEY (workspace_id, commercial_id) REFERENCES commerciaux_collectes (workspace_id, id),
                CONSTRAINT commerciaux_collectes_valeurs_passage_fk FOREIGN KEY (workspace_id, passage_id) REFERENCES collecte_passages (workspace_id, id)
            )
            SQL);
        DB::statement("CREATE UNIQUE INDEX IF NOT EXISTS commerciaux_collectes_valeurs_une_par_page ON commerciaux_collectes_valeurs
            (commercial_id, champ, origine, COALESCE(source_id, '00000000-0000-0000-0000-000000000000'::uuid), md5(valeur))");

        DB::statement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS commerciaux_collectes_propositions (
                id            BIGSERIAL   PRIMARY KEY,
                workspace_id  UUID        NOT NULL REFERENCES workspaces(id),
                type          TEXT        NOT NULL CHECK (type IN ('conflit', 'fusion')),
                commercial_id UUID        NOT NULL,
                champ         TEXT        NULL CHECK (champ IS NULL OR champ IN ('telephone', 'nom', 'code_postal')),
                valeur_id     BIGINT      NULL,
                autre_id      UUID        NULL,
                motif         TEXT        NULL CHECK (motif IS NULL OR motif IN ('meme_telephone', 'meme_nom_code_postal')),
                statut        TEXT        NOT NULL DEFAULT 'en_attente',
                reporte_le    TIMESTAMPTZ NULL,
                retenu_id     UUID        NULL, -- fusion : la fiche gardée comme principale
                decide_par    UUID        NULL,
                decide_le     TIMESTAMPTZ NULL,
                cree_le       TIMESTAMPTZ NOT NULL DEFAULT now(),
                CONSTRAINT commerciaux_collectes_propositions_forme CHECK (
                    (type = 'conflit' AND champ IS NOT NULL AND valeur_id IS NOT NULL AND autre_id IS NULL AND motif IS NULL AND retenu_id IS NULL
                        AND statut IN ('en_attente', 'gardee', 'remplacee', 'caduque'))
                    OR (type = 'fusion' AND champ IS NULL AND valeur_id IS NULL AND autre_id IS NOT NULL AND motif IS NOT NULL AND autre_id <> commercial_id
                        AND statut IN ('en_attente', 'fusionnee', 'distinctes', 'caduque')
                        AND (statut = 'fusionnee') = (retenu_id IS NOT NULL) AND (retenu_id IS NULL OR retenu_id IN (commercial_id, autre_id)))),
                CONSTRAINT commerciaux_collectes_propositions_decision CHECK ((statut = 'en_attente') = (decide_le IS NULL) AND (decide_le IS NOT NULL OR decide_par IS NULL)),
                CONSTRAINT commerciaux_collectes_propositions_commercial_fk FOREIGN KEY (workspace_id, commercial_id) REFERENCES commerciaux_collectes (workspace_id, id),
                CONSTRAINT commerciaux_collectes_propositions_autre_fk FOREIGN KEY (workspace_id, autre_id) REFERENCES commerciaux_collectes (workspace_id, id),
                CONSTRAINT commerciaux_collectes_propositions_valeur_fk FOREIGN KEY (workspace_id, valeur_id) REFERENCES commerciaux_collectes_valeurs (workspace_id, id)
            )
            SQL);
        DB::statement("CREATE UNIQUE INDEX IF NOT EXISTS commerciaux_collectes_propositions_un_conflit ON commerciaux_collectes_propositions (valeur_id) WHERE type = 'conflit'");
        DB::statement("CREATE UNIQUE INDEX IF NOT EXISTS commerciaux_collectes_propositions_une_paire ON commerciaux_collectes_propositions (LEAST(commercial_id, autre_id), GREATEST(commercial_id, autre_id)) WHERE type = 'fusion'");
        DB::statement("CREATE INDEX IF NOT EXISTS commerciaux_collectes_propositions_a_decider ON commerciaux_collectes_propositions (workspace_id, id) WHERE statut = 'en_attente'");
        DB::statement('CREATE INDEX IF NOT EXISTS commerciaux_collectes_propositions_par_fiche ON commerciaux_collectes_propositions (commercial_id)');
        DB::statement('CREATE INDEX IF NOT EXISTS commerciaux_collectes_homonymes ON commerciaux_collectes (workspace_id, code_postal, lower(nom)) WHERE nom IS NOT NULL AND code_postal IS NOT NULL');

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION commerciaux_collectes_valeurs_garde() RETURNS trigger AS $f$
            BEGIN
                IF TG_OP = 'INSERT' THEN
                    IF NEW.valeur IS NULL OR EXISTS (SELECT 1 FROM commerciaux_collectes c WHERE c.id = NEW.commercial_id AND (c.oppose_le IS NOT NULL OR c.efface_le IS NOT NULL)) THEN
                        RAISE EXCEPTION 'commerciaux_collectes_valeurs : valeur vide, ou fiche opposée ou effacée (rien ne s''ajoute)';
                    END IF;
                    RETURN NEW;
                END IF;
                IF (to_jsonb(NEW) - 'revu_le') = (to_jsonb(OLD) - 'revu_le') AND NEW.revu_le >= OLD.revu_le THEN
                    RETURN NEW;
                END IF;
                IF NEW.valeur IS NULL AND (to_jsonb(NEW) - 'valeur') = (to_jsonb(OLD) - 'valeur')
                    AND EXISTS (SELECT 1 FROM commerciaux_collectes c WHERE c.id = OLD.commercial_id AND c.efface_le IS NOT NULL) THEN
                    RETURN NEW;
                END IF;
                RAISE EXCEPTION 'commerciaux_collectes_valeurs : ajout seulement (valeur vidée seulement par l''effacement décidé)';
            END $f$ LANGUAGE plpgsql SET search_path = pg_catalog, public, pg_temp
            SQL);
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION commerciaux_collectes_valeurs_suivre_fiche() RETURNS trigger AS $f$
            BEGIN
                INSERT INTO commerciaux_collectes_oppositions (workspace_id, nature, empreinte)
                SELECT v.workspace_id, 'telephone', encode(sha256(convert_to(v.valeur, 'UTF8')), 'hex')
                FROM commerciaux_collectes_valeurs v
                WHERE v.workspace_id = NEW.workspace_id AND v.commercial_id = NEW.id AND v.champ = 'telephone' AND v.valeur IS NOT NULL
                    AND NOT EXISTS (SELECT 1 FROM commerciaux_collectes c WHERE c.workspace_id = v.workspace_id AND c.telephone = v.valeur
                        AND c.id <> NEW.id AND c.fusionnee_dans IS DISTINCT FROM NEW.id AND c.oppose_le IS NULL AND c.efface_le IS NULL)
                ON CONFLICT DO NOTHING;
                IF NEW.efface_le IS NOT NULL THEN
                    UPDATE commerciaux_collectes_valeurs SET valeur = NULL WHERE workspace_id = NEW.workspace_id AND commercial_id = NEW.id AND valeur IS NOT NULL;
                END IF;
                RETURN NULL;
            END $f$ LANGUAGE plpgsql SET search_path = pg_catalog, public, pg_temp
            SQL);
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION commerciaux_collectes_propositions_garde() RETURNS trigger AS $f$
            BEGIN
                IF OLD.statut <> 'en_attente' THEN
                    RAISE EXCEPTION 'commerciaux_collectes_propositions : déjà décidée, une décision est définitive';
                END IF;
                IF (to_jsonb(NEW) - ARRAY['statut', 'reporte_le', 'retenu_id', 'decide_par', 'decide_le']) <> (to_jsonb(OLD) - ARRAY['statut', 'reporte_le', 'retenu_id', 'decide_par', 'decide_le']) THEN
                    RAISE EXCEPTION 'commerciaux_collectes_propositions : seule la décision peut être écrite';
                END IF;
                RETURN NEW;
            END $f$ LANGUAGE plpgsql SET search_path = pg_catalog, public, pg_temp
            SQL);

        $declencheurs = [
            'commerciaux_collectes_valeurs_garde_ligne' => 'BEFORE INSERT OR UPDATE ON commerciaux_collectes_valeurs FOR EACH ROW EXECUTE FUNCTION commerciaux_collectes_valeurs_garde()',
            'commerciaux_collectes_propositions_garde_ligne' => 'BEFORE UPDATE ON commerciaux_collectes_propositions FOR EACH ROW EXECUTE FUNCTION commerciaux_collectes_propositions_garde()',
            'commerciaux_collectes_valeurs_suivre' => 'AFTER UPDATE OF oppose_le, efface_le ON commerciaux_collectes FOR EACH ROW
                WHEN (OLD.oppose_le IS DISTINCT FROM NEW.oppose_le OR OLD.efface_le IS DISTINCT FROM NEW.efface_le) EXECUTE FUNCTION commerciaux_collectes_valeurs_suivre_fiche()',
        ];
        foreach ([self::VALEURS, self::PROPOSITIONS] as $t) {
            $declencheurs["{$t}_pas_de_suppression"] = "BEFORE DELETE ON {$t} FOR EACH ROW EXECUTE FUNCTION collecte_jamais_supprime()";
            $declencheurs["{$t}_pas_de_truncate"] = "BEFORE TRUNCATE ON {$t} FOR EACH STATEMENT EXECUTE FUNCTION collecte_jamais_supprime()";
        }
        foreach ($declencheurs as $nom => $definition) {
            $table = $nom === 'commerciaux_collectes_valeurs_suivre' ? 'commerciaux_collectes' : (str_starts_with($nom, self::VALEURS) ? self::VALEURS : self::PROPOSITIONS);
            DB::statement("DROP TRIGGER IF EXISTS {$nom} ON {$table}");
            DB::statement("CREATE TRIGGER {$nom} {$definition}");
        }

        foreach ([self::VALEURS, self::PROPOSITIONS] as $t) {
            DB::statement("ALTER TABLE {$t} ENABLE ROW LEVEL SECURITY");
            DB::statement("ALTER TABLE {$t} FORCE ROW LEVEL SECURITY");
            DB::statement("DROP POLICY IF EXISTS {$t}_workspace_isolation ON {$t}");
            DB::statement("CREATE POLICY {$t}_workspace_isolation ON {$t} FOR ALL
                USING (workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), ''))
                WITH CHECK (workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), ''))");
        }
        DB::statement("COMMENT ON TABLE commerciaux_collectes_valeurs IS 'Origine de chaque information vue d''un commercial (page, passage, saisie) : ajout seul, valeur vidée seulement par l''effacement décidé.'");
        DB::statement("COMMENT ON TABLE commerciaux_collectes_propositions IS 'Désaccords et doublons à décider par une personne : jamais appliqués seuls, décision définitive, jamais supprimés.'");

        $roleApplicatif = (string) config('database.connections.pgsql_app.username', 'axion_app');
        if ($roleApplicatif !== '' && DB::selectOne('SELECT 1 AS e FROM pg_roles WHERE rolname = ?', [$roleApplicatif]) !== null) {
            $role = '"' . str_replace('"', '""', $roleApplicatif) . '"';
            foreach ([self::VALEURS => 'valeur, revu_le', self::PROPOSITIONS => 'statut, reporte_le, retenu_id, decide_par, decide_le'] as $t => $colonnes) {
                DB::statement("REVOKE ALL ON public.{$t} FROM " . $role);
                DB::statement("GRANT SELECT, INSERT, UPDATE ({$colonnes}) ON public.{$t} TO " . $role);
                DB::statement("GRANT USAGE, SELECT ON SEQUENCE public.{$t}_id_seq TO " . $role);
            }
        }
    }

    /** Retour arrière INERTE : aucune origine ni décision n'est effacée. */
    public function down(): void
    {
        // Volontairement vide.
    }
};
