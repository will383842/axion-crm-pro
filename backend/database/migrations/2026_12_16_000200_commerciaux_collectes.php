<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * V2-01 — tables `commerciaux_collectes` (un commercial vu sur un site de collecte) et `commerciaux_collectes_sources`
 * (les pages où il a été vu). MIGRATION SEULE : rien ne les lit ni ne les écrit encore. ADDITIF SEULEMENT. `down()` inerte.
 *
 * - Espace de travail, RLS activée ET forcée, policy sur `app.current_workspace_id` (même modèle que V1-35 `collecte_sites`).
 * - Unicités : (site_id, url) — une page de site = un commercial ; (workspace_id, telephone) — un numéro par espace.
 * - Localisation : code postal, département, région ET la méthode qui a donné la région (`region_methode`, renseignée si et seulement si la région l'est).
 * - Collecte : moteur (`http` | `navigateur`, comme les recettes), clic utilisé, empreinte de la page (sha256), `absente_depuis` (page disparue),
 *   `first_info_at` (première information reçue, figée par déclencheur).
 * - Aucune suppression SAUF la fusion de doublons, gardée en base : une ligne ne se supprime que si `fusionnee_dans` pointe vers une ligne
 *   restante ET que la survivante porte déjà une source pour la page du doublon et pour chacune de ses sources (rien ne se perd).
 *   TRUNCATE refusé. Les sources ne se suppriment qu'en cascade de cette fusion ; UPDATE des sources refusé (ajout seul).
 * - Opposition (`oppose_le`) : la fiche est mise à l'écart, ses données sont GARDÉES ; aucun effacement automatique, l'opposition ne se retire pas.
 *   Effacement (`efface_le`) : décision HUMAINE que le schéma rend seulement possible. Une fois posé, les gardes laissent mettre à NULL
 *   nom, telephone, code_postal, region, region_methode, empreinte_page et remplacer `url` (fiche et sources) par 'https://efface.invalid/' || id ; rien d'autre.
 * - Opposition durable : registre d'empreintes sha256 (téléphone, url), ajout seul, alimenté par la garde dès qu'une fiche est opposée OU effacée
 *   (donc avant tout effacement, avec ou sans opposition préalable). L'INSERT d'une fiche dont le téléphone ou l'url y figure est REFUSÉ
 *   (SQLSTATE CC001, via `commerciaux_collectes_opposee()`) : l'ingestion devra attraper ce code et ignorer la page, sans réessai.
 * - Fusion d'une fiche opposée : `fusionnee_dans` ne se pose et la ligne ne se supprime que si la survivante est opposée.
 * - Mise à jour normale : nom, telephone, code_postal, departement, region, empreinte_page ne repassent jamais de non NULL à NULL. Les anciens téléphone, nom, code postal, département et région remplacés vont à
 *   `commerciaux_collectes_historique` (ajout seul, RLS forcée) ; seul l'effacement décidé vide leur `valeur` (UPDATE gardé), la fusion les rattache à la survivante.
 * - Fusion : le doublon ne se supprime pas s'il a un téléphone, ou un nom / code postal / département / région / méthode de région non NULL différent de la survivante (il reste, marqué fusionné).
 *   Fusion dans une survivante opposée ou effacée : les anciens téléphones de l'historique rattaché entrent au registre.
 * - Sources : INSERT refusé si la fiche est effacée ; si elle est opposée, l'url de la source entre au registre ; sinon, url déjà au registre refusée (CC001).
 * - Données fictives seulement dans le dépôt public (`exemple.test`, numéros fictifs).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS commerciaux_collectes (
                id              UUID        PRIMARY KEY,
                workspace_id    UUID        NOT NULL REFERENCES workspaces(id),
                site_id         UUID        NOT NULL,
                url             TEXT        NOT NULL CHECK (url ~ '^https?://[^[:space:]]+$' AND length(url) <= 2048),
                nom             TEXT        NULL CHECK (nom IS NULL OR length(nom) <= 200),
                telephone       TEXT        NULL CHECK (telephone IS NULL OR telephone ~ '^\+[1-9][0-9]{6,14}$'),
                code_postal     TEXT        NULL CHECK (code_postal IS NULL OR code_postal ~ '^[0-9]{5}$'),
                departement     TEXT        NULL CHECK (departement IS NULL OR departement ~ '^(0[1-9]|1[0-9]|2[1-9]|[3-8][0-9]|9[0-5]|2A|2B|97[1-6])$'),
                region          TEXT        NULL CHECK (region IS NULL OR length(region) BETWEEN 1 AND 100),
                region_methode  TEXT        NULL CHECK (region_methode IS NULL OR region_methode IN ('code_postal','departement','page','manuelle')),
                moteur          TEXT        NOT NULL CHECK (moteur IN ('http','navigateur')),
                clic_utilise    BOOLEAN     NOT NULL DEFAULT false,
                empreinte_page  CHAR(64)    NULL CHECK (empreinte_page IS NULL OR empreinte_page ~ '^[0-9a-f]{64}$'),
                absente_depuis  TIMESTAMPTZ NULL,
                first_info_at   TIMESTAMPTZ NOT NULL DEFAULT now(),
                fusionnee_dans  UUID        NULL,
                oppose_le       TIMESTAMPTZ NULL,
                efface_le       TIMESTAMPTZ NULL,
                cree_le         TIMESTAMPTZ NOT NULL DEFAULT now(),
                modifie_le      TIMESTAMPTZ NOT NULL DEFAULT now(),
                CONSTRAINT commerciaux_collectes_site_url UNIQUE (site_id, url),
                CONSTRAINT commerciaux_collectes_espace_telephone UNIQUE (workspace_id, telephone),
                CONSTRAINT commerciaux_collectes_espace_id UNIQUE (workspace_id, id),
                CONSTRAINT commerciaux_collectes_site_fk FOREIGN KEY (workspace_id, site_id) REFERENCES collecte_sites (workspace_id, id),
                CONSTRAINT commerciaux_collectes_region_methode CHECK ((region IS NULL) = (region_methode IS NULL)),
                CONSTRAINT commerciaux_collectes_pas_soi_meme CHECK (fusionnee_dans IS NULL OR fusionnee_dans <> id),
                CONSTRAINT commerciaux_collectes_fusion_fk FOREIGN KEY (workspace_id, fusionnee_dans) REFERENCES commerciaux_collectes (workspace_id, id)
            )
            SQL);

        DB::statement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS commerciaux_collectes_sources (
                id            UUID        PRIMARY KEY,
                workspace_id  UUID        NOT NULL REFERENCES workspaces(id),
                commercial_id UUID        NOT NULL,
                site_id       UUID        NOT NULL,
                url           TEXT        NOT NULL CHECK (url ~ '^https?://[^[:space:]]+$' AND length(url) <= 2048),
                passage_id    UUID        NULL,
                vu_le         TIMESTAMPTZ NOT NULL DEFAULT now(),
                CONSTRAINT commerciaux_collectes_sources_unique UNIQUE (commercial_id, site_id, url),
                CONSTRAINT commerciaux_collectes_sources_commercial_fk FOREIGN KEY (workspace_id, commercial_id) REFERENCES commerciaux_collectes (workspace_id, id) ON DELETE CASCADE,
                CONSTRAINT commerciaux_collectes_sources_site_fk FOREIGN KEY (workspace_id, site_id) REFERENCES collecte_sites (workspace_id, id),
                CONSTRAINT commerciaux_collectes_sources_passage_fk FOREIGN KEY (workspace_id, passage_id) REFERENCES collecte_passages (workspace_id, id)
            )
            SQL);
        DB::statement('CREATE INDEX IF NOT EXISTS commerciaux_collectes_fusionnee_dans ON commerciaux_collectes (workspace_id, fusionnee_dans) WHERE fusionnee_dans IS NOT NULL');
        DB::statement('CREATE INDEX IF NOT EXISTS commerciaux_collectes_sources_par_page ON commerciaux_collectes_sources (workspace_id, site_id, url)');

        DB::statement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS commerciaux_collectes_oppositions (
                id           BIGSERIAL   PRIMARY KEY,
                workspace_id UUID        NOT NULL, -- pas de clé étrangère : l'historique survit à tout
                nature       TEXT        NOT NULL CHECK (nature IN ('telephone', 'url')),
                empreinte    CHAR(64)    NOT NULL CHECK (empreinte ~ '^[0-9a-f]{64}$'),
                cree_le      TIMESTAMPTZ NOT NULL DEFAULT now(),
                CONSTRAINT commerciaux_collectes_oppositions_une_par_valeur UNIQUE (workspace_id, nature, empreinte)
            )
            SQL);
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION commerciaux_collectes_oppositions_garde() RETURNS trigger AS $f$
            BEGIN
                RAISE EXCEPTION 'commerciaux_collectes_oppositions : ajout seulement (UPDATE/DELETE/TRUNCATE refusés)';
            END $f$ LANGUAGE plpgsql SET search_path = pg_catalog, public, pg_temp
            SQL);
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION commerciaux_collectes_inscrire_opposition(p_workspace UUID, p_telephone TEXT, p_url TEXT) RETURNS void AS $f$
            BEGIN
                IF p_telephone IS NOT NULL THEN
                    INSERT INTO commerciaux_collectes_oppositions (workspace_id, nature, empreinte)
                    VALUES (p_workspace, 'telephone', encode(sha256(convert_to(p_telephone, 'UTF8')), 'hex')) ON CONFLICT DO NOTHING;
                END IF;
                IF p_url IS NOT NULL THEN
                    INSERT INTO commerciaux_collectes_oppositions (workspace_id, nature, empreinte)
                    VALUES (p_workspace, 'url', encode(sha256(convert_to(p_url, 'UTF8')), 'hex')) ON CONFLICT DO NOTHING;
                END IF;
            END $f$ LANGUAGE plpgsql SET search_path = pg_catalog, public, pg_temp
            SQL);
        // À appeler avant d'insérer un commercial : vrai si ce téléphone ou cette url a déjà fait l'objet d'une opposition dans l'espace.
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION commerciaux_collectes_opposee(p_workspace UUID, p_telephone TEXT, p_url TEXT) RETURNS boolean AS $f$
                SELECT EXISTS (
                    SELECT 1 FROM commerciaux_collectes_oppositions o
                    WHERE o.workspace_id = p_workspace AND (
                        (p_telephone IS NOT NULL AND o.nature = 'telephone' AND o.empreinte = encode(sha256(convert_to(p_telephone, 'UTF8')), 'hex'))
                        OR (p_url IS NOT NULL AND o.nature = 'url' AND o.empreinte = encode(sha256(convert_to(p_url, 'UTF8')), 'hex')))
                )
            $f$ LANGUAGE sql STABLE SET search_path = pg_catalog, public, pg_temp
            SQL);

        // Historique des anciennes valeurs (téléphone, nom, code postal, département, région) remplacées par une mise à jour normale : ajout seul, sans clé étrangère (il survit à la fusion).
        // Seul l'effacement explicite (efface_le) vide `valeur`, et la fusion de doublons rattache les lignes à la survivante : ni DELETE ni TRUNCATE.
        DB::statement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS commerciaux_collectes_historique (
                id            BIGSERIAL   PRIMARY KEY,
                workspace_id  UUID        NOT NULL,
                commercial_id UUID        NOT NULL,
                champ         TEXT        NOT NULL CHECK (champ IN ('telephone', 'nom', 'code_postal', 'departement', 'region')),
                valeur        TEXT        NULL, -- NULL seulement après effacement décidé
                remplace_le   TIMESTAMPTZ NOT NULL DEFAULT now()
            )
            SQL);
        DB::statement('CREATE INDEX IF NOT EXISTS commerciaux_collectes_historique_par_fiche ON commerciaux_collectes_historique (workspace_id, commercial_id)');
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION commerciaux_collectes_historique_garde() RETURNS trigger AS $f$
            BEGIN
                -- Exception : UPDATE lancé par la garde de commerciaux_collectes (effacement décidé : valeur NULL ; fusion : rattachement à la survivante).
                IF TG_OP = 'UPDATE' AND pg_trigger_depth() > 1
                    AND OLD.commercial_id::text = COALESCE(current_setting('commerciaux.historique_autorise', true), '')
                    AND (to_jsonb(NEW) - ARRAY['valeur', 'commercial_id']) = (to_jsonb(OLD) - ARRAY['valeur', 'commercial_id'])
                    AND (NEW.valeur IS NULL OR NEW.valeur = OLD.valeur) THEN
                    RETURN NEW;
                END IF;
                RAISE EXCEPTION 'commerciaux_collectes_historique : ajout seulement (UPDATE/DELETE/TRUNCATE refusés hors effacement décidé ou fusion)';
            END $f$ LANGUAGE plpgsql SET search_path = pg_catalog, public, pg_temp
            SQL);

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
                    IF commerciaux_collectes_opposee(NEW.workspace_id, NEW.telephone, NEW.url) THEN
                        RAISE EXCEPTION 'commerciaux_collectes : fiche refusée, téléphone ou url déjà opposé ou effacé' USING ERRCODE = 'CC001';
                    END IF;
                    IF NEW.oppose_le IS NOT NULL THEN
                        PERFORM commerciaux_collectes_inscrire_opposition(NEW.workspace_id, NEW.telephone, NEW.url);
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
                        PERFORM commerciaux_collectes_inscrire_opposition(OLD.workspace_id, OLD.telephone, OLD.url);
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
                    IF NEW.efface_le IS NOT NULL AND (to_jsonb(NEW) - ARRAY['nom','telephone','code_postal','region','region_methode','empreinte_page','url','efface_le'])
                        IS DISTINCT FROM (to_jsonb(OLD) - ARRAY['nom','telephone','code_postal','region','region_methode','empreinte_page','url','efface_le']) THEN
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
            CREATE OR REPLACE FUNCTION commerciaux_collectes_sources_garde() RETURNS trigger AS $f$
            BEGIN
                IF TG_OP = 'INSERT' THEN
                    -- Une fiche effacée ne reçoit plus de page ; une fiche opposée garde la page, dont l'url entre au registre (pas de recollecte).
                    IF EXISTS (SELECT 1 FROM commerciaux_collectes c WHERE c.id = NEW.commercial_id AND c.workspace_id = NEW.workspace_id AND c.efface_le IS NOT NULL) THEN
                        RAISE EXCEPTION 'commerciaux_collectes_sources : fiche effacée, aucune source ne s''ajoute';
                    END IF;
                    IF EXISTS (SELECT 1 FROM commerciaux_collectes c WHERE c.id = NEW.commercial_id AND c.workspace_id = NEW.workspace_id AND c.oppose_le IS NOT NULL) THEN
                        PERFORM commerciaux_collectes_inscrire_opposition(NEW.workspace_id, NULL, NEW.url);
                    ELSIF commerciaux_collectes_opposee(NEW.workspace_id, NULL, NEW.url) THEN
                        -- Fiche non opposée : une page déjà au registre ne s'ajoute pas (pas de recollecte), SQLSTATE CC001 comme pour la fiche.
                        RAISE EXCEPTION 'commerciaux_collectes_sources : url déjà opposée ou effacée' USING ERRCODE = 'CC001';
                    END IF;
                    RETURN NEW;
                END IF;
                IF TG_OP = 'UPDATE' AND NEW.url = 'https://efface.invalid/' || OLD.id
                    AND (to_jsonb(NEW) - 'url') = (to_jsonb(OLD) - 'url')
                    AND EXISTS (SELECT 1 FROM commerciaux_collectes c WHERE c.id = OLD.commercial_id AND c.workspace_id = OLD.workspace_id AND c.efface_le IS NOT NULL) THEN
                    -- Effacement décidé sur la fiche : seule l'url de la source est remplacée (l'empreinte d'opposition est gardée avant).
                    PERFORM commerciaux_collectes_inscrire_opposition(OLD.workspace_id, NULL, OLD.url);
                    RETURN NEW;
                END IF;
                IF TG_OP = 'DELETE' AND NOT EXISTS (
                    SELECT 1 FROM commerciaux_collectes c WHERE c.id = OLD.commercial_id AND c.workspace_id = OLD.workspace_id
                ) THEN
                    RETURN OLD; -- vraie cascade : la ligne mère n'existe plus (fusion d'un doublon)
                END IF;
                RAISE EXCEPTION '% : ajout seul (UPDATE/DELETE/TRUNCATE refusés hors fusion de doublons ou effacement décidé)', TG_TABLE_NAME;
            END $f$ LANGUAGE plpgsql SET search_path = pg_catalog, public, pg_temp
            SQL);
        $declencheurs = [
            'commerciaux_collectes_garde_ligne' => ['commerciaux_collectes', 'BEFORE INSERT OR UPDATE OR DELETE', 'ROW', 'commerciaux_collectes_garde'],
            'commerciaux_collectes_pas_de_truncate' => ['commerciaux_collectes', 'BEFORE TRUNCATE', 'STATEMENT', 'commerciaux_collectes_garde'],
            'commerciaux_collectes_sources_garde_ligne' => ['commerciaux_collectes_sources', 'BEFORE INSERT OR UPDATE OR DELETE', 'ROW', 'commerciaux_collectes_sources_garde'],
            'commerciaux_collectes_sources_pas_de_truncate' => ['commerciaux_collectes_sources', 'BEFORE TRUNCATE', 'STATEMENT', 'commerciaux_collectes_sources_garde'],
            'commerciaux_collectes_historique_garde_ligne' => ['commerciaux_collectes_historique', 'BEFORE UPDATE OR DELETE', 'ROW', 'commerciaux_collectes_historique_garde'],
            'commerciaux_collectes_historique_pas_de_truncate' => ['commerciaux_collectes_historique', 'BEFORE TRUNCATE', 'STATEMENT', 'commerciaux_collectes_historique_garde'],
            'commerciaux_collectes_oppositions_garde_ligne' => ['commerciaux_collectes_oppositions', 'BEFORE UPDATE OR DELETE', 'ROW', 'commerciaux_collectes_oppositions_garde'],
            'commerciaux_collectes_oppositions_pas_de_truncate' => ['commerciaux_collectes_oppositions', 'BEFORE TRUNCATE', 'STATEMENT', 'commerciaux_collectes_oppositions_garde'],
        ];
        foreach ($declencheurs as $nom => [$table, $quand, $pour, $fonction]) {
            DB::statement("DROP TRIGGER IF EXISTS {$nom} ON {$table}");
            DB::statement("CREATE TRIGGER {$nom} {$quand} ON {$table} FOR EACH {$pour} EXECUTE FUNCTION {$fonction}()");
        }

        foreach (['commerciaux_collectes', 'commerciaux_collectes_sources', 'commerciaux_collectes_oppositions', 'commerciaux_collectes_historique'] as $t) {
            DB::statement("ALTER TABLE {$t} ENABLE ROW LEVEL SECURITY");
            DB::statement("ALTER TABLE {$t} FORCE ROW LEVEL SECURITY");
            DB::statement("DROP POLICY IF EXISTS {$t}_workspace_isolation ON {$t}");
            DB::statement("CREATE POLICY {$t}_workspace_isolation ON {$t} FOR ALL
                USING (workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), ''))
                WITH CHECK (workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), ''))");
        }
        DB::statement("COMMENT ON TABLE commerciaux_collectes IS 'Commerciaux collectés sur les sites ; suppression seulement par fusion de doublons (garde en base).'");
        DB::statement("COMMENT ON TABLE commerciaux_collectes_oppositions IS 'Registre d''empreintes sha256 (téléphone, url) des commerciaux opposés, ajout seul, jamais effacé.'");
        DB::statement("COMMENT ON TABLE commerciaux_collectes_historique IS 'Anciennes valeurs (téléphone, nom) remplacées par une mise à jour normale ; ajout seul, valeur vidée seulement par l''effacement décidé.'");
        DB::statement("COMMENT ON TABLE commerciaux_collectes_sources IS 'Pages où un commercial a été vu, ajout seul (suppression seulement en cascade d''une fusion).'");

        $roleApplicatif = (string) config('database.connections.pgsql_app.username', 'axion_app');
        if ($roleApplicatif !== '' && DB::selectOne('SELECT 1 AS e FROM pg_roles WHERE rolname = ?', [$roleApplicatif]) !== null) {
            $role = '"' . str_replace('"', '""', $roleApplicatif) . '"';
            DB::statement('REVOKE ALL ON public.commerciaux_collectes, public.commerciaux_collectes_sources FROM ' . $role);
            DB::statement('GRANT SELECT, INSERT, UPDATE, DELETE ON public.commerciaux_collectes TO ' . $role);
            DB::statement('GRANT SELECT, INSERT ON public.commerciaux_collectes_sources TO ' . $role);
            DB::statement('GRANT UPDATE (url) ON public.commerciaux_collectes_sources TO ' . $role); // effacement décidé seulement (garde)
            DB::statement('REVOKE ALL ON public.commerciaux_collectes_oppositions FROM ' . $role);
            DB::statement('GRANT SELECT, INSERT ON public.commerciaux_collectes_oppositions TO ' . $role);
            DB::statement('GRANT USAGE, SELECT ON SEQUENCE public.commerciaux_collectes_oppositions_id_seq TO ' . $role);
            DB::statement('REVOKE ALL ON public.commerciaux_collectes_historique FROM ' . $role);
            DB::statement('GRANT SELECT, INSERT ON public.commerciaux_collectes_historique TO ' . $role);
            DB::statement('GRANT UPDATE (valeur, commercial_id) ON public.commerciaux_collectes_historique TO ' . $role); // effacement décidé et fusion seulement (garde)
            DB::statement('GRANT USAGE, SELECT ON SEQUENCE public.commerciaux_collectes_historique_id_seq TO ' . $role);
        }
    }

    /** Retour arrière INERTE : commerciaux et sources conservés, aucune garde retirée. */
    public function down(): void
    {
        // Volontairement vide.
    }
};
