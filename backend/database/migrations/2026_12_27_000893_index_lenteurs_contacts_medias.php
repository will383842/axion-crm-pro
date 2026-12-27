<?php

use Illuminate\Database\Migrations\Migration;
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
 * PUREMENT ADDITIVE : aucune donnée touchée ; `down()` ne retire que ces deux index.
 */
return new class extends Migration
{
    public $withinTransaction = false;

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
        DB::statement("SET lock_timeout = '30s'");
        try {
            foreach (self::INDEX as $nom => [$table, $definition]) {
                if (! Schema::hasTable($table)) {
                    continue;
                }
                $invalide = DB::selectOne(
                    'SELECT NOT i.indisvalid AS invalide FROM pg_index i JOIN pg_class c ON c.oid = i.indexrelid WHERE c.relname = ?',
                    [$nom],
                );
                if ($invalide !== null && (bool) $invalide->invalide) {
                    DB::statement('DROP INDEX' . self::concurremment() . ' IF EXISTS ' . $nom);
                }
                DB::statement('CREATE INDEX' . self::concurremment() . ' IF NOT EXISTS ' . $nom . ' ON ' . $definition);
            }
        } finally {
            DB::statement('RESET lock_timeout');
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
