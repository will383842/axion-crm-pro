<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * V2-26m — la portée « reseau » (réseau d'apporteurs, ADR V2-18) entre dans les CHECK de
 * `opt_out.scope` et de `crm_outbound_events.scope`. MIGRATION SEULE : aucun code ne l'écrit encore.
 *
 * ELARGISSEMENT seulement : les portées déjà admises le restent (`business`, `vivier`, `lettre` pour
 * opt_out ; `business`, `vivier` pour crm_outbound_events). Aucune ligne n'est lue, modifiée ni effacée.
 * Rejouable (DROP CONSTRAINT IF EXISTS puis ADD).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE opt_out DROP CONSTRAINT IF EXISTS opt_out_scope_check');
        DB::statement("ALTER TABLE opt_out ADD CONSTRAINT opt_out_scope_check CHECK (scope IN ('business', 'vivier', 'lettre', 'reseau'))");

        DB::statement('ALTER TABLE crm_outbound_events DROP CONSTRAINT IF EXISTS crm_outbound_events_scope_check');
        DB::statement("ALTER TABLE crm_outbound_events ADD CONSTRAINT crm_outbound_events_scope_check CHECK (scope IN ('business', 'vivier', 'reseau'))");
    }

    /**
     * Rétrécit les CHECK, mais REFUSE si une ligne de portée « reseau » existe : une opposition ou un événement
     * déjà consigné ne se requalifie ni ne s'efface (trace d'une volonté).
     */
    public function down(): void
    {
        $restantes = (int) DB::table('opt_out')->where('scope', 'reseau')->count()
            + (int) DB::table('crm_outbound_events')->where('scope', 'reseau')->count();
        if ($restantes > 0) {
            throw new RuntimeException("Retour arrière refusé : {$restantes} ligne(s) de portée « reseau » sont consignées.");
        }

        DB::statement('ALTER TABLE opt_out DROP CONSTRAINT IF EXISTS opt_out_scope_check');
        DB::statement("ALTER TABLE opt_out ADD CONSTRAINT opt_out_scope_check CHECK (scope IN ('business', 'vivier', 'lettre'))");

        DB::statement('ALTER TABLE crm_outbound_events DROP CONSTRAINT IF EXISTS crm_outbound_events_scope_check');
        DB::statement("ALTER TABLE crm_outbound_events ADD CONSTRAINT crm_outbound_events_scope_check CHECK (scope IN ('business', 'vivier'))");
    }
};
