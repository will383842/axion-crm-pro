<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * CRM v2 · Lot 8 · L8-05 — `users.sessions_valides_depuis` : instant avant lequel toute session ou jeton est refusé.
 *
 * NULL = aucun effet (comportement d'avant). AJOUT SEUL : aucune ligne n'est lue ni modifiée.
 * up() rejouable (`IF NOT EXISTS`). down() INERTE par conception : jamais de `DROP COLUMN`
 * (règle 1 et CLAUDE.md) ; le fichier figure dans `NR17_RETOUR_INERTE_VOULU`.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('users')) {
            return;
        }

        DB::statement('ALTER TABLE users ADD COLUMN IF NOT EXISTS sessions_valides_depuis TIMESTAMPTZ NULL');
    }

    public function down(): void
    {
        // Inerte voulu : on ne retire jamais une colonne.
    }
};
