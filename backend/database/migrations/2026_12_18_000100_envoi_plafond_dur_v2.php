<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * ENV-PLAFOND — butée de plafond par espace et par jour, version 2. AJOUT SEUL : l'ancienne fonction
 * `envoi_compteur_espace_reserver` (butée fixe à 300) RESTE telle quelle et ne change pas.
 *
 * `envoi_compteur_espace_reserver_v2(p_ws, p_jour, p_plafond)` : mêmes refus que la v1 (espace différent du contexte, plafond
 * nul ou NULL => faux, rien d'écrit), mais la butée vaut LEAST(p_plafond, plafond dur de l'espace) où le plafond dur est lu dans
 * `envoi_reglages` (clé `plafond.dur_max`, filtre explicite sur l'espace). Absent, illisible, < 1 : 300 (le défaut, INCHANGÉ).
 * Jamais plus de 5000, quoi qu'écrive la ligne. La valeur n'est posée que par le responsable du projet, en configuration :
 * aucune route d'API, aucun code applicatif ne l'écrit (`DepotReglages::durcir` ne pose que `regles.*`).
 *
 * « Posée par le seul responsable » est en outre GARANTI EN BASE (ex-migration 000200, fusionnée ici : une seule migration par PR).
 * Le rôle applicatif a INSERT/UPDATE sur `envoi_reglages` (clés `regles.*`). Un trigger BEFORE INSERT OR UPDATE refuse donc toute
 * écriture de la clé `plafond.dur_max` (ou son renommage vers cette clé) quand `current_user` est le rôle applicatif : seule une
 * connexion propriétaire (configuration, hors application) peut la poser.
 * Aucune ligne existante n'est modifiée. down() inerte, up() rejouable (CREATE OR REPLACE, trigger reposé à l'identique).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION envoi_compteur_espace_reserver_v2(p_ws UUID, p_jour DATE, p_plafond INTEGER) RETURNS boolean AS $f$
            DECLARE
                v_dur INTEGER := 300;
                v_lu TEXT;
                v_max INTEGER;
                v_n INTEGER;
            BEGIN
                IF p_ws IS NULL OR p_jour IS NULL OR p_ws::TEXT IS DISTINCT FROM NULLIF(current_setting('app.current_workspace_id', true), '') THEN
                    RETURN false;
                END IF;
                IF p_plafond IS NULL OR p_plafond < 1 THEN
                    RETURN false;
                END IF;
                SELECT r.valeur INTO v_lu FROM public.envoi_reglages r WHERE r.workspace_id = p_ws AND r.cle = 'plafond.dur_max';
                IF v_lu IS NOT NULL AND v_lu ~ '^[0-9]{1,5}$' AND v_lu::INTEGER >= 1 THEN
                    v_dur := LEAST(v_lu::INTEGER, 5000);
                END IF;
                v_max := LEAST(p_plafond, v_dur);
                INSERT INTO public.envoi_compteur_espace AS c (workspace_id, jour, n)
                    VALUES (p_ws, p_jour, 1)
                    ON CONFLICT (workspace_id, jour) DO UPDATE SET n = c.n + 1 WHERE c.n < v_max
                    RETURNING c.n INTO v_n;
                RETURN v_n IS NOT NULL;
            END;
            $f$ LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public;
            REVOKE ALL ON FUNCTION envoi_compteur_espace_reserver_v2(UUID, DATE, INTEGER) FROM PUBLIC;
        SQL);

        $nom = (string) config('database.connections.pgsql_app.username', 'axion_app');
        if ($nom !== '' && DB::selectOne('SELECT 1 AS e FROM pg_roles WHERE rolname = ?', [$nom]) !== null) {
            $role = '"' . str_replace('"', '""', $nom) . '"';
            DB::statement('GRANT EXECUTE ON FUNCTION public.envoi_compteur_espace_reserver_v2(UUID, DATE, INTEGER) TO ' . $role);
        }

        $this->gardeEcriture($nom);
    }

    /** Trigger de garde : le rôle applicatif ne peut ni poser ni renommer vers `plafond.dur_max`. */
    private function gardeEcriture(string $nom): void
    {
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
            \$f\$ LANGUAGE plpgsql SET search_path = pg_catalog, public;
            DROP TRIGGER IF EXISTS envoi_reglages_garde_plafond_dur ON public.envoi_reglages;
            CREATE TRIGGER envoi_reglages_garde_plafond_dur BEFORE INSERT OR UPDATE ON public.envoi_reglages
                FOR EACH ROW EXECUTE FUNCTION envoi_reglages_garde_plafond_dur();
        SQL);
    }

    /** Retour arrière INERTE : la fonction et le trigger sont conservés (les retirer rouvrirait l'écriture applicative). */
    public function down(): void {}
};
