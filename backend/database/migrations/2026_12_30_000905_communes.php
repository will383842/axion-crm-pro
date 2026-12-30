<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Les communes : référentiel public, COMMUN à tous les espaces (aucune donnée
 * d'un espace, donc ni `workspace_id` ni sécurité par ligne). Il sert au
 * critère de segment « dans un rayon de … km » ; chargé par
 * `crm:communes:charger` (cf. `resources/referentiels/LISEZMOI.md`).
 *
 * PUREMENT ADDITIVE. Les droits du rôle applicatif viennent des privilèges par
 * défaut posés par `2026_08_14_000001_harden_workspace_isolation`.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE IF NOT EXISTS communes (
                code_insee       VARCHAR(5) PRIMARY KEY,
                nom              TEXT NOT NULL,
                nom_sans_accents TEXT NOT NULL,
                codes_postaux    TEXT[] NOT NULL DEFAULT '{}',
                departement      VARCHAR(3),
                region           VARCHAR(3),
                latitude         DOUBLE PRECISION NOT NULL,
                longitude        DOUBLE PRECISION NOT NULL
            );
        SQL);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE IF EXISTS communes');
    }
};
