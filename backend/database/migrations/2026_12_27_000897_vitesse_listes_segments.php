<?php

use App\Support\LectureParIndex;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Vitesse des listes, des segments et de l'accueil au volume réel (audit du 27/12/2026, § 3 et 4). Deux index, puis des statistiques.
 *
 *  1. `companies (workspace_id, quality_score DESC, id DESC) INCLUDE (insee_ferme_le)` : la liste des entreprises choisit les
 *     identifiants de sa page SANS lire la table, note puis identifiant. La date de fermeture est portée, pas exigée : le même
 *     index sert les ouvertes, « toutes » et la répartition des notes de l'accueil.
 *  2. `companies (id) INCLUDE (…)` partiel sur les fermées : retrancher les fermées d'un total (contacts, indicateurs, accueil)
 *     relisait la fiche entière de chacune.
 *  3. Statistiques sur `workspace_id::text`, l'expression de la règle de cloisonnement : sans elles PostgreSQL croit l'espace
 *     200 fois plus petit qu'il n'est, et choisit de mauvais plans. LA RÈGLE NE CHANGE PAS. Et sur la marque de refus du téléphone
 *     (`EcartTelephone`), dont l'index partiel était ignoré. Posées EN DERNIER, et seulement si PostgreSQL peut se servir des deux
 *     index (`LectureParIndex::pret`, posés ne suffit pas) : seules, elles ralentissent des lectures que ces index corrigent.
 *
 * Même méthode de pose que `2026_12_27_000893` (copiée : une migration jouée ne se modifie pas), où chaque choix est expliqué :
 * `CONCURRENTLY` sauf vieille transaction ouverte, index invalide retiré ou reconstruit sur place, reprise en relançant.
 * Deux différences, car la table pèse 9 Go et la pose SANS `CONCURRENTLY` la relit en entier, écritures bloquées :
 *  - elle est bornée à 3 s d'attente (`$attenteCourte`) puis 10 s de pose (`$poseMax`) : moins, ensemble, que les 15 s accordées à une
 *    écriture de l'écran (`statement_timeout_web_ms`), donc personne ne reçoit d'erreur. Mesuré : 2 à 5 s table en mémoire, 11 s sur un
 *    disque rapide et froid, 48 s à 200 Mo/s. Une borne qui passerait partout bloquerait les écritures près d'une minute ;
 *  - délai dépassé : le déploiement CONTINUE sans l'index ni les statistiques. Les listes savent s'en passer (`LectureParIndex::pret`), c'est écrit au
 *    journal, et `php artisan crm:listes:poser-index` rejoue cette pose plus tard. Toute autre erreur arrête la migration.
 *
 * Un nettoyage automatique de la base (`VACUUM`) n'est pas une vieille transaction : `CONCURRENTLY` ne l'attend pas.
 * `CREATE STATISTICS` et `ANALYZE` ne bloquent ni lecture ni écriture, et n'attendent pas les vieilles transactions.
 * PUREMENT ADDITIVE : aucune donnée touchée ; `down()` ne retire que ces index et ces statistiques.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    /** Durée maximale d'un `ANALYZE` : il ne bloque personne. */
    private const RELEVE_MAX = '5min';

    /** Attente de la pose `CONCURRENTLY`. Publiques, ces quatre durées ne sont raccourcies que par les essais. */
    public string $attente = '8min';

    /** Attente d'un verrou par la pose sans `CONCURRENTLY` et par le retrait d'un index invalide. */
    public string $attenteCourte = '3s';

    /** Durée maximale d'une pose qui bloque les écritures. */
    public string $poseMax = '10s';

    /** Âge, en secondes, à partir duquel une transaction ouverte fait renoncer à `CONCURRENTLY`. */
    public int $vieille = 60;

    /** @var array<string, array{0: string, 1: string}> nom => [table, définition] */
    private const INDEX = [
        'idx_companies_ws_note_id' => [
            'companies',
            'companies (workspace_id, quality_score DESC, id DESC) INCLUDE (insee_ferme_le) WHERE deleted_at IS NULL',
        ],
        'idx_companies_fermees_couvrant' => [
            'companies',
            'companies (id) INCLUDE (workspace_id, deleted_at, size_category, sector_main, relation_type, lifecycle_stage, enriched_at) WHERE insee_ferme_le IS NOT NULL',
        ],
    ];

    /** @var array<string, array{0: string, 1: string}> nom => [table, expression] */
    private const STATISTIQUES = [
        'st_companies_espace' => ['companies', '(workspace_id::text)'],
        'st_contacts_espace' => ['contacts', '(workspace_id::text)'],
        'st_company_tag_espace' => ['company_tag', '(workspace_id::text)'],
        'st_contacts_refus_telephone' => ['contacts', "(COALESCE(metadata ->> 'telephone_ecarte_le', metadata ->> 'opposition_presse_le'))"],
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
        $complet = true;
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
                    // Déjà là et valide : rien à demander, pas même le verrou qu'une vieille transaction refuserait.
                    $aPoser = $invalide === null || ((bool) $invalide->invalide && $this->retirerInvalide($nom));
                    if ($aPoser) {
                        $this->poser($nom, $definition);
                    }
                } catch (QueryException $e) {
                    // La transaction qui a fait attendre peut s'être ouverte APRÈS le premier relevé.
                    $this->direLesTransactionsLongues($nom);
                    // Attente (55P03) ou pose (57014) trop longue : sans l'index. Dans une transaction, elle est perdue : on lève.
                    $code = (string) ($e->errorInfo[0] ?? '');
                    if (DB::transactionLevel() !== 0 || ! in_array($code, ['55P03', '57014'], true)) {
                        throw $e;
                    }
                    $this->direNonPose($nom, $code);
                    $complet = false;

                    continue;
                }
                // Connexion coupée pendant la pose : Laravel rejoue l'instruction, IF NOT EXISTS trouve l'index invalide et passe.
                if (! (bool) DB::scalar('SELECT indisvalid FROM pg_index WHERE indexrelid = to_regclass(?)', [$nom])) {
                    $this->direNonPose($nom, 'invalide');
                    $complet = false;

                    continue;
                }
                // `indcheckxmin` seul ne dit rien : il reste vrai pour toujours. La règle exacte est celle des listes.
                if (! LectureParIndex::pret($nom)) {
                    echo "  [{$nom}] posé et valide, PAS ENCORE UTILISABLE : PostgreSQL s'en servira à la fin des transactions déjà ouvertes." . PHP_EOL;
                    $complet = false;
                }
            }
            if ($complet) {
                $this->poserStatistiques();
            } else {
                echo '  statistiques NON POSÉES : elles attendent que les deux index servent. À poser plus tard : php artisan crm:listes:poser-index' . PHP_EOL;
            }
        } finally {
            DB::statement('RESET lock_timeout');
        }
    }

    private function direNonPose(string $nom, string $raison): void
    {
        echo "  [{$nom}] NON POSÉ ({$raison}). Les écrans restent justes, seulement plus lents. À rattraper quand les longues tâches sont finies : php artisan crm:listes:poser-index" . PHP_EOL;
    }

    /**
     * Créées, elles sont vides jusqu'au prochain `ANALYZE`, donc sans effet. S'il échoue ici (délai, verrou), les lectures restent justes,
     * seulement plus lentes : c'est écrit au journal, les autres tables sont relevées et le déploiement continue.
     */
    private function poserStatistiques(): void
    {
        $tables = [];
        foreach (self::STATISTIQUES as $nom => [$table, $expression]) {
            if (Schema::hasTable($table)) {
                DB::statement('CREATE STATISTICS IF NOT EXISTS ' . $nom . ' ON ' . $expression . ' FROM ' . $table);
                $tables[$table] = true;
            }
        }
        foreach (array_keys($tables) as $table) {
            $relever = fn () => $this->sousDelaisCourts(static fn () => DB::statement('ANALYZE ' . $table), self::RELEVE_MAX);
            try {
                // Dans une transaction (filet NR-17), un point de reprise : l'échec ne l'annule pas.
                DB::transactionLevel() === 0 ? $relever() : DB::transaction($relever);
            } catch (QueryException $e) {
                echo "  statistiques de {$table} non relevées (" . ($e->errorInfo[0] ?? '?') . ") : à refaire par « ANALYZE {$table} »." . PHP_EOL;
            }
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

    private function sousDelaisCourts(Closure $corps, ?string $duree = null): void
    {
        DB::statement("SET lock_timeout = '" . $this->attenteCourte . "'");
        DB::statement("SET statement_timeout = '" . ($duree ?? $this->poseMax) . "'");
        try {
            $corps();
        } finally {
            DB::statement('RESET statement_timeout');
            DB::statement("SET lock_timeout = '" . $this->attente . "'");
        }
    }

    /**
     * Une transaction ouverte depuis plus de `$vieille` secondes, dans cette base ? Toujours faux dans une transaction (filet NR-17).
     * Un `VACUUM` automatique n'en est pas une : `CONCURRENTLY` ne l'attend pas. `VACUUM ANALYZE` et `ANALYZE`, eux, tiennent un instantané.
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
                   AND (backend_type = 'autovacuum worker' AND query LIKE 'autovacuum: VACUUM%' AND query NOT LIKE 'autovacuum: VACUUM ANALYZE%') IS NOT TRUE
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
                   EXISTS (SELECT 1 FROM pg_locks l WHERE l.pid = a.pid AND l.relation = to_regclass('companies')) AS tient_companies
              FROM pg_stat_activity a
             WHERE a.datname = current_database() AND a.pid <> pg_backend_pid()
               AND a.xact_start < now() - interval '5 seconds'
             ORDER BY a.xact_start
             LIMIT 10
        SQL);
        foreach ($lignes as $l) {
            echo "  [{$nom}] transaction ouverte depuis {$l->age} s : {$l->genre}, {$l->etat}, {$l->ordre}, verrou sur companies : " . ($l->tient_companies ? 'oui' : 'non') . PHP_EOL;
        }
    }

    public function down(): void
    {
        DB::statement("SET lock_timeout = '30s'");
        try {
            foreach (array_keys(self::STATISTIQUES) as $nom) {
                DB::statement('DROP STATISTICS IF EXISTS ' . $nom);
            }
            foreach (array_keys(self::INDEX) as $nom) {
                DB::statement('DROP INDEX' . self::concurremment() . ' IF EXISTS ' . $nom);
            }
        } finally {
            DB::statement('RESET lock_timeout');
        }
    }
};
