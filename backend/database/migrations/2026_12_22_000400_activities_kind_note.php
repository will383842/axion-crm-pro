<?php

use App\Crm\Taxonomy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * CRM v2 lot 3, F10 — `note` rejoint la liste fermée `activities_kind_check` (notes internes de la fiche contact).
 * Le CHECK est reconstruit depuis `Taxonomy::ACTIVITY_KINDS`, posé `NOT VALID` : la relecture d'`activities` n'a pas lieu ici
 * (verrou exclusif trop long) ; `2026_12_22_000410` le valide hors transaction. Ajout seul : aucune ligne n'est touchée.
 * `up()` rejouable. `down()` INERTE par conception : reposer l'ancienne liste échouerait dès qu'une ligne `note` existe,
 * ou obligerait à réécrire des lignes (liste fermée NR17_RETOUR_INERTE_VOULU).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("SET LOCAL lock_timeout = '30s'");
        DB::statement('ALTER TABLE activities DROP CONSTRAINT IF EXISTS activities_kind_check');
        DB::statement(
            'ALTER TABLE activities ADD CONSTRAINT activities_kind_check
             CHECK (kind IS NULL OR kind IN (' . Taxonomy::sqlList(Taxonomy::ACTIVITY_KINDS) . ')) NOT VALID',
        );
    }

    public function down(): void {}
};
