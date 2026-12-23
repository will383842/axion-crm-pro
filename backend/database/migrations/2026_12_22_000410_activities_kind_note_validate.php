<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * CRM v2 lot 3, F10 — valide `activities_kind_check` posé `NOT VALID` par `2026_12_22_000400`.
 * Hors transaction : `VALIDATE` ne prend qu'un verrou SHARE UPDATE EXCLUSIVE (lectures et écritures continuent).
 * `up()` rejouable. `down()` INERTE (retirer la validation n'a aucun intérêt et rouvrirait la contrainte).
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        DB::statement("SET lock_timeout = '30s'");
        try {
            DB::statement('ALTER TABLE activities VALIDATE CONSTRAINT activities_kind_check');
        } finally {
            DB::statement('RESET lock_timeout');
        }
    }

    public function down(): void {}
};
