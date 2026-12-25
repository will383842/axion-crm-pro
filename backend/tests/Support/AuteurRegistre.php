<?php

namespace Tests\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Propriétaire FICTIF d'un espace : le registre des départs exige un auteur (`envoi_departs.user_id`). */
final class AuteurRegistre
{
    private const MARQUE = 'zz-auteur-registre';

    /** `DoublonsFixtures::espace` + son propriétaire. */
    public static function espace(string $prefixe): string
    {
        $ws = DoublonsFixtures::espace($prefixe);
        self::pour($ws);

        return $ws;
    }

    public static function pour(string $ws, ?string $connexion = null): string
    {
        $db = DB::connection($connexion);
        $id = (string) Str::uuid();
        $db->table('users')->insert(['id' => $id, 'email' => self::MARQUE . '-' . substr($id, 0, 8) . '@exemple.test', 'name' => 'Compte Test', 'password_hash' => 'x', 'created_at' => now(), 'updated_at' => now()]);
        $role = $db->table('roles')->where('name', 'owner')->value('id')
            ?? $db->table('roles')->insertGetId(['name' => 'owner', 'guard_name' => 'web', 'description' => self::MARQUE]);
        $db->table('model_has_roles')->insert(['role_id' => $role, 'model_type' => User::class, 'model_id' => $id, 'team_id' => $ws]);

        return $id;
    }

    /** Pour les tests qui valident pour de bon (processus réels) : retire registre et auteur fictifs, gardes d'ajout seul suspendues pour CETTE session. */
    public static function retirer(string $ws): void
    {
        $o = DB::connection('pgsql_owner');
        $o->unprepared('SET session_replication_role = replica');
        try {
            // D'un bloc : interrompu entre les deux, le lien serait perdu et l'auteur resterait en base.
            $o->transaction(static function () use ($o, $ws): void {
                foreach (['envoi_registre_envois', 'envoi_contenus_envoyes', 'envoi_departs', 'envoi_cles_personnes'] as $table) {
                    $o->table($table)->where('workspace_id', $ws)->delete();
                }
                $auteurs = $o->table('model_has_roles')->where('team_id', $ws)->pluck('model_id')->all();
                $o->table('model_has_roles')->where('team_id', $ws)->delete();
                $o->table('users')->whereIn('id', $auteurs)->where('email', 'like', self::MARQUE . '-%')->delete();
                $o->table('roles')->where('description', self::MARQUE)->delete();
            });
        } finally {
            $o->unprepared('SET session_replication_role = DEFAULT');
        }
    }
}
