<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * « Déjà contactée » : le registre des départs n'avait d'index ni par entreprise ni par campagne.
 *  - `idx_envoi_registre_entreprise` : dernière sollicitation d'une page de fiches (`DerniereSollicitation`) ;
 *  - `idx_envoi_registre_campagne` : « a reçu la campagne X ».
 *
 * Même méthode de pose que `2026_12_27_000894` (copiée : une migration jouée ne se modifie pas), où chaque choix est expliqué :
 * `CONCURRENTLY` sauf vieille transaction ouverte, délais courts, index invalide retiré ou reconstruit sur place.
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
        'idx_envoi_registre_entreprise' => [
            'envoi_registre_envois',
            'envoi_registre_envois (workspace_id, entreprise_id, parti_le DESC) INCLUDE (campagne_id) WHERE entreprise_id IS NOT NULL',
        ],
        'idx_envoi_registre_campagne' => [
            'envoi_registre_envois',
            'envoi_registre_envois (workspace_id, campagne_id, entreprise_id) WHERE campagne_id IS NOT NULL',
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
                   EXISTS (SELECT 1 FROM pg_locks l WHERE l.pid = a.pid AND l.relation = to_regclass('envoi_registre_envois')) AS tient_la_table
              FROM pg_stat_activity a
             WHERE a.datname = current_database() AND a.pid <> pg_backend_pid()
               AND a.xact_start < now() - interval '5 seconds'
             ORDER BY a.xact_start
             LIMIT 10
        SQL);
        foreach ($lignes as $l) {
            echo "  [{$nom}] transaction ouverte depuis {$l->age} s : {$l->genre}, {$l->etat}, {$l->ordre}, verrou sur envoi_registre_envois : " . ($l->tient_la_table ? 'oui' : 'non') . PHP_EOL;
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
