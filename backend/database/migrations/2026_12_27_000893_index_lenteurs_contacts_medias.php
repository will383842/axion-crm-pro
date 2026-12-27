<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Deux index contre deux lenteurs de la console.
 *
 *  1. `contacts (workspace_id, id DESC) INCLUDE (company_id, last_name)` : la liste choisit les identifiants de sa page
 *     (page profonde, recherche par nom, total filtré) SANS lire la table. Sous la sécurité par espace, le
 *     planificateur sous-estime fortement le nombre de lignes et préférait lire puis trier toute la table ; et
 *     `lower(last_name) LIKE` (non « leakproof ») ne peut pas devenir une condition d'index : il est ici évalué sur
 *     l'index lui-même.
 *  2. `companies (workspace_id, id)` partiel sur les sites de média vérifiés : les statistiques « Médias » ne relisent
 *     plus la fiche entière de chaque média. Le prédicat doit rester IDENTIQUE à `SiteMedia::conditionSql()`.
 *
 * `CONCURRENTLY`, hors transaction : aucune écriture bloquée. Mais cette pose attend la fin de TOUTE transaction plus vieille
 * qu'elle, même sans lien avec la table : une tâche de fond ouverte depuis plus de 7 h l'a fait échouer après 8 minutes (27/12).
 * Donc, si une transaction de plus de `$vieille` secondes est ouverte (avant la pose, ou constatée après l'échec de l'attente),
 * l'index est posé SANS `CONCURRENTLY` : il n'attend que les écritures en cours sur sa table (`$attenteCourte`), puis bloque les
 * écritures (jamais les lectures) le temps de la construction, bornée par `POSE_MAX`. Aucune session n'est annulée ni terminée.
 *
 * Un index INVALIDE de ce nom est retiré puis reconstruit. Son retrait est toujours `CONCURRENTLY` : il n'attend que les
 * transactions qui tiennent CETTE table, sans bloquer personne ; un retrait simple bloquerait aussi les lectures. Si une vieille
 * transaction tient la table, l'index est reconstruit sur place (`REINDEX`), ce qui le rend valide.
 * PUREMENT ADDITIVE : aucune donnée touchée ; `down()` ne retire que ces deux index.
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
        'idx_contacts_ws_id_desc_couvrant' => [
            'contacts',
            'contacts (workspace_id, id DESC) INCLUDE (company_id, last_name) WHERE deleted_at IS NULL',
        ],
        'idx_companies_ws_site_media_verifie' => [
            'companies',
            "companies (workspace_id, id) WHERE ((metadata -> 'site_media' ->> 'statut') IN ('verifie','trouve-verifie'))",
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
        } finally {
            DB::statement('RESET lock_timeout');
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
        } finally {
            DB::statement('RESET lock_timeout');
        }
    }
};
