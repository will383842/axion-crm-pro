<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * La demande d'un passage CONTINU de `crm:entreprises:verifier-sites` doit
 * survivre à la recréation des conteneurs : elle vit en base, sur sa propre
 * ligne de `curseurs_traitements` (options, compteurs, active ou non). Aucune
 * donnée personnelle. Colonne ajoutée, nullable : rien n'est réécrit ; les
 * droits et la sécurité par espace de la table s'appliquent à elle.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("SET LOCAL lock_timeout = '30s'");
        DB::statement('ALTER TABLE curseurs_traitements ADD COLUMN IF NOT EXISTS demande JSONB');
    }

    public function down(): void
    {
        DB::statement("SET LOCAL lock_timeout = '30s'");
        DB::statement('ALTER TABLE curseurs_traitements DROP COLUMN IF EXISTS demande');
    }
};
