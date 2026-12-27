<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Avant chaque envoi, la garde « ressemble à une personne qui a refusé » cherche les autres fiches de la personne. Elle lisait en entier les abonnés de
 * la lettre, les journalistes et les praticiens, et n'y retrouvait pas un numéro écrit dans un champ qui en porte deux (suites de #1331, point 4).
 *
 * POURQUOI UNE MIGRATION : sous la sécurité par espace, PostgreSQL n'utilise pas un index sur `regexp_replace` (opérateur non déclaré étanche). Chercher
 * en plus les écritures irrégulières ajoutait une seconde lecture entière à chaque cycle d'envoi. Il faut donc la même méthode que `2026_12_27_000896`.
 *
 * UNE FONCTION DE LECTURE, `autres_fiches_au_numero` : SECURITY DEFINER, `search_path` fixé, EXECUTE au seul rôle applicatif ; elle rend le nom de la table et
 * l'identifiant, l'appelant relit les lignes sous la sécurité par espace. Comme dans `000896`, un espace absent ou autre que celui de la connexion, ou un
 * tableau NULL, est une ERREUR et jamais une liste vide. Corbeille comprise. Elle est créée AVANT les index, dont elle n'a pas besoin pour répondre
 * juste. Elle rend aussi, par leur index sur `contact_id`, les abonnés et les journalistes reliés à des fiches contact (`p_contacts`, reprise de #1340).
 * Code servi avant cette migration : l'envoi et le choix des destinataires sont retenus, jamais ouverts.
 *
 * `LATERAL … OFFSET 0` : une recherche dans l'index par écriture du numéro. Avec `= ANY(liste)`, PostgreSQL surestimait les lignes trouvées dès quelques
 * centaines d'écritures et relisait tout l'espace (mesuré). `jit = off` : la même surestimation faisait compiler la requête (0,2 s) pour 10 ms de lecture.
 *
 * SIX PETITS INDEX, deux par table : les chiffres du numéro ; les écritures irrégulières (quelques lignes), que l'appelant trie. Condition FIGÉE ici :
 * `AutresFichesAuNumeroPoseTest` rougit si `RessembleAUnRefus::numeroIrregulierSql()` change sans elle. `commerciaux_collectes` n'en a pas besoin : un seul
 * numéro par champ, toujours écrit « +… », et déjà un index.
 *
 * Méthode de pose de `2026_12_27_000893` et `000896` (copiée : une migration jouée ne se modifie pas), où chaque choix est expliqué : `CONCURRENTLY` sauf
 * vieille transaction ouverte, délais courts, index invalide retiré ou reconstruit sur place.
 * PUREMENT ADDITIVE : aucune donnée touchée ; `down()` ne retire que cette fonction et ces index (revenir d'abord au code d'avant).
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

    private const CHIFFRES = "regexp_replace(phone, '[^0-9]', '', 'g')";

    private const NUMERO_IRREGULIER = <<<'SQL'
        phone !~ '^([+]33 ?|0)[1-9]([ .-]?[0-9]{2}){4}$' AND (phone ~ '[^0-9+ ().-]| - ' OR regexp_replace(phone, '[^0-9]', '', 'g') ~ '^(.{16,}$|000|0[1-9](?!.{8}$)|(00)?(33(?!0?[1-9].{8}$)|508(?!0?[1-9](.{8}|.{5})$)|687(?!0?[1-9].{5}$)|689(?!0?[1-9].{7}$)|262(?!0?[1-9].{8}$)|590(?!0?[1-9].{8}$)|594(?!0?[1-9].{8}$)|596(?!0?[1-9].{8}$)|1(?!.{0,10}$)|7(?!.{0,10}$)|30(?!.{0,10}$)|31(?!0?.{0,10}$)|32(?!0?.{0,9}$)|34(?!.{0,9}$)|39(?!.{0,11}$)|40(?!0?.{0,9}$)|41(?!0?.{0,9}$)|43(?!0?.{0,13}$)|44(?!0?.{0,10}$)|45(?!.{0,8}$)|46(?!0?.{0,10}$)|47(?!.{0,8}$)|48(?!.{0,9}$)|49(?!0?.{0,13}$)|90(?!0?.{0,10}$)|212(?!0?.{0,9}$)|213(?!0?.{0,9}$)|216(?!.{0,8}$)|221(?!.{0,9}$)|225(?!.{0,10}$)|237(?!.{0,9}$)|351(?!.{0,9}$)|352(?!.{0,11}$)|353(?!0?.{0,10}$)|376(?!.{0,9}$)|377(?!0?.{0,9}$)|420(?!.{0,9}$)))'
            OR (phone !~ '[+]' AND regexp_replace(phone, '[^0-9]', '', 'g') ~ '^[1-9](?!.{8}$)(?!3[1-9].{8}$)'))
        SQL;

    private const TABLES = ['health_practitioners', 'journalists', 'personnes'];

    private const FONCTION = 'public.autres_fiches_au_numero(UUID, TEXT[], BIGINT[])';

    /** @return array<string, array{0: string, 1: string}> nom => [table, définition] */
    private static function index(): array
    {
        $index = [];
        foreach (self::TABLES as $table) {
            $index["idx_{$table}_numero_chiffres"] = [$table, "{$table} (workspace_id, (" . self::CHIFFRES . ')) WHERE phone IS NOT NULL'];
            $index["idx_{$table}_numero_irregulier"] = [$table, "{$table} (workspace_id) WHERE " . self::NUMERO_IRREGULIER];
        }

        return $index;
    }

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
        $this->fonction();
        DB::statement("SET lock_timeout = '" . $this->attente . "'");
        try {
            foreach (self::index() as $nom => [$table, $definition]) {
                if (! Schema::hasTable($table)) {
                    continue;
                }
                $invalide = DB::selectOne(
                    'SELECT NOT i.indisvalid AS invalide FROM pg_index i JOIN pg_class c ON c.oid = i.indexrelid WHERE c.relname = ?',
                    [$nom],
                );
                $this->direLesTransactionsLongues($nom, $table);
                try {
                    $aPoser = ! ($invalide !== null && (bool) $invalide->invalide) || $this->retirerInvalide($nom);
                    if ($aPoser) {
                        $this->poser($nom, $definition);
                    }
                } catch (QueryException $e) {
                    // La transaction qui a fait attendre peut s'être ouverte APRÈS le premier relevé.
                    $this->direLesTransactionsLongues($nom, $table);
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
        } finally {
            DB::statement('RESET lock_timeout');
        }
    }

    /** Sans statistiques sur les expressions indexées, PostgreSQL estime mal ce qu'il trouvera. L'autovacuum les relèvera : jamais bloquant. */
    private function releverLesStatistiques(): void
    {
        foreach (self::TABLES as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            $relever = fn () => $this->sousDelaisCourts(static fn () => DB::statement('ANALYZE ' . $table));
            try {
                // Dans une transaction (filet NR-17), un point de reprise : l'échec ne l'annule pas.
                DB::transactionLevel() === 0 ? $relever() : DB::transaction($relever);
            } catch (QueryException $e) {
                echo "  statistiques de {$table} non relevées (" . ($e->errorInfo[0] ?? '?') . ") : à refaire par « ANALYZE {$table} »." . PHP_EOL;
            }
        }
    }

    private function fonction(): void
    {
        $chiffres = self::CHIFFRES;
        $numero = self::NUMERO_IRREGULIER;
        $lectures = implode("\n                    UNION ALL ", array_map(static fn (string $t): string => "SELECT '{$t}'::TEXT, t.id FROM unnest(p_chiffres) AS n (chiffres) CROSS JOIN LATERAL (
                        SELECT id FROM public.{$t} WHERE workspace_id = p_workspace AND phone IS NOT NULL AND {$chiffres} = n.chiffres OFFSET 0) AS t
                    UNION ALL SELECT '{$t}'::TEXT, id FROM public.{$t} WHERE workspace_id = p_workspace AND {$numero}", self::TABLES));
        DB::unprepared(<<<SQL
            CREATE OR REPLACE FUNCTION public.autres_fiches_au_numero(p_workspace UUID, p_chiffres TEXT[], p_contacts BIGINT[] DEFAULT '{}')
            RETURNS TABLE (origine TEXT, ligne BIGINT)
            LANGUAGE plpgsql
            STABLE
            SECURITY DEFINER
            SET search_path = pg_catalog, public, pg_temp
            SET plan_cache_mode = force_custom_plan
            SET enable_seqscan = off
            SET jit = off
            AS \$fn\$
            BEGIN
                IF p_workspace IS NULL OR p_workspace::TEXT IS DISTINCT FROM NULLIF(current_setting('app.current_workspace_id', true), '') THEN
                    RAISE EXCEPTION 'espace demandé différent de celui de la connexion' USING ERRCODE = 'insufficient_privilege';
                END IF;
                IF p_chiffres IS NULL OR p_contacts IS NULL THEN
                    RAISE EXCEPTION 'liste à chercher absente' USING ERRCODE = 'null_value_not_allowed';
                END IF;
                IF cardinality(p_chiffres) > 0 THEN
                    RETURN QUERY {$lectures};
                END IF;
                IF cardinality(p_contacts) > 0 THEN
                    RETURN QUERY SELECT 'personnes'::TEXT, id FROM public.personnes WHERE workspace_id = p_workspace AND contact_id = ANY(p_contacts)
                        UNION ALL SELECT 'journalists'::TEXT, id FROM public.journalists WHERE workspace_id = p_workspace AND contact_id = ANY(p_contacts);
                END IF;
            END
            \$fn\$;
        SQL);
        DB::statement('REVOKE EXECUTE ON FUNCTION ' . self::FONCTION . ' FROM PUBLIC');
        $applicatif = (string) config('database.connections.pgsql_app.username', 'axion_app');
        if ($applicatif !== '' && DB::selectOne('SELECT 1 AS e FROM pg_roles WHERE rolname = ?', [$applicatif]) !== null) {
            DB::statement('GRANT EXECUTE ON FUNCTION ' . self::FONCTION . ' TO "' . str_replace('"', '""', $applicatif) . '"');
        }
    }

    private function poser(string $nom, string $definition): void
    {
        $creer = 'CREATE INDEX%s IF NOT EXISTS ' . $nom . ' ON ' . str_replace('%', '%%', $definition);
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
    private function direLesTransactionsLongues(string $nom, string $table): void
    {
        if (DB::transactionLevel() !== 0) {
            return;
        }
        $lignes = DB::select(<<<'SQL'
            SELECT a.backend_type AS genre, COALESCE(a.state, '-') AS etat,
                   EXTRACT(EPOCH FROM now() - a.xact_start)::int AS age,
                   COALESCE(upper(substring(a.query FROM '^\s*([A-Za-z]+)')), '-') AS ordre,
                   EXISTS (SELECT 1 FROM pg_locks l WHERE l.pid = a.pid AND l.relation = to_regclass(?)) AS tient_la_table
              FROM pg_stat_activity a
             WHERE a.datname = current_database() AND a.pid <> pg_backend_pid()
               AND a.xact_start < now() - interval '5 seconds'
             ORDER BY a.xact_start
             LIMIT 10
        SQL, [$table]);
        foreach ($lignes as $l) {
            echo "  [{$nom}] transaction ouverte depuis {$l->age} s : {$l->genre}, {$l->etat}, {$l->ordre}, verrou sur {$table} : " . ($l->tient_la_table ? 'oui' : 'non') . PHP_EOL;
        }
    }

    public function down(): void
    {
        DB::statement("SET lock_timeout = '30s'");
        try {
            DB::statement('DROP FUNCTION IF EXISTS ' . self::FONCTION);
            foreach (array_keys(self::index()) as $nom) {
                DB::statement('DROP INDEX' . self::concurremment() . ' IF EXISTS ' . $nom);
            }
        } finally {
            DB::statement('RESET lock_timeout');
        }
    }
};
