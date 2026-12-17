<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * V2-46 / V2-48 / V2-47 — canaux de contact d'un commercial collecté. ADDITIF SEULEMENT, rien n'est supprimé. `down()` inerte.
 *
 * - V2-46 : `email_empreinte` (sha256 de l'adresse normalisée, jamais l'adresse) et `canaux_disponibles` (tableau, DÉRIVÉ par déclencheur,
 *   jamais posé à la main) : `email` si une empreinte existe ; `appel` si un téléphone existe ; `sms` si ce téléphone est un mobile français
 *   (+336/+337) ou d'outre-mer (+262 69x/639, +590 690/691, +594 694, +596 696/697) — le SMS n'est que PRÉPARÉ, rien ne part. Un canal opposé est retiré de la liste ; une fiche opposée (`oppose_le`) ou effacée (`efface_le`) n'a AUCUN canal.
 * - V2-48 : `commerciaux_collectes_bases` — base légale (intérêt légitime B2B, consentement daté, contrat) PAR CANAL, en ajout seul :
 *   un changement de base ajoute une ligne, la plus récente fait foi, l'historique reste.
 * - V2-47 : `commerciaux_collectes_oppositions_canaux` — opposition PAR CANAL (email | sms | appel), en ajout seul, une par (commercial, canal).
 *   Une opposition ne supprime ni le commercial ni ses coordonnées : elle retire le canal de `canaux_disponibles`.
 * - ATTENTION : `canaux_disponibles` ne suffit JAMAIS à autoriser un envoi (liste dérivée au moment de l'écriture, elle peut être périmée) :
 *   tout envoi revérifie les oppositions au moment d'envoyer (voir docs/adr/ADR-V2-canaux-disponibles-et-verification-a-l-envoi.md).
 * - Effacement : la garde V2-01 est redéfinie ici (version la plus récente de #868) pour que l'effacement vide aussi `email_empreinte` et
 *   `canaux_disponibles` ('{}') ; l'empreinte d'e-mail entre au registre durable (nature « email ») AVANT d'être vidée.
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

        // Registre d'opposition durable (V2-01) : nature « email » (empreinte sha256 de l'adresse normalisée = email_empreinte), pour que
        // l'effacement puisse vider email_empreinte sans perdre l'opposition. Les fonctions à 4 paramètres s'ajoutent aux anciennes (gardées).
        DB::statement('ALTER TABLE commerciaux_collectes_oppositions DROP CONSTRAINT IF EXISTS commerciaux_collectes_oppositions_nature_check');
        DB::statement("ALTER TABLE commerciaux_collectes_oppositions ADD CONSTRAINT commerciaux_collectes_oppositions_nature_check CHECK (nature IN ('telephone', 'url', 'email'))");
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION commerciaux_collectes_inscrire_opposition(p_workspace UUID, p_telephone TEXT, p_url TEXT, p_email_empreinte TEXT) RETURNS void AS $f$
            BEGIN
                PERFORM commerciaux_collectes_inscrire_opposition(p_workspace, p_telephone, p_url);
                IF p_email_empreinte IS NOT NULL THEN
                    INSERT INTO commerciaux_collectes_oppositions (workspace_id, nature, empreinte) VALUES (p_workspace, 'email', p_email_empreinte) ON CONFLICT DO NOTHING;
                END IF;
            END $f$ LANGUAGE plpgsql SET search_path = pg_catalog, public, pg_temp
            SQL);
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION commerciaux_collectes_opposee(p_workspace UUID, p_telephone TEXT, p_url TEXT, p_email_empreinte TEXT) RETURNS boolean AS $f$
                SELECT commerciaux_collectes_opposee(p_workspace, p_telephone, p_url) OR (
                    p_email_empreinte IS NOT NULL AND EXISTS (
                        SELECT 1 FROM commerciaux_collectes_oppositions o WHERE o.workspace_id = p_workspace AND o.nature = 'email' AND o.empreinte = p_email_empreinte))
            $f$ LANGUAGE sql STABLE SET search_path = pg_catalog, public, pg_temp
            SQL);
        // Garde V2-01 REDÉFINIE à partir de sa version la plus récente (base V2-01, 2026_12_16_000200) ; la migration de la base n'est pas modifiée.
        // Seuls changements : l'effacement peut vider email_empreinte (et canaux_disponibles, dérivé), et l'e-mail entre au registre.
        // Resynchronisée sur la base : à chaque évolution de la garde de la base, reporter ici (le test GardeV2_01Resynchronisee le vérifie).
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION commerciaux_collectes_garde() RETURNS trigger AS $f$
            BEGIN
                IF TG_OP = 'TRUNCATE' THEN
                    RAISE EXCEPTION '% : TRUNCATE refusé (suppression par fusion de doublons seulement)', TG_TABLE_NAME;
                END IF;
                IF TG_OP = 'INSERT' THEN
                    IF NEW.efface_le IS NOT NULL THEN
                        RAISE EXCEPTION 'commerciaux_collectes : une fiche ne naît pas effacée';
                    END IF;
                    -- Refus (SQLSTATE CC001) si le téléphone ou l'url a déjà fait l'objet d'une opposition ou d'un effacement : pas de recollecte.
                    IF commerciaux_collectes_opposee(NEW.workspace_id, NEW.telephone, NEW.url, NEW.email_empreinte) THEN
                        RAISE EXCEPTION 'commerciaux_collectes : fiche refusée, téléphone ou url déjà opposé ou effacé' USING ERRCODE = 'CC001';
                    END IF;
                    IF NEW.oppose_le IS NOT NULL THEN
                        PERFORM commerciaux_collectes_inscrire_opposition(NEW.workspace_id, NEW.telephone, NEW.url, NEW.email_empreinte);
                    END IF;
                    RETURN NEW;
                END IF;
                IF TG_OP = 'UPDATE' THEN
                    IF NEW.first_info_at IS DISTINCT FROM OLD.first_info_at OR NEW.workspace_id IS DISTINCT FROM OLD.workspace_id THEN
                        RAISE EXCEPTION 'commerciaux_collectes : first_info_at et workspace_id sont figés';
                    END IF;
                    IF (OLD.oppose_le IS NOT NULL AND NEW.oppose_le IS DISTINCT FROM OLD.oppose_le)
                        OR (OLD.efface_le IS NOT NULL AND NEW.efface_le IS DISTINCT FROM OLD.efface_le) THEN
                        RAISE EXCEPTION 'commerciaux_collectes : oppose_le et efface_le ne se retirent ni ne se modifient';
                    END IF;
                    -- Fusion : une fiche opposée ne se rattache qu'à une survivante elle aussi opposée (sinon l'opposition se perdrait).
                    IF NEW.fusionnee_dans IS NOT NULL AND NEW.fusionnee_dans IS DISTINCT FROM OLD.fusionnee_dans AND NEW.oppose_le IS NOT NULL
                        AND NOT EXISTS (SELECT 1 FROM commerciaux_collectes c WHERE c.id = NEW.fusionnee_dans AND c.workspace_id = NEW.workspace_id AND c.oppose_le IS NOT NULL) THEN
                        RAISE EXCEPTION 'commerciaux_collectes : une fiche opposée ne peut être fusionnée que dans une survivante opposée';
                    END IF;
                    -- Opposition durable : l'empreinte est inscrite AVANT tout effacement (valeurs d'origine).
                    -- Un effacement (efface_le) inscrit lui aussi les empreintes, même sans opposition préalable : pas de recollecte.
                    IF OLD.efface_le IS NULL AND (NEW.oppose_le IS NOT NULL OR NEW.efface_le IS NOT NULL) THEN
                        PERFORM commerciaux_collectes_inscrire_opposition(OLD.workspace_id, OLD.telephone, OLD.url, OLD.email_empreinte);
                    END IF;
                    -- Les urls des sources entrent aussi au registre (valeurs d'origine) dès l'opposition ou l'effacement.
                    IF OLD.efface_le IS NULL AND (NEW.oppose_le IS NOT NULL OR NEW.efface_le IS NOT NULL) THEN
                        INSERT INTO commerciaux_collectes_oppositions (workspace_id, nature, empreinte)
                        SELECT OLD.workspace_id, 'url', encode(sha256(convert_to(s.url, 'UTF8')), 'hex')
                        FROM commerciaux_collectes_sources s WHERE s.commercial_id = OLD.id AND s.workspace_id = OLD.workspace_id
                        ON CONFLICT DO NOTHING;
                    END IF;
                    -- Les anciens téléphones remplacés (historique) entrent aussi au registre avant tout effacement.
                    IF OLD.efface_le IS NULL AND (NEW.oppose_le IS NOT NULL OR NEW.efface_le IS NOT NULL) THEN
                        INSERT INTO commerciaux_collectes_oppositions (workspace_id, nature, empreinte)
                        SELECT OLD.workspace_id, 'telephone', encode(sha256(convert_to(h.valeur, 'UTF8')), 'hex')
                        FROM commerciaux_collectes_historique h
                        WHERE h.commercial_id = OLD.id AND h.workspace_id = OLD.workspace_id AND h.champ = 'telephone' AND h.valeur IS NOT NULL
                        ON CONFLICT DO NOTHING;
                    END IF;
                    -- Effacement décidé : l'historique de la fiche perd ses valeurs (les lignes restent, valeur NULL).
                    IF OLD.efface_le IS NULL AND NEW.efface_le IS NOT NULL THEN
                        PERFORM set_config('commerciaux.historique_autorise', OLD.id::text, true);
                        UPDATE commerciaux_collectes_historique SET valeur = NULL WHERE commercial_id = OLD.id AND workspace_id = OLD.workspace_id AND valeur IS NOT NULL;
                        PERFORM set_config('commerciaux.historique_autorise', '', true);
                    END IF;
                    -- L'url ne change jamais, sauf par la valeur d'effacement (fiche effacée).
                    IF NEW.url IS DISTINCT FROM OLD.url AND (NEW.efface_le IS NULL OR NEW.url <> 'https://efface.invalid/' || OLD.id) THEN
                        RAISE EXCEPTION 'commerciaux_collectes : url remplaçable seulement par la valeur d''effacement, fiche effacée';
                    END IF;
                    IF NEW.efface_le IS NOT NULL THEN
                        -- Effacement : ces colonnes ne peuvent que passer à NULL.
                        IF NEW.email_empreinte IS DISTINCT FROM OLD.email_empreinte AND NEW.email_empreinte IS NOT NULL THEN
                            RAISE EXCEPTION 'commerciaux_collectes : fiche effacée, email_empreinte ne peut que passer à NULL';
                        END IF;
                        IF (NEW.nom IS DISTINCT FROM OLD.nom AND NEW.nom IS NOT NULL)
                            OR (NEW.telephone IS DISTINCT FROM OLD.telephone AND NEW.telephone IS NOT NULL)
                            OR (NEW.code_postal IS DISTINCT FROM OLD.code_postal AND NEW.code_postal IS NOT NULL)
                            OR (NEW.region IS DISTINCT FROM OLD.region AND NEW.region IS NOT NULL)
                            OR (NEW.region_methode IS DISTINCT FROM OLD.region_methode AND NEW.region_methode IS NOT NULL)
                            OR (NEW.empreinte_page IS DISTINCT FROM OLD.empreinte_page AND NEW.empreinte_page IS NOT NULL) THEN
                            RAISE EXCEPTION 'commerciaux_collectes : ces colonnes ne peuvent que passer à NULL (effacement)';
                        END IF;
                    ELSIF OLD.oppose_le IS NOT NULL OR NEW.oppose_le IS NOT NULL THEN
                        -- Fiche opposée (non effacée) : données figées.
                        IF NEW.nom IS DISTINCT FROM OLD.nom OR NEW.telephone IS DISTINCT FROM OLD.telephone OR NEW.code_postal IS DISTINCT FROM OLD.code_postal
                            OR NEW.departement IS DISTINCT FROM OLD.departement OR NEW.region IS DISTINCT FROM OLD.region OR NEW.region_methode IS DISTINCT FROM OLD.region_methode
                            OR NEW.empreinte_page IS DISTINCT FROM OLD.empreinte_page THEN
                            RAISE EXCEPTION 'commerciaux_collectes : fiche opposée, données figées (effacement refusé tant que efface_le n''est pas posé)';
                        END IF;
                    ELSE
                        -- Mise à jour normale : une donnée connue ne repasse jamais à NULL (seul l'effacement décidé vide).
                        IF (OLD.nom IS NOT NULL AND NEW.nom IS NULL) OR (OLD.telephone IS NOT NULL AND NEW.telephone IS NULL)
                            OR (OLD.code_postal IS NOT NULL AND NEW.code_postal IS NULL) OR (OLD.departement IS NOT NULL AND NEW.departement IS NULL)
                            OR (OLD.region IS NOT NULL AND NEW.region IS NULL) OR (OLD.region_methode IS NOT NULL AND NEW.region_methode IS NULL)
                            OR (OLD.empreinte_page IS NOT NULL AND NEW.empreinte_page IS NULL) THEN
                            RAISE EXCEPTION 'commerciaux_collectes : une valeur connue ne repasse pas à NULL hors effacement décidé (efface_le)';
                        END IF;
                        IF NEW.telephone IS DISTINCT FROM OLD.telephone AND NEW.telephone IS NOT NULL
                            AND commerciaux_collectes_opposee(NEW.workspace_id, NEW.telephone, NULL) THEN
                            RAISE EXCEPTION 'commerciaux_collectes : téléphone déjà opposé ou effacé' USING ERRCODE = 'CC001';
                        END IF;
                        -- Les valeurs remplacées sont gardées.
                        IF OLD.telephone IS NOT NULL AND NEW.telephone IS DISTINCT FROM OLD.telephone THEN
                            INSERT INTO commerciaux_collectes_historique (workspace_id, commercial_id, champ, valeur) VALUES (OLD.workspace_id, OLD.id, 'telephone', OLD.telephone);
                        END IF;
                        IF OLD.nom IS NOT NULL AND NEW.nom IS DISTINCT FROM OLD.nom THEN
                            INSERT INTO commerciaux_collectes_historique (workspace_id, commercial_id, champ, valeur) VALUES (OLD.workspace_id, OLD.id, 'nom', OLD.nom);
                        END IF;
                        IF OLD.code_postal IS NOT NULL AND NEW.code_postal IS DISTINCT FROM OLD.code_postal THEN
                            INSERT INTO commerciaux_collectes_historique (workspace_id, commercial_id, champ, valeur) VALUES (OLD.workspace_id, OLD.id, 'code_postal', OLD.code_postal);
                        END IF;
                        IF OLD.departement IS NOT NULL AND NEW.departement IS DISTINCT FROM OLD.departement THEN
                            INSERT INTO commerciaux_collectes_historique (workspace_id, commercial_id, champ, valeur) VALUES (OLD.workspace_id, OLD.id, 'departement', OLD.departement);
                        END IF;
                        IF OLD.region IS NOT NULL AND NEW.region IS DISTINCT FROM OLD.region THEN
                            INSERT INTO commerciaux_collectes_historique (workspace_id, commercial_id, champ, valeur) VALUES (OLD.workspace_id, OLD.id, 'region', OLD.region);
                        END IF;
                    END IF;
                    IF NEW.efface_le IS NOT NULL AND (to_jsonb(NEW) - ARRAY['nom','telephone','code_postal','region','region_methode','empreinte_page','url','efface_le','email_empreinte','canaux_disponibles'])
                        IS DISTINCT FROM (to_jsonb(OLD) - ARRAY['nom','telephone','code_postal','region','region_methode','empreinte_page','url','efface_le','email_empreinte','canaux_disponibles']) THEN
                        RAISE EXCEPTION 'commerciaux_collectes : fiche effacée, aucune autre colonne ne peut changer';
                    END IF;
                    RETURN NEW;
                END IF;
                IF OLD.fusionnee_dans IS NULL OR NOT EXISTS (
                    SELECT 1 FROM commerciaux_collectes c WHERE c.id = OLD.fusionnee_dans AND c.workspace_id = OLD.workspace_id
                ) THEN
                    RAISE EXCEPTION 'commerciaux_collectes : suppression refusée hors fusion de doublons (fusionnee_dans vide ou survivante absente)';
                END IF;
                IF OLD.oppose_le IS NOT NULL AND NOT EXISTS (
                    SELECT 1 FROM commerciaux_collectes c WHERE c.id = OLD.fusionnee_dans AND c.workspace_id = OLD.workspace_id AND c.oppose_le IS NOT NULL
                ) THEN
                    RAISE EXCEPTION 'commerciaux_collectes : une fiche opposée ne se supprime que si la survivante est opposée';
                END IF;
                -- Le doublon ne se supprime que s'il ne porte aucune donnée absente de la survivante : sinon il reste en base, marqué fusionné.
                IF OLD.telephone IS NOT NULL OR EXISTS (
                    SELECT 1 FROM commerciaux_collectes c WHERE c.id = OLD.fusionnee_dans AND c.workspace_id = OLD.workspace_id AND (
                        (OLD.nom IS NOT NULL AND c.nom IS DISTINCT FROM OLD.nom)
                        OR (OLD.code_postal IS NOT NULL AND c.code_postal IS DISTINCT FROM OLD.code_postal)
                        OR (OLD.region IS NOT NULL AND c.region IS DISTINCT FROM OLD.region)
                        OR (OLD.departement IS NOT NULL AND c.departement IS DISTINCT FROM OLD.departement)
                        OR (OLD.region_methode IS NOT NULL AND c.region_methode IS DISTINCT FROM OLD.region_methode))
                ) THEN
                    RAISE EXCEPTION 'commerciaux_collectes : suppression refusée, le doublon porte un téléphone ou un nom, code postal, département, région ou méthode de région différent de la survivante (il reste, marqué fusionné)';
                END IF;
                IF NOT EXISTS (
                    SELECT 1 FROM commerciaux_collectes_sources t WHERE t.commercial_id = OLD.fusionnee_dans AND t.site_id = OLD.site_id AND t.url = OLD.url
                ) OR EXISTS (
                    SELECT 1 FROM commerciaux_collectes_sources s WHERE s.commercial_id = OLD.id AND NOT EXISTS (
                        SELECT 1 FROM commerciaux_collectes_sources t WHERE t.commercial_id = OLD.fusionnee_dans AND t.site_id = s.site_id AND t.url = s.url)
                ) THEN
                    RAISE EXCEPTION 'commerciaux_collectes : fusion incomplète, recopier la page et les sources du doublon sur la survivante avant de le supprimer';
                END IF;
                -- Survivante opposée ou effacée : les anciens téléphones de l'historique du doublon entrent au registre avant le rattachement (la valeur peut être vidée ensuite).
                IF EXISTS (SELECT 1 FROM commerciaux_collectes c WHERE c.id = OLD.fusionnee_dans AND c.workspace_id = OLD.workspace_id AND (c.oppose_le IS NOT NULL OR c.efface_le IS NOT NULL)) THEN
                    INSERT INTO commerciaux_collectes_oppositions (workspace_id, nature, empreinte)
                    SELECT OLD.workspace_id, 'telephone', encode(sha256(convert_to(h.valeur, 'UTF8')), 'hex')
                    FROM commerciaux_collectes_historique h
                    WHERE h.commercial_id = OLD.id AND h.workspace_id = OLD.workspace_id AND h.champ = 'telephone' AND h.valeur IS NOT NULL
                    ON CONFLICT DO NOTHING;
                END IF;
                -- L'historique du doublon passe à la survivante (vidé si elle est effacée).
                PERFORM set_config('commerciaux.historique_autorise', OLD.id::text, true);
                UPDATE commerciaux_collectes_historique h SET commercial_id = OLD.fusionnee_dans,
                    valeur = CASE WHEN EXISTS (SELECT 1 FROM commerciaux_collectes c WHERE c.id = OLD.fusionnee_dans AND c.workspace_id = OLD.workspace_id AND c.efface_le IS NOT NULL) THEN NULL ELSE h.valeur END
                WHERE h.commercial_id = OLD.id AND h.workspace_id = OLD.workspace_id;
                PERFORM set_config('commerciaux.historique_autorise', '', true);
                RETURN OLD;
            END $f$ LANGUAGE plpgsql SET search_path = pg_catalog, public, pg_temp
            SQL);

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION commerciaux_collectes_calcule_canaux() RETURNS trigger AS $f$
            DECLARE liste TEXT[] := '{}';
            BEGIN
                -- Fiche opposée (oppose_le) ou effacée (efface_le) : aucun canal, jamais contactable.
                -- La garde (redéfinie plus haut) laisse l'effacement vider email_empreinte et canaux_disponibles.
                IF NEW.oppose_le IS NOT NULL OR NEW.efface_le IS NOT NULL THEN
                    NEW.canaux_disponibles := '{}';
                    RETURN NEW;
                END IF;
                IF NEW.email_empreinte IS NOT NULL THEN liste := array_append(liste, 'email'); END IF;
                IF NEW.telephone IS NOT NULL THEN
                    liste := array_append(liste, 'appel');
                    -- SMS : mobiles de métropole (+336/+337) ET d'outre-mer (+262 69x et 639, +590 690/691, +594 694, +596 696/697).
                    IF NEW.telephone ~ '^\+(33[67]|262(69[0-9]|639)|590(690|691)|594694|596(696|697))' THEN liste := array_append(liste, 'sms'); END IF;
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
        // ⚠️ La RLS est FORCÉE : sans espace de travail posé, un UPDATE ne voit AUCUNE ligne (0 ligne, sans erreur). On rejoue donc le
        // rattrapage espace par espace (`set_config(..., true)` local à la transaction). `WorkspaceContext::runWithoutScope` ne lève pas la RLS.
        foreach (DB::table('workspaces')->pluck('id') as $espace) {
            DB::transaction(function () use ($espace): void {
                DB::select("SELECT set_config('app.current_workspace_id', ?, true)", [(string) $espace]);
                DB::statement('UPDATE commerciaux_collectes SET modifie_le = modifie_le WHERE efface_le IS NULL');
            });
        }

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
