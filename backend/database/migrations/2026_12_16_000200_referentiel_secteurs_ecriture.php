<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * V2-05b — l'écran Réglages > Secteurs écrit dans `referentiel_secteurs`.
 * ADDITIF : le rôle applicatif reçoit INSERT et UPDATE limité aux colonnes (libelle, actif, ordre) — jamais
 * `code` — sans DELETE ni TRUNCATE (déjà refusés par déclencheur) ; la RLS forcée reçoit ses deux policies
 * d'écriture. Un déclencheur refuse en plus de changer `code` et de désactiver `non_classe` (repli du classement),
 * même pour un autre rôle. `down()` retire le tout (retour réel, NR-17).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('DROP POLICY IF EXISTS referentiel_secteurs_ajout ON referentiel_secteurs');
        DB::statement('CREATE POLICY referentiel_secteurs_ajout ON referentiel_secteurs FOR INSERT WITH CHECK (true)');
        DB::statement('DROP POLICY IF EXISTS referentiel_secteurs_modification ON referentiel_secteurs');
        DB::statement('CREATE POLICY referentiel_secteurs_modification ON referentiel_secteurs FOR UPDATE USING (true) WITH CHECK (true)');

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION referentiel_secteurs_garde_modification() RETURNS trigger AS $f$
            BEGIN
                IF NEW.code IS DISTINCT FROM OLD.code THEN
                    RAISE EXCEPTION 'referentiel_secteurs : le code ne change jamais (%)', OLD.code;
                END IF;
                IF OLD.code = 'non_classe' AND NEW.actif IS DISTINCT FROM true THEN
                    RAISE EXCEPTION 'referentiel_secteurs : non_classe reste toujours actif (repli du classement)';
                END IF;
                RETURN NEW;
            END $f$ LANGUAGE plpgsql SET search_path = pg_catalog, public, pg_temp
            SQL);
        DB::statement('DROP TRIGGER IF EXISTS referentiel_secteurs_garde_modification ON referentiel_secteurs');
        DB::statement('CREATE TRIGGER referentiel_secteurs_garde_modification BEFORE UPDATE ON referentiel_secteurs FOR EACH ROW EXECUTE FUNCTION referentiel_secteurs_garde_modification()');

        $role = $this->roleApplicatif();
        if ($role !== null) {
            DB::statement('REVOKE UPDATE ON public.referentiel_secteurs FROM ' . $role);
            DB::statement('GRANT INSERT ON public.referentiel_secteurs TO ' . $role);
            DB::statement('GRANT UPDATE (libelle, actif, ordre) ON public.referentiel_secteurs TO ' . $role);
        }
    }

    public function down(): void
    {
        $role = $this->roleApplicatif();
        if ($role !== null) {
            DB::statement('REVOKE INSERT, UPDATE ON public.referentiel_secteurs FROM ' . $role);
        }
        DB::statement('DROP TRIGGER IF EXISTS referentiel_secteurs_garde_modification ON referentiel_secteurs');
        DB::statement('DROP FUNCTION IF EXISTS referentiel_secteurs_garde_modification()');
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
