<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Les faits datés d'une fiche (historique, départs, inscriptions) n'avaient pas d'index par contact : la préparation
 * mensuelle, par tranches, relirait chaque table en entier à chaque tranche. PUREMENT ADDITIVE.
 * `CONCURRENTLY` hors transaction (le filet NR-17 rejoue up()/down() dans la sienne).
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const INDEX = [
        'idx_activities_contact' => 'activities (workspace_id, contact_id) WHERE contact_id IS NOT NULL',
        'idx_envoi_registre_contact' => 'envoi_registre_envois (workspace_id, contact_id) WHERE contact_id IS NOT NULL',
        'idx_envoi_inscriptions_contact' => 'envoi_inscriptions (workspace_id, contact_id)',
    ];

    public function up(): void
    {
        DB::statement("SET lock_timeout = '8min'");
        try {
            foreach (self::INDEX as $nom => $definition) {
                // Une pose interrompue laisse un index invalide que IF NOT EXISTS garderait : il est retiré avant.
                $invalide = DB::selectOne('SELECT 1 AS e FROM pg_index WHERE indexrelid = to_regclass(?) AND NOT indisvalid', [$nom]);
                if ($invalide !== null) {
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
        foreach (array_keys(self::INDEX) as $nom) {
            DB::statement('DROP INDEX' . self::concurremment() . ' IF EXISTS ' . $nom);
        }
    }

    /** @phpstan-impure */
    private static function concurremment(): string
    {
        return DB::transactionLevel() === 0 ? ' CONCURRENTLY' : '';
    }
};
