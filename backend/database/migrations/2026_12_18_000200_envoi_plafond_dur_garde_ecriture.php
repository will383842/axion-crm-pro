<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * ENV-PLAFOND — « posée par le seul responsable » GARANTI EN BASE. AJOUT SEUL.
 *
 * Le rôle applicatif a INSERT/UPDATE sur `envoi_reglages` (clés `regles.*`). Un trigger BEFORE INSERT OR UPDATE refuse donc toute
 * écriture de la clé `plafond.dur_max` (ou son renommage vers cette clé) quand `current_user` est le rôle applicatif : seule une
 * connexion propriétaire (configuration, hors application) peut la poser. Aucune ligne existante n'est modifiée. down() inerte.
 */
return new class extends Migration
{
    public function up(): void
    {
        $nom = (string) config('database.connections.pgsql_app.username', 'axion_app');
        $role = $nom !== '' ? DB::selectOne('SELECT 1 AS e FROM pg_roles WHERE rolname = ?', [$nom]) : null;
        $cible = $role !== null ? str_replace("'", "''", $nom) : '';

        // Rôle applicatif absent : cible vide, le trigger ne refuse personne (rien à garder).
        DB::unprepared(<<<SQL
            CREATE OR REPLACE FUNCTION envoi_reglages_garde_plafond_dur() RETURNS trigger AS \$f\$
            BEGIN
                IF NEW.cle = 'plafond.dur_max' AND current_user = '{$cible}' THEN
                    RAISE EXCEPTION 'plafond.dur_max : réglage posé par le seul responsable du projet (écriture applicative refusée)'
                        USING ERRCODE = 'insufficient_privilege';
                END IF;
                RETURN NEW;
            END;
            \$f\$ LANGUAGE plpgsql;
            DROP TRIGGER IF EXISTS envoi_reglages_garde_plafond_dur ON public.envoi_reglages;
            CREATE TRIGGER envoi_reglages_garde_plafond_dur BEFORE INSERT OR UPDATE ON public.envoi_reglages
                FOR EACH ROW EXECUTE FUNCTION envoi_reglages_garde_plafond_dur();
        SQL);
    }

    /** Retour arrière INERTE : le trigger est conservé. */
    public function down(): void {}
};
