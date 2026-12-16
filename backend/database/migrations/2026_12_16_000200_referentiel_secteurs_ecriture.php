<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * V2-05b — l'écran Réglages > Secteurs écrit dans `referentiel_secteurs`.
 * ADDITIF : le rôle applicatif reçoit INSERT et UPDATE (jamais DELETE ni TRUNCATE, déjà refusés par
 * déclencheur) et la RLS forcée reçoit ses deux policies d'écriture. `down()` les retire (retour réel).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('DROP POLICY IF EXISTS referentiel_secteurs_ajout ON referentiel_secteurs');
        DB::statement('CREATE POLICY referentiel_secteurs_ajout ON referentiel_secteurs FOR INSERT WITH CHECK (true)');
        DB::statement('DROP POLICY IF EXISTS referentiel_secteurs_modification ON referentiel_secteurs');
        DB::statement('CREATE POLICY referentiel_secteurs_modification ON referentiel_secteurs FOR UPDATE USING (true) WITH CHECK (true)');

        $role = $this->roleApplicatif();
        if ($role !== null) {
            DB::statement('GRANT INSERT, UPDATE ON public.referentiel_secteurs TO ' . $role);
        }
    }

    public function down(): void
    {
        $role = $this->roleApplicatif();
        if ($role !== null) {
            DB::statement('REVOKE INSERT, UPDATE ON public.referentiel_secteurs FROM ' . $role);
        }
        DB::statement('DROP POLICY IF EXISTS referentiel_secteurs_modification ON referentiel_secteurs');
        DB::statement('DROP POLICY IF EXISTS referentiel_secteurs_ajout ON referentiel_secteurs');
    }

    private function roleApplicatif(): ?string
    {
        $nom = (string) config('database.connections.pgsql_app.username', 'axion_app');
        if ($nom === '' || DB::selectOne('SELECT 1 AS e FROM pg_roles WHERE rolname = ?', [$nom]) === null) {
            return null;
        }

        return '"' . str_replace('"', '""', $nom) . '"';
    }
};
