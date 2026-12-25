<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * EM-12 — une IP d'envoi n'appartient qu'à UN espace. AJOUT SEUL : une fonction, aucune table ni colonne, aucune ligne lue ou changée ici.
 * La RLS cache à un espace les IP des autres : seule une fonction `SECURITY DEFINER` peut répondre « déjà prise ailleurs ». Elle ne rend que
 * vrai ou faux, jamais l'autre espace, et retient l'IP (verrou de transaction) pour que deux espaces ne l'inscrivent pas en même temps.
 * Une IP mise hors service compte encore : sa ligne reste à l'espace qui l'a inscrite. Si le rôle propriétaire subit la RLS, la fonction
 * ne verrait rien : elle refuse au lieu de répondre faux. `down()` inerte.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION envoi_ip_d_un_autre_espace(p_ws UUID, p_ref TEXT) RETURNS boolean AS $f$
            BEGIN
                IF p_ws::TEXT IS DISTINCT FROM NULLIF(current_setting('app.current_workspace_id', true), '') THEN
                    RAISE EXCEPTION 'envoi_ips : espace différent du contexte courant (ou aucun contexte), lecture refusée';
                END IF;
                IF row_security_active('public.envoi_ips') THEN
                    RAISE EXCEPTION 'envoi_ips : le rôle propriétaire ne voit pas tous les espaces, réponse impossible';
                END IF;
                PERFORM pg_advisory_xact_lock(hashtextextended('envoi_ips|' || p_ref, 0));
                RETURN EXISTS (SELECT 1 FROM public.envoi_ips WHERE ref = p_ref AND workspace_id <> p_ws);
            END $f$ LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public;
            REVOKE ALL ON FUNCTION envoi_ip_d_un_autre_espace(UUID, TEXT) FROM PUBLIC;
        SQL);

        $nom = (string) config('database.connections.pgsql_app.username', 'axion_app');
        if ($nom !== '' && DB::selectOne('SELECT 1 AS e FROM pg_roles WHERE rolname = ?', [$nom]) !== null) {
            DB::statement('GRANT EXECUTE ON FUNCTION public.envoi_ip_d_un_autre_espace(UUID, TEXT) TO "' . str_replace('"', '""', $nom) . '"');
        }
    }

    /** Retour arrière INERTE : retirer la fonction laisserait deux espaces inscrire la même IP. */
    public function down(): void {}
};
