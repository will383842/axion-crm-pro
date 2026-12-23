<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * V2-04 (suites) — deux index partiels pour la recherche d'un numéro PAR VALEUR (`NumeroOppose`, à chaque fiche collectée) : valeurs vues
 * et historique. AJOUT D'INDEX SEUL, aucune donnée touchée.
 * Patron de 2026_12_22_000300 : CONCURRENTLY seulement hors transaction (en test, tout tourne dans la transaction de RefreshDatabase,
 * index simple). Un index laissé INVALIDE par une création interrompue est supprimé (lui seul) puis recréé.
 * `up()` rejouable (IF NOT EXISTS) ; `down()` réel : il ne retire que ces deux index.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const INDEX = [
        'commerciaux_collectes_valeurs_par_telephone' => "commerciaux_collectes_valeurs (workspace_id, valeur) WHERE champ = 'telephone'",
        'commerciaux_collectes_historique_par_telephone' => "commerciaux_collectes_historique (workspace_id, valeur) WHERE champ = 'telephone'",
    ];

    public function up(): void
    {
        $concurrement = $this->concurrement();
        foreach (self::INDEX as $nom => $definition) {
            $invalide = DB::selectOne(
                'SELECT 1 AS e FROM pg_index i JOIN pg_class c ON c.oid = i.indexrelid JOIN pg_namespace n ON n.oid = c.relnamespace
                 WHERE c.relname = ? AND n.nspname = ? AND NOT i.indisvalid',
                [$nom, 'public'],
            );
            if ($invalide !== null) {
                DB::unprepared("DROP INDEX{$concurrement} IF EXISTS public.{$nom}");
            }
            DB::unprepared("CREATE INDEX{$concurrement} IF NOT EXISTS {$nom} ON public.{$definition}");
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::INDEX) as $nom) {
            DB::unprepared("DROP INDEX{$this->concurrement()} IF EXISTS public.{$nom}");
        }
    }

    private function concurrement(): string
    {
        return DB::transactionLevel() === 0 ? ' CONCURRENTLY' : '';
    }
};
