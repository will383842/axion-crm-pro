<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * La population de chaque commune (elle classe les propositions de ville) et la
 * date de son dernier chargement (lue par `crm:communes:etat`).
 *
 * PUREMENT ADDITIVE : deux colonnes vides par défaut, sans réécriture de la
 * table. Elles se remplissent au chargement suivant.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE communes
                ADD COLUMN IF NOT EXISTS population INTEGER,
                ADD COLUMN IF NOT EXISTS chargee_le TIMESTAMPTZ;
        SQL);
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE communes DROP COLUMN IF EXISTS population, DROP COLUMN IF EXISTS chargee_le');
    }
};
