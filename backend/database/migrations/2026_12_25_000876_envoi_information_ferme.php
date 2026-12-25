<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * « Un message d'information est-il parti à cette adresse, dans UN espace quelconque, sans que la prospection soit encore ouverte ? »
 *
 * Lecture seule, tous espaces : le cloisonnement interdit de le savoir autrement qu'en changeant d'espace une fois par espace, à chaque envoi.
 * SECURITY DEFINER comme `ne_pas_demarcher_exclues` : elle ne reçoit que des empreintes et ne rend qu'un oui ou un non.
 *
 * Oui (fermé) : message parti ou d'issue inconnue sans preuve de livraison (`InformationDonnee` : `information_donnee`, sans rebond ensuite) ; ou livré
 * à une personne informée en retard (30 jours), 15 jours pleins de Paris pas encore passés. Date de collecte introuvable : tenue pour un retard.
 * Les nombres 30 et 15 sont ceux de `EnvoiAutorise`, l'espace de noms celui de `MessageInformation` (des tests croisent les deux).
 *
 * Aucune table touchée, aucun verrou sur une table.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.envoi_information_ferme(empreintes text[], maintenant timestamptz)
            RETURNS boolean
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, public
            AS $f$
                SELECT EXISTS (
                    SELECT 1
                      FROM public.workspaces w
                      JOIN public.envoi_inscriptions i ON i.workspace_id = w.id
                       AND i.sequence_id = public.uuid_generate_v5('6f0d1c52-3a0e-5b8b-9b0a-1e4c14a50005'::uuid, w.id::text)
                       AND i.empreinte_adresse = ANY (empreintes::bpchar[])
                      JOIN public.envoi_messages m ON m.inscription_id = i.id AND m.workspace_id = i.workspace_id
                      LEFT JOIN public.contacts c ON c.id = i.contact_id AND c.workspace_id = i.workspace_id
                      LEFT JOIN LATERAL (
                          SELECT ((j.details::jsonb ->> 'le')::timestamptz AT TIME ZONE 'Europe/Paris')::date AS le
                            FROM public.envoi_journal_commandes j
                           WHERE j.workspace_id = i.workspace_id AND j.commande = 'information_donnee'
                             AND j.jour >= (m.cree_le - interval '1 day')::date AND j.cle_idempotence = 'seq-' || i.id || '-' || m.etape
                             AND NOT EXISTS (
                                 SELECT 1 FROM public.envoi_journal_commandes r
                                  WHERE r.workspace_id = j.workspace_id AND r.commande = 'information_rebond' AND r.jour >= (m.cree_le - interval '1 day')::date
                                    AND r.cle_idempotence = j.cle_idempotence)
                           ORDER BY 1 DESC LIMIT 1
                      ) livre ON true
                     WHERE (m.statut IN ('envoye', 'reserve') OR livre.le IS NOT NULL)
                       AND NOT COALESCE(
                           livre.le < (maintenant AT TIME ZONE 'Europe/Paris')::date - 15
                           OR (c.created_at AT TIME ZONE 'Europe/Paris')::date > livre.le - 30, false)
                )
            $f$;
            REVOKE ALL ON FUNCTION public.envoi_information_ferme(text[], timestamptz) FROM PUBLIC;
        SQL);
        $role = (string) config('database.connections.pgsql_app.username', 'axion_app');
        if ($role !== '' && DB::selectOne('SELECT 1 AS e FROM pg_roles WHERE rolname = ?', [$role]) !== null) {
            DB::statement('GRANT EXECUTE ON FUNCTION public.envoi_information_ferme(text[], timestamptz) TO "' . str_replace('"', '""', $role) . '"');
        }
    }

    /** Aucune donnée perdue. Sans la fonction, la porte ne sait plus lire : tout envoi de prospection attend (fermé). */
    public function down(): void
    {
        DB::statement('DROP FUNCTION IF EXISTS public.envoi_information_ferme(text[], timestamptz)');
    }
};
