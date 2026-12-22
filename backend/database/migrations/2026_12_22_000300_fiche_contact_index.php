<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * CRM v2 lot 3, F1 — quatre index pour la fiche contact (lectures par contact / par personne). AJOUT D'INDEX SEUL, aucune donnée touchée.
 * Patron de 2026_12_04_000040 : CONCURRENTLY seulement hors transaction (en test, tout tourne dans la transaction de RefreshDatabase,
 * index simple). Un index laissé INVALIDE par une création interrompue est supprimé (lui seul) puis recréé.
 * `up()` rejouable (IF NOT EXISTS) ; `down()` réel : il ne retire que ces quatre index.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const INDEX = [
        'idx_envoi_inscriptions_contact_hist' => 'envoi_inscriptions (workspace_id, contact_id, inscrite_le DESC)',
        'idx_envoi_inscriptions_personne_hist' => 'envoi_inscriptions (workspace_id, personne_id) WHERE personne_id IS NOT NULL',
        'idx_envoi_rep_class_contact' => 'envoi_reponses_classements (workspace_id, contact_id) WHERE contact_id IS NOT NULL',
        'idx_activities_person_chrono' => 'activities (workspace_id, person_key, occurred_at DESC, id DESC) WHERE person_key IS NOT NULL',
    ];

    public function up(): void
    {
        $horsTransaction = DB::transactionLevel() === 0;
        $concurrement = $horsTransaction ? ' CONCURRENTLY' : '';
        foreach (self::INDEX as $nom => $definition) {
            $invalide = DB::selectOne(
                'SELECT 1 AS e FROM pg_index i JOIN pg_class c ON c.oid = i.indexrelid JOIN pg_namespace n ON n.oid = c.relnamespace
                 WHERE c.relname = ? AND n.nspname = ? AND NOT i.indisvalid',
                [$nom, 'public'],
            );
            if ($invalide !== null) {
                DB::unprepared("DROP INDEX{$concurrement} IF EXISTS public.{$nom}");
            }
            DB::unprepared("CREATE INDEX{$concurrement} IF NOT EXISTS {$nom} ON {$definition}");
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::INDEX) as $nom) {
            DB::unprepared("DROP INDEX IF EXISTS public.{$nom}");
        }
    }
};
