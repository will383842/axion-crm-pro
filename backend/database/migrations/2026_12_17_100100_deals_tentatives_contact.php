<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * V4-25 — champs de suivi des tentatives de contact sur `deals` (affaires).
 * MIGRATION SEULE : rien ne les lit ni ne les écrit encore. ADDITIVE et REJOUABLE : ADD COLUMN IF NOT EXISTS,
 * aucune donnée touchée, aucune ligne créée (le compteur prend la valeur constante 0 : pas de réécriture de table).
 *
 * - `nb_tentatives_contact`        : nombre de tentatives (0 à 1000).
 * - `derniere_tentative_le`        : date de la dernière tentative.
 * - `derniere_tentative_canal`     : email | telephone | sms | autre (le suivi note une tentative, il n'en déclenche aucune).
 * - `derniere_tentative_resultat`  : sans_reponse | message_laisse | repondu | refus | coordonnee_invalide.
 * - `prochaine_relance_le`         : date de la prochaine relance prévue.
 * La RLS et les droits de `deals` (niveau table) couvrent les nouvelles colonnes.
 */
return new class extends Migration
{
    private const COLONNES = ['nb_tentatives_contact', 'derniere_tentative_le', 'derniere_tentative_canal', 'derniere_tentative_resultat', 'prochaine_relance_le'];

    public function up(): void
    {
        if (! Schema::hasTable('deals')) {
            return;
        }

        DB::statement("SET LOCAL lock_timeout = '5s'");
        DB::statement('ALTER TABLE deals ADD COLUMN IF NOT EXISTS nb_tentatives_contact INTEGER NOT NULL DEFAULT 0');
        DB::statement('ALTER TABLE deals ADD COLUMN IF NOT EXISTS derniere_tentative_le TIMESTAMPTZ');
        DB::statement('ALTER TABLE deals ADD COLUMN IF NOT EXISTS derniere_tentative_canal TEXT');
        DB::statement('ALTER TABLE deals ADD COLUMN IF NOT EXISTS derniere_tentative_resultat TEXT');
        DB::statement('ALTER TABLE deals ADD COLUMN IF NOT EXISTS prochaine_relance_le TIMESTAMPTZ');

        DB::statement('ALTER TABLE deals DROP CONSTRAINT IF EXISTS deals_tentatives_nombre');
        DB::statement('ALTER TABLE deals ADD CONSTRAINT deals_tentatives_nombre CHECK (nb_tentatives_contact BETWEEN 0 AND 1000) NOT VALID');
        DB::statement('ALTER TABLE deals VALIDATE CONSTRAINT deals_tentatives_nombre');

        DB::statement('ALTER TABLE deals DROP CONSTRAINT IF EXISTS deals_tentatives_canal');
        DB::statement("ALTER TABLE deals ADD CONSTRAINT deals_tentatives_canal
            CHECK (derniere_tentative_canal IS NULL OR derniere_tentative_canal IN ('email','telephone','sms','autre')) NOT VALID");
        DB::statement('ALTER TABLE deals VALIDATE CONSTRAINT deals_tentatives_canal');

        DB::statement('ALTER TABLE deals DROP CONSTRAINT IF EXISTS deals_tentatives_resultat');
        DB::statement("ALTER TABLE deals ADD CONSTRAINT deals_tentatives_resultat
            CHECK (derniere_tentative_resultat IS NULL OR derniere_tentative_resultat IN ('sans_reponse','message_laisse','repondu','refus','coordonnee_invalide')) NOT VALID");
        DB::statement('ALTER TABLE deals VALIDATE CONSTRAINT deals_tentatives_resultat');
    }

    /** Retire contraintes et colonnes SEULEMENT si aucune affaire ne porte de suivi posé ; sinon INERTE (aucune perte). */
    public function down(): void
    {
        if (! Schema::hasTable('deals') || ! Schema::hasColumns('deals', self::COLONNES)) {
            return;
        }

        $utilisee = DB::selectOne(
            'SELECT EXISTS (SELECT 1 FROM deals WHERE nb_tentatives_contact <> 0 OR derniere_tentative_le IS NOT NULL
                OR derniere_tentative_canal IS NOT NULL OR derniere_tentative_resultat IS NOT NULL OR prochaine_relance_le IS NOT NULL) AS u',
        );
        if ((bool) $utilisee->u) {
            return;
        }

        DB::statement("SET LOCAL lock_timeout = '5s'");
        foreach (['deals_tentatives_nombre', 'deals_tentatives_canal', 'deals_tentatives_resultat'] as $c) {
            DB::statement("ALTER TABLE deals DROP CONSTRAINT IF EXISTS {$c}");
        }
        foreach (self::COLONNES as $col) {
            DB::statement("ALTER TABLE deals DROP COLUMN IF EXISTS {$col}");
        }
    }
};
