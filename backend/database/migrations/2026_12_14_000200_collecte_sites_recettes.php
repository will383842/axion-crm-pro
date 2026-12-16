<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * V1-35 — tables `collecte_sites` (réglages PAR SITE) et `collecte_recettes` (versions d'une recette, ajout seul).
 * MIGRATION SEULE : rien ne les lit ni ne les écrit encore. ADDITIF SEULEMENT. `down()` inerte.
 *
 * - `collecte_sites` : un site jamais supprimé (statut `archive`) : DELETE et TRUNCATE refusés ; les réglages se modifient (UPDATE).
 *   `plafond_jour` NULL = pas de plafond pour ce site ; renseigné, il doit être > 0.
 * - `collecte_recettes` : ajout seul, UPDATE, DELETE et TRUNCATE refusés (revenir en arrière = republier une ancienne version).
 * - `etat` d'une recette : état INITIAL seulement (la table est en ajout seul, la valeur ne bouge jamais) ; les états suivants se déduisent
 *   des passages ou d'une table d'événements à venir (plan 05 §2.3). Documenté aussi par COMMENT ON COLUMN.
 * - `actif`, `jours_semaine`, `clientele_defaut` : noms vus dans les maquettes, rendus en colonnes CALCULÉES (une seule vérité : `statut`, `jours`,
 *   `cible_defaut`), jamais écrites ; l'état « archivé » est `statut = 'archive'`.
 * - `collecte_passages.site_id` (créée par V1-20, déjà fusionnée) reçoit ici ses clés étrangères composites (workspace_id, site_id) et (site_id, recette_version), posées NOT VALID puis validée ;
 *   la migration V1-20 n'est pas réécrite. `down()` reste inerte : retirer cette clé retirerait une protection (liste NR-17 des retours inertes voulus).
 * - Les listes de secteurs, cibles et qualités ne sont pas vérifiées ici (tables de référence venant plus tard).
 * - Les noms et réseaux réels de sites ne vivent jamais dans le dépôt public (fixtures `exemple.test`).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS collecte_sites (
                id                     UUID        PRIMARY KEY,
                workspace_id           UUID        NOT NULL REFERENCES workspaces(id),
                domaine                CITEXT      NOT NULL CHECK (domaine ~ '^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,24}$' AND length(domaine) <= 253),
                nom                    TEXT        NULL CHECK (nom IS NULL OR length(nom) <= 200),
                reseau                 TEXT        NULL CHECK (reseau IS NULL OR length(reseau) <= 200),
                statut                 TEXT        NOT NULL DEFAULT 'brouillon' CHECK (statut IN ('brouillon','essai','actif','en_pause','archive')),
                secteur_defaut         TEXT        NULL,
                cible_defaut           TEXT        NULL,
                qualite_defaut         TEXT        NULL,
                clic_autorise          BOOLEAN     NOT NULL DEFAULT false,
                respect_robots         BOOLEAN     NOT NULL DEFAULT true,
                plafond_jour           INTEGER     NULL CHECK (plafond_jour IS NULL OR plafond_jour > 0),
                plafond_passage        INTEGER     NOT NULL DEFAULT 2000 CHECK (plafond_passage BETWEEN 1 AND 20000),
                delai_ms               INTEGER     NOT NULL DEFAULT 3000 CHECK (delai_ms >= 1000),
                concurrence            SMALLINT    NOT NULL DEFAULT 1 CHECK (concurrence BETWEEN 1 AND 2),
                plage_horaire          TEXT        NOT NULL DEFAULT '09:00-19:00' CHECK (plage_horaire ~ '^([01][0-9]|2[0-3]):[0-5][0-9]-([01][0-9]|2[0-3]):[0-5][0-9]$'),
                actif                  BOOLEAN     GENERATED ALWAYS AS (statut = 'actif') STORED,
                jours_semaine          SMALLINT[]  GENERATED ALWAYS AS (jours) STORED,
                clientele_defaut       TEXT        GENERATED ALWAYS AS (cible_defaut) STORED,
                jours                  SMALLINT[]  NOT NULL DEFAULT '{1,2,3,4,5}' CHECK (cardinality(jours) BETWEEN 1 AND 7 AND jours <@ ARRAY[1,2,3,4,5,6,7]::SMALLINT[]),
                remplissage_reference  JSONB       NULL CHECK (remplissage_reference IS NULL OR jsonb_typeof(remplissage_reference) = 'object'),
                cgu_lues_le            DATE        NULL,
                cree_par               UUID        NULL REFERENCES users(id) ON DELETE SET NULL,
                cree_le                TIMESTAMPTZ NOT NULL DEFAULT now(),
                modifie_le             TIMESTAMPTZ NOT NULL DEFAULT now(),
                CONSTRAINT collecte_sites_plage_ordre CHECK (split_part(plage_horaire, '-', 1) < split_part(plage_horaire, '-', 2)),
                CONSTRAINT collecte_sites_un_domaine_par_espace UNIQUE (workspace_id, domaine),
                CONSTRAINT collecte_sites_espace_id UNIQUE (workspace_id, id)
            )
            SQL);

        DB::statement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS collecte_recettes (
                id                UUID        PRIMARY KEY,
                workspace_id      UUID        NOT NULL REFERENCES workspaces(id),
                site_id           UUID        NOT NULL,
                version           INTEGER     NOT NULL CHECK (version > 0),
                format            TEXT        NOT NULL DEFAULT 'recette.v2' CHECK (format IN ('recette.v2')),
                definition        JSONB       NOT NULL CHECK (jsonb_typeof(definition) = 'object'),
                empreinte         CHAR(64)    NOT NULL CHECK (empreinte ~ '^[0-9a-f]{64}$'),
                moteur            TEXT        NOT NULL CHECK (moteur IN ('http','navigateur')),
                etat              TEXT        NOT NULL DEFAULT 'brouillon' CHECK (etat IN ('brouillon','essayee','validee','a_reparer','retiree')),
                origine           TEXT        NOT NULL CHECK (origine IN ('auto','claude','developpeur','ecran')),
                version_parente   INTEGER     NULL CHECK (version_parente > 0),
                cout_claude_micro BIGINT      NULL CHECK (cout_claude_micro >= 0),
                auteur            TEXT        NOT NULL,
                cree_le           TIMESTAMPTZ NOT NULL DEFAULT now(),
                CONSTRAINT collecte_recettes_une_version_par_site UNIQUE (site_id, version),
                CONSTRAINT collecte_recettes_site_fk FOREIGN KEY (workspace_id, site_id) REFERENCES collecte_sites (workspace_id, id),
                CONSTRAINT collecte_recettes_auteur_long CHECK (length(auteur) <= 100),
                CONSTRAINT collecte_recettes_parente_avant CHECK (version_parente IS NULL OR version_parente < version),
                CONSTRAINT collecte_recettes_parente_fk FOREIGN KEY (site_id, version_parente) REFERENCES collecte_recettes (site_id, version)
            )
            SQL);
        DB::statement('CREATE INDEX IF NOT EXISTS collecte_recettes_par_site ON collecte_recettes (workspace_id, site_id, version DESC)');

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION collecte_ajout_seul() RETURNS trigger AS $f$
            BEGIN
                RAISE EXCEPTION '% : ajout seulement (UPDATE/DELETE/TRUNCATE refusés)', TG_TABLE_NAME;
            END $f$ LANGUAGE plpgsql SET search_path = pg_catalog, public, pg_temp
            SQL);
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION collecte_jamais_supprime() RETURNS trigger AS $f$
            BEGIN
                RAISE EXCEPTION '% : jamais supprimé (DELETE/TRUNCATE refusés, utiliser le statut archive)', TG_TABLE_NAME;
            END $f$ LANGUAGE plpgsql SET search_path = pg_catalog, public, pg_temp
            SQL);
        DB::statement('DROP TRIGGER IF EXISTS collecte_sites_pas_de_suppression ON collecte_sites');
        DB::statement('CREATE TRIGGER collecte_sites_pas_de_suppression BEFORE DELETE ON collecte_sites FOR EACH ROW EXECUTE FUNCTION collecte_jamais_supprime()');
        DB::statement('DROP TRIGGER IF EXISTS collecte_sites_pas_de_truncate ON collecte_sites');
        DB::statement('CREATE TRIGGER collecte_sites_pas_de_truncate BEFORE TRUNCATE ON collecte_sites FOR EACH STATEMENT EXECUTE FUNCTION collecte_jamais_supprime()');
        DB::statement('DROP TRIGGER IF EXISTS collecte_recettes_ajout_seul ON collecte_recettes');
        DB::statement('CREATE TRIGGER collecte_recettes_ajout_seul BEFORE UPDATE OR DELETE ON collecte_recettes FOR EACH ROW EXECUTE FUNCTION collecte_ajout_seul()');
        DB::statement('DROP TRIGGER IF EXISTS collecte_recettes_pas_de_truncate ON collecte_recettes');
        DB::statement('CREATE TRIGGER collecte_recettes_pas_de_truncate BEFORE TRUNCATE ON collecte_recettes FOR EACH STATEMENT EXECUTE FUNCTION collecte_ajout_seul()');

        foreach (['collecte_sites', 'collecte_recettes'] as $t) {
            DB::statement("ALTER TABLE {$t} ENABLE ROW LEVEL SECURITY");
            DB::statement("ALTER TABLE {$t} FORCE ROW LEVEL SECURITY");
            DB::statement("DROP POLICY IF EXISTS {$t}_workspace_isolation ON {$t}");
            DB::statement("CREATE POLICY {$t}_workspace_isolation ON {$t} FOR ALL
                USING (workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), ''))
                WITH CHECK (workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), ''))");
        }
        DB::statement("COMMENT ON COLUMN collecte_recettes.etat IS 'Colonne figée : état initial seulement (la table est en ajout seul : jamais mis à jour) ; les états suivants se déduisent des passages.'");
        DB::statement("COMMENT ON TABLE collecte_sites IS 'Un site collecté et ses réglages ; jamais supprimé (statut archive).'");
        DB::statement("COMMENT ON TABLE collecte_recettes IS 'Versions de recettes de collecte, ajout seul (UPDATE/DELETE/TRUNCATE refusés).'");

        // Clés étrangères composites de collecte_passages (V1-20) : posées ici, sans réécrire la migration de V1-20.
        $cles = [
            'collecte_passages_site_fk' => ['(workspace_id, site_id)', 'collecte_sites (workspace_id, id)', 'site_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM collecte_sites s WHERE s.workspace_id = p.workspace_id AND s.id = p.site_id)'],
            'collecte_passages_recette_fk' => ['(site_id, recette_version)', 'collecte_recettes (site_id, version)', 'site_id IS NOT NULL AND recette_version IS NOT NULL AND NOT EXISTS (SELECT 1 FROM collecte_recettes r WHERE r.site_id = p.site_id AND r.version = p.recette_version)'],
        ];
        foreach ($cles as $nom => [$colonnes, $cible, $orphelin]) {
            if (DB::selectOne("SELECT 1 AS e FROM pg_constraint WHERE conname = ? AND conrelid = 'public.collecte_passages'::regclass", [$nom]) === null) {
                DB::statement("ALTER TABLE collecte_passages ADD CONSTRAINT {$nom} FOREIGN KEY {$colonnes} REFERENCES {$cible} NOT VALID");
            }
            if (DB::selectOne("SELECT 1 AS e FROM collecte_passages p WHERE {$orphelin} LIMIT 1") !== null) {
                throw new RuntimeException("V1-35 : des lignes de collecte_passages n'ont pas de site ou de recette correspondant ({$nom}) ; corriger ces lignes avant de relancer la migration.");
            }
            DB::statement("ALTER TABLE collecte_passages VALIDATE CONSTRAINT {$nom}");
        }

        $roleApplicatif = (string) config('database.connections.pgsql_app.username', 'axion_app');
        if ($roleApplicatif !== '' && DB::selectOne('SELECT 1 AS e FROM pg_roles WHERE rolname = ?', [$roleApplicatif]) !== null) {
            $role = '"' . str_replace('"', '""', $roleApplicatif) . '"';
            DB::statement('REVOKE ALL ON public.collecte_sites, public.collecte_recettes FROM ' . $role);
            DB::statement('GRANT SELECT, INSERT, UPDATE ON public.collecte_sites TO ' . $role);
            DB::statement('GRANT SELECT, INSERT ON public.collecte_recettes TO ' . $role);
        }
    }

    /** Retour arrière INERTE : sites et recettes conservés (ajout seul), aucune protection retirée. */
    public function down(): void
    {
        // Volontairement vide.
    }
};
