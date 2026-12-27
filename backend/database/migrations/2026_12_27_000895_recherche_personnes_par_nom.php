<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Une personne se trouve par « Prénom Nom », « Nom Prénom » ou un seul des deux, sans accent ni majuscule (recette F3, F4).
 *
 *  - `cle_nom_personne(prénom, nom)` : minuscules, sans accent, traits d'union et apostrophes lus comme des espaces, précédée d'un
 *    espace (« commence par » s'écrit donc `LIKE '% mot%'`). Une seule écriture pour l'index et pour toutes les recherches.
 *  - `idx_contacts_nom_personne_trgm` : sans lui, chaque recherche calcule cette clé pour tous les contacts.
 *  - `personnes_recherche_ids` et `fiches_recherche_ids` : sous la sécurité par espace, `LIKE` n'utilise aucun index (non
 *    « leakproof »). Même remède que `contacts_recherche_ids` : SECURITY DEFINER, rien hors de l'espace du contexte, et l'appelant
 *    RELIT les lignes sous la sécurité par espace.
 *
 * L'index est posé comme ceux de `2026_12_27_000893` : `CONCURRENTLY` ; si une transaction de plus de `$vieille` secondes est ouverte,
 * SANS, car cette pose attendrait sa fin (les écritures de contacts attendent alors le temps de la construction, bornée par `POSE_MAX`).
 * Un index INVALIDE de ce nom est retiré puis reconstruit. PUREMENT ADDITIVE : aucune donnée touchée.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const POSE_MAX = '5min';

    /** Attente de la pose `CONCURRENTLY`. Publiques, ces trois durées ne sont raccourcies que par les essais. */
    public string $attente = '8min';

    /** Attente d'un verrou par la pose sans `CONCURRENTLY` et par le retrait d'un index invalide. */
    public string $attenteCourte = '30s';

    /** Âge, en secondes, à partir duquel une transaction ouverte fait renoncer à `CONCURRENTLY`. */
    public int $vieille = 60;

    /** @var array<string, array{0: string, 1: string}> nom => [table, définition] */
    private const INDEX = [
        'idx_contacts_nom_personne_trgm' => [
            'contacts',
            'contacts USING gin (public.cle_nom_personne(first_name, last_name) gin_trgm_ops) WHERE deleted_at IS NULL',
        ],
    ];

    /**
     * `CONCURRENTLY` est refusé dans une transaction : le filet NR-17 rejoue up()/down() dans celle du test.
     *
     * @phpstan-impure
     */
    private static function concurremment(): string
    {
        return DB::transactionLevel() === 0 ? ' CONCURRENTLY' : '';
    }

    public function up(): void
    {
        $this->creerLaCle();
        DB::statement("SET lock_timeout = '" . $this->attente . "'");
        try {
            foreach (self::INDEX as $nom => [$table, $definition]) {
                if (! Schema::hasTable($table)) {
                    continue;
                }
                $invalide = DB::selectOne(
                    'SELECT NOT i.indisvalid AS invalide FROM pg_index i JOIN pg_class c ON c.oid = i.indexrelid WHERE c.relname = ?',
                    [$nom],
                );
                $this->direLesTransactionsLongues($nom);
                try {
                    $aPoser = ! ($invalide !== null && (bool) $invalide->invalide) || $this->retirerInvalide($nom);
                    if ($aPoser) {
                        $this->poser($nom, $definition);
                    }
                } catch (QueryException $e) {
                    // La transaction qui a fait attendre peut s'être ouverte APRÈS le premier relevé.
                    $this->direLesTransactionsLongues($nom);
                    throw $e;
                }
                // Connexion coupée pendant la pose : Laravel rejoue l'instruction, IF NOT EXISTS trouve l'index invalide et passe.
                $pose = DB::selectOne('SELECT indisvalid AS ok, indcheckxmin AS differe FROM pg_index WHERE indexrelid = to_regclass(?)', [$nom]);
                if ($pose === null || ! (bool) $pose->ok) {
                    throw new RuntimeException($nom . ' est INVALIDE : relancer la migration.');
                }
                if ((bool) $pose->differe && DB::transactionLevel() === 0) {
                    echo "  [{$nom}] posé et valide ; PostgreSQL peut ne s'en servir qu'après la fin des transactions déjà ouvertes." . PHP_EOL;
                }
            }
            $this->releverLesStatistiques();
            // Après l'index, jamais avant : dès qu'elles existent, chaque recherche passe par elles. D'ici là, la condition écrite sert.
            $this->creerLesFonctions();
        } finally {
            DB::statement('RESET lock_timeout');
        }
    }

    /** Sans statistiques sur la clé, PostgreSQL ignore combien de personnes portent un nom. L'autovacuum les relèvera : jamais bloquant. */
    private function releverLesStatistiques(): void
    {
        $relever = fn () => $this->sousDelaisCourts(static fn () => DB::statement('ANALYZE contacts'));
        try {
            // Dans une transaction (filet NR-17), un point de reprise : l'échec ne l'annule pas.
            DB::transactionLevel() === 0 ? $relever() : DB::transaction($relever);
        } catch (QueryException $e) {
            echo '  statistiques de contacts non relevées (' . ($e->errorInfo[0] ?? '?') . ') : à refaire par « ANALYZE contacts ».' . PHP_EOL;
        }
    }

    /** La clé de l'index : la seule fonction dont la pose a besoin. */
    private function creerLaCle(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.cle_nom_personne(p_prenom TEXT, p_nom TEXT) RETURNS TEXT
            LANGUAGE plpgsql IMMUTABLE PARALLEL SAFE
            SET search_path = pg_catalog, public, pg_temp
            AS $fn$
            BEGIN
                RETURN ' ' || pg_catalog.translate(pg_catalog.lower(public.unaccent('public.unaccent'::pg_catalog.regdictionary,
                    pg_catalog.normalize(coalesce(p_prenom, '') || ' ' || coalesce(p_nom, ''), 'NFC'))), '-''.,_’', '      ');
            END
            $fn$;
        SQL);
    }

    private function creerLesFonctions(): void
    {
        DB::unprepared(<<<'SQL'
            -- `p_mots` : mots déjà passés par la clé, jokers échappés (`RecherchePersonne::mots`), TOUS exigés. Une liste
            -- (`p_debut`) les relit et les trie : sans ordre ici. Sinon, les premiers par nom.
            CREATE OR REPLACE FUNCTION public.personnes_recherche_ids(p_workspace UUID, p_mots TEXT[], p_debut BOOLEAN, p_limite INT)
            RETURNS SETOF BIGINT
            LANGUAGE plpgsql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, public, pg_temp
            AS $fn$
            DECLARE
                v_mot TEXT;
                v_filtre TEXT := '';
            BEGIN
                IF p_workspace IS NULL OR p_workspace::TEXT IS DISTINCT FROM NULLIF(current_setting('app.current_workspace_id', true), '') THEN
                    RETURN;
                END IF;
                -- « Contient » : sans un mot de trois caractères, aucun trigramme ne s'extrait et l'index serait relu en entier.
                IF coalesce(cardinality(p_mots), 0) = 0 OR (NOT p_debut AND NOT EXISTS (SELECT 1 FROM unnest(p_mots) m WHERE length(m) >= 3)) THEN
                    RETURN;
                END IF;
                FOREACH v_mot IN ARRAY p_mots LOOP
                    v_filtre := v_filtre || format(' AND public.cle_nom_personne(c.first_name, c.last_name) LIKE %L',
                        CASE WHEN p_debut THEN '% ' ELSE '%' END || v_mot || '%');
                END LOOP;
                RETURN QUERY EXECUTE 'SELECT c.id FROM public.contacts c WHERE c.workspace_id = $1 AND c.deleted_at IS NULL' || v_filtre
                    || CASE WHEN p_debut THEN '' ELSE ' ORDER BY c.last_name, c.id' END || ' LIMIT $2'
                    USING p_workspace, p_limite;
            END
            $fn$;

            -- Les entreprises qui répondent à la recherche de l'écran Contacts : nom, début de SIREN, personne rattachée, et (si
            -- `p_adresses`) début d'adresse. Au plus `p_limite` ; UNE LIGNE NULLE = trop large pour l'index, l'appelant parcourt sa liste.
            -- Deux caractères de suite au plus (« Li », « Wu Li ») : aucun trigramme au MILIEU d'un mot, le nom se cherche au début d'un mot.
            CREATE OR REPLACE FUNCTION public.fiches_recherche_ids(p_workspace UUID, p_terme TEXT, p_mots TEXT[], p_adresses BOOLEAN, p_limite INT)
            RETURNS SETOF BIGINT
            LANGUAGE plpgsql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, public, pg_temp
            AS $fn$
            DECLARE
                v_echappe TEXT := replace(replace(replace(p_terme, '\', '\\'), '%', '\%'), '_', '\_');
                v_nom TEXT := public.normalize_name(v_echappe);
                v_court BOOLEAN := v_nom !~ '[[:alnum:]]{3}';
                -- Ce qui précède un début de mot. Écrit en expression régulière, l'index serait lu presque en entier (5,5 s).
                v_debuts TEXT[] := ARRAY['', '% ', '%-', '%''', '%.', '%,', '%(', '%/', '%&', '%+', '%"', '%:', '%\_'];
                v_mot TEXT;
                v_personne TEXT := '';
                v_bas TEXT := lower(p_terme);
                v_haut TEXT;
                v_sql TEXT;
                v_ids BIGINT[];
            BEGIN
                IF p_workspace IS NULL OR p_workspace::TEXT IS DISTINCT FROM NULLIF(current_setting('app.current_workspace_id', true), '') THEN
                    RETURN;
                END IF;
                IF v_nom !~ '[[:alnum:]]{2}' THEN
                    RETURN NEXT NULL;
                    RETURN;
                END IF;

                v_sql := '(SELECT c.id FROM public.companies c WHERE c.workspace_id = $1 AND c.deleted_at IS NULL AND c.denomination_normalized '
                    || CASE WHEN v_court THEN 'LIKE ANY ($2)' ELSE 'LIKE ($2)[1]' END || ' LIMIT $3)';
                IF p_terme ~ '^[0-9]{3,9}$' THEN
                    v_sql := v_sql || ' UNION ALL (SELECT c.id FROM public.companies c WHERE c.workspace_id = $1 AND c.deleted_at IS NULL'
                        || ' AND c.siren >= rpad($4, 9, ''0'')::pg_catalog.bpchar AND c.siren <= rpad($4, 9, ''9'')::pg_catalog.bpchar LIMIT $3)';
                END IF;
                IF coalesce(cardinality(p_mots), 0) > 0 THEN
                    FOREACH v_mot IN ARRAY p_mots LOOP
                        v_personne := v_personne || format(' AND public.cle_nom_personne(c.first_name, c.last_name) LIKE %L', '% ' || v_mot || '%');
                    END LOOP;
                    v_sql := v_sql || ' UNION ALL (SELECT c.company_id FROM public.contacts c WHERE c.workspace_id = $1 AND c.deleted_at IS NULL'
                        || v_personne || ' LIMIT $3)';
                END IF;
                IF p_adresses THEN
                    -- Intervalle servi par `idx_contacts_email`, puis revérification exacte : voir `contacts_recherche_ids`.
                    v_haut := CASE WHEN ascii(right(v_bas, 1)) IN (55295, 1114111) THEN NULL ELSE left(v_bas, -1) || chr(ascii(right(v_bas, 1)) + 1) END;
                    v_sql := v_sql || ' UNION ALL (SELECT c.company_id FROM public.contacts c WHERE c.workspace_id = $1 AND c.deleted_at IS NULL'
                        || ' AND c.email >= $4::public.citext AND ($5::pg_catalog.text IS NULL OR c.email < $5::public.citext)'
                        || ' AND lower(c.email::pg_catalog.text) LIKE $6 LIMIT $3)';
                END IF;
                -- Compté AVANT le retrait des doublons : chaque branche s'arrête à `p_limite + 1` lignes, et une branche coupée doit se voir.
                EXECUTE 'SELECT array_agg(t.id) FROM (' || v_sql || ') t(id)'
                    INTO v_ids USING p_workspace,
                    CASE WHEN v_court THEN ARRAY(SELECT d || v_nom || '%' FROM unnest(v_debuts) d) ELSE ARRAY['%' || v_nom || '%'] END, p_limite + 1, v_bas, v_haut, lower(v_echappe) || '%';
                IF cardinality(v_ids) > p_limite THEN
                    RETURN NEXT NULL;
                    RETURN;
                END IF;
                RETURN QUERY SELECT DISTINCT i FROM unnest(v_ids) i;
            END
            $fn$;

            REVOKE EXECUTE ON FUNCTION public.personnes_recherche_ids(UUID, TEXT[], BOOLEAN, INT) FROM PUBLIC;
            REVOKE EXECUTE ON FUNCTION public.fiches_recherche_ids(UUID, TEXT, TEXT[], BOOLEAN, INT) FROM PUBLIC;
        SQL);

        $roleApplicatif = (string) config('database.connections.pgsql_app.username', 'axion_app');
        if ($roleApplicatif !== '' && DB::selectOne('SELECT 1 AS e FROM pg_roles WHERE rolname = ?', [$roleApplicatif]) !== null) {
            $role = '"' . str_replace('"', '""', $roleApplicatif) . '"';
            DB::statement('GRANT EXECUTE ON FUNCTION public.personnes_recherche_ids(UUID, TEXT[], BOOLEAN, INT) TO ' . $role);
            DB::statement('GRANT EXECUTE ON FUNCTION public.fiches_recherche_ids(UUID, TEXT, TEXT[], BOOLEAN, INT) TO ' . $role);
        }
    }

    private function poser(string $nom, string $definition): void
    {
        $creer = 'CREATE INDEX%s IF NOT EXISTS ' . $nom . ' ON ' . $definition;
        if (! $this->vieilleTransaction()) {
            try {
                DB::statement(sprintf($creer, self::concurremment()));

                return;
            } catch (QueryException $e) {
                // 55P03 : l'attente a duré `$attente`. Si une transaction en est la cause, elle est vieille maintenant.
                if (($e->errorInfo[0] ?? null) !== '55P03' || ! $this->vieilleTransaction()) {
                    throw $e;
                }
                if (! $this->retirerInvalide($nom)) {
                    return;
                }
            }
        }
        echo "  [{$nom}] une transaction de plus de " . $this->vieille . ' s est ouverte : pose sans CONCURRENTLY.' . PHP_EOL;
        $this->sousDelaisCourts(static fn () => DB::statement(sprintf($creer, '')));
    }

    /** @return bool faux si l'index a été reconstruit sur place : il n'y a plus rien à poser */
    private function retirerInvalide(string $nom): bool
    {
        if (DB::transactionLevel() !== 0) {
            return DB::statement('DROP INDEX IF EXISTS ' . $nom);
        }
        try {
            $this->sousDelaisCourts(static fn () => DB::statement('DROP INDEX CONCURRENTLY IF EXISTS ' . $nom));

            return true;
        } catch (QueryException $e) {
            if (($e->errorInfo[0] ?? null) !== '55P03') {
                throw $e;
            }
            echo "  [{$nom}] index invalide retenu par une transaction ouverte : reconstruction sur place." . PHP_EOL;
            $this->sousDelaisCourts(static fn () => DB::statement('REINDEX INDEX ' . $nom));

            return false;
        }
    }

    private function sousDelaisCourts(Closure $corps): void
    {
        DB::statement("SET lock_timeout = '" . $this->attenteCourte . "'");
        DB::statement("SET statement_timeout = '" . self::POSE_MAX . "'");
        try {
            $corps();
        } finally {
            DB::statement('RESET statement_timeout');
            DB::statement("SET lock_timeout = '" . $this->attente . "'");
        }
    }

    /**
     * Une transaction ouverte depuis plus de `$vieille` secondes, dans cette base ? Toujours faux dans une transaction (filet NR-17).
     *
     * @phpstan-impure
     */
    private function vieilleTransaction(): bool
    {
        return DB::transactionLevel() === 0 && (bool) DB::selectOne(<<<'SQL'
            SELECT EXISTS (
                SELECT 1 FROM pg_stat_activity
                 WHERE datname = current_database() AND pid <> pg_backend_pid()
                   AND xact_start < clock_timestamp() - make_interval(secs => ?)
            ) AS oui
        SQL, [$this->vieille])->oui;
    }

    /** Au journal du déploiement : ce qui peut faire attendre la pose. Jamais le texte des requêtes (données de personnes). */
    private function direLesTransactionsLongues(string $nom): void
    {
        if (DB::transactionLevel() !== 0) {
            return;
        }
        $lignes = DB::select(<<<'SQL'
            SELECT a.backend_type AS genre, COALESCE(a.state, '-') AS etat,
                   EXTRACT(EPOCH FROM now() - a.xact_start)::int AS age,
                   COALESCE(upper(substring(a.query FROM '^\s*([A-Za-z]+)')), '-') AS ordre,
                   EXISTS (SELECT 1 FROM pg_locks l WHERE l.pid = a.pid AND l.relation = to_regclass('contacts')) AS tient_contacts
              FROM pg_stat_activity a
             WHERE a.datname = current_database() AND a.pid <> pg_backend_pid()
               AND a.xact_start < now() - interval '5 seconds'
             ORDER BY a.xact_start
             LIMIT 10
        SQL);
        foreach ($lignes as $l) {
            echo "  [{$nom}] transaction ouverte depuis {$l->age} s : {$l->genre}, {$l->etat}, {$l->ordre}, verrou sur contacts : " . ($l->tient_contacts ? 'oui' : 'non') . PHP_EOL;
        }
    }

    public function down(): void
    {
        DB::statement("SET lock_timeout = '30s'");
        try {
            foreach (array_keys(self::INDEX) as $nom) {
                DB::statement('DROP INDEX' . self::concurremment() . ' IF EXISTS ' . $nom);
            }
            DB::statement('DROP FUNCTION IF EXISTS public.fiches_recherche_ids(UUID, TEXT, TEXT[], BOOLEAN, INT)');
            DB::statement('DROP FUNCTION IF EXISTS public.personnes_recherche_ids(UUID, TEXT[], BOOLEAN, INT)');
            DB::statement('DROP FUNCTION IF EXISTS public.cle_nom_personne(TEXT, TEXT)');
        } finally {
            DB::statement('RESET lock_timeout');
        }
    }
};
