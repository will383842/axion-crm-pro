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
 * `CONCURRENTLY`, hors transaction : aucune écriture bloquée. Un index INVALIDE de ce nom est retiré puis reconstruit.
 * L'attente est longue (`ATTENTE`) : la pose attend la fin des transactions déjà ouvertes, et une tâche de fond peut
 * dépasser 30 s (deux déploiements arrêtés le 27/12). Elle ne bloque ni lecture ni écriture pendant ce temps.
 * PUREMENT ADDITIVE : aucune donnée touchée ; `down()` ne retire que ces deux index.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const ATTENTE = '8min';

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

    /** `CONCURRENTLY` est refusé dans une transaction : le filet NR-17 rejoue up()/down() dans celle du test. */
    private static function concurremment(): string
    {
        return DB::transactionLevel() === 0 ? ' CONCURRENTLY' : '';
    }

    public function up(): void
    {
        DB::statement("SET lock_timeout = '" . self::ATTENTE . "'");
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
                    if ($invalide !== null && (bool) $invalide->invalide) {
                        DB::statement('DROP INDEX' . self::concurremment() . ' IF EXISTS ' . $nom);
                    }
                    DB::statement('CREATE INDEX' . self::concurremment() . ' IF NOT EXISTS ' . $nom . ' ON ' . $definition);
                } catch (QueryException $e) {
                    // La transaction qui a fait attendre peut s'être ouverte APRÈS le premier relevé.
                    $this->direLesTransactionsLongues($nom);
                    throw $e;
                }
                // Connexion coupée pendant la pose : Laravel rejoue l'instruction, IF NOT EXISTS trouve l'index invalide et passe.
                $pose = DB::selectOne('SELECT indisvalid AS ok FROM pg_index WHERE indexrelid = to_regclass(?)', [$nom]);
                if ($pose === null || ! (bool) $pose->ok) {
                    throw new RuntimeException($nom . ' est INVALIDE : relancer la migration.');
                }
            }
        } finally {
            DB::statement('RESET lock_timeout');
        }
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
