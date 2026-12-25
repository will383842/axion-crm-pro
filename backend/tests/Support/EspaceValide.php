<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;

/**
 * Un espace de test écrit POUR DE BON (hors de la transaction de RefreshDatabase, pour des processus réels) : tout doit repartir avec lui.
 * Une ligne oubliée reste visible des fichiers joués ensuite et fausse leurs comptes, selon l'ordre du jour.
 * À appeler hors de toute transaction qui tiendrait cet espace ; sinon l'appel échoue au bout de {@see self::ATTENTE}.
 */
final class EspaceValide
{
    /** Un verrou tenu par CE processus ne serait jamais rendu : rougir, plutôt qu'attendre la fin du temps accordé à la CI. */
    private const ATTENTE = '5s';

    /** Retire toutes les lignes de cet espace, tables en ajout seul comprises : les déclencheurs sont suspendus pour CETTE session seulement. */
    public static function retirer(string $ws, ?string $jourDuCompteur = null): void
    {
        $o = DB::connection('pgsql_owner');
        $o->unprepared("SET lock_timeout = '" . self::ATTENTE . "'");
        try {
            AuteurRegistre::retirer($ws);
            $o->unprepared('SET session_replication_role = replica');
            $tables = $o->select("SELECT DISTINCT c.table_name FROM information_schema.columns c JOIN information_schema.tables t ON t.table_schema = c.table_schema AND t.table_name = c.table_name WHERE c.table_schema = 'public' AND c.column_name = 'workspace_id' AND t.table_type = 'BASE TABLE'");
            foreach ($tables as $t) {
                $o->table((string) $t->table_name)->where('workspace_id', $ws)->delete();
            }
            // `fonctions_espace` est rattachée par `espace_id` (pas `workspace_id`) : sans cette ligne, un orphelin restait et faisait échouer la restauration du dump (ACQUIS 2).
            $o->table('fonctions_espace')->where('espace_id', $ws)->delete();
            $o->table('workspaces')->where('id', $ws)->delete();
            if ($jourDuCompteur !== null) {
                $o->table('envoi_compteur_global')->where('jour', $jourDuCompteur)->delete(); // compteur agrégé, sans donnée de personne
            }
        } finally {
            $o->unprepared("SET session_replication_role = DEFAULT; SET lock_timeout = DEFAULT; SELECT set_config('app.current_workspace_id', '', false)");
        }
    }
}
