<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * V2-29 — la mini-outbox accepte le type `reseau_apporteur_changed` (retour CRM → console, abonnement à la
 * lettre réseau). AJOUT SEUL : la contrainte CHECK est élargie (les 3 types existants restent), aucune ligne
 * n'est lue, modifiée ni effacée. `down()` inerte : retirer le type casserait les lignes déjà écrites.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE crm_outbound_events DROP CONSTRAINT IF EXISTS crm_outbound_events_event_type_check');
        DB::statement("ALTER TABLE crm_outbound_events ADD CONSTRAINT crm_outbound_events_event_type_check CHECK (event_type IN ('consent_optout', 'consent_optin', 'erasure', 'reseau_apporteur_changed'))");
    }

    public function down(): void
    {
        // Volontairement vide.
    }
};
