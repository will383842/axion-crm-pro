<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Envoi E1b — index de l'équité entre séquences : le cycle lit les plus anciennes échéances de CHAQUE séquence. AJOUT D'INDEX SEUL, aucune donnée touchée.
 * Patron de 2026_12_22_000300 : CONCURRENTLY hors transaction (les écritures continuent) ; index simple dans une transaction (essais).
 * Un index de CE nom laissé INVALIDE par une création interrompue est supprimé (lui seul) puis recréé. `up()` rejouable ; `down()` ne retire que cet index.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const INDEX = 'idx_envoi_inscriptions_sequence_echeance';

    public function up(): void
    {
        $concurrent = $this->concurrent();
        $invalide = DB::selectOne(
            'SELECT 1 AS e FROM pg_index i JOIN pg_class c ON c.oid = i.indexrelid JOIN pg_namespace n ON n.oid = c.relnamespace
             WHERE c.relname = ? AND n.nspname = ? AND NOT i.indisvalid',
            [self::INDEX, 'public'],
        );
        if ($invalide !== null) {
            DB::unprepared("DROP INDEX{$concurrent} IF EXISTS public." . self::INDEX);
        }
        DB::unprepared("CREATE INDEX{$concurrent} IF NOT EXISTS " . self::INDEX . " ON public.envoi_inscriptions (workspace_id, sequence_id, prochaine_echeance, id)
            WHERE statut = 'active' AND population = 'entreprises'");
    }

    public function down(): void
    {
        DB::unprepared("DROP INDEX{$this->concurrent()} IF EXISTS public." . self::INDEX);
    }

    private function concurrent(): string
    {
        return DB::transactionLevel() === 0 ? ' CONCURRENTLY' : '';
    }
};
