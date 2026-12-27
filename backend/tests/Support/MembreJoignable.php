<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;

/**
 * Un membre d'audience À QUI L'ON PEUT ÉCRIRE : une vraie entreprise fictive et son contact nominatif. Depuis que l'étape 4 de l'assistant compte
 * comme l'étape 1, un membre sans entreprise ni adresse vaut « personne de joignable », donc un contrôle bloquant.
 */
final class MembreJoignable
{
    public static function dansAudience(string $ws, int $audience, ?string $connexion = null): void
    {
        $db = DB::connection($connexion);
        $entreprise = (int) $db->table('companies')->insertGetId(['workspace_id' => $ws, 'siren' => DoublonsFixtures::siren(), 'denomination' => 'ZZ joignable']);
        $db->table('contacts')->insert(['workspace_id' => $ws, 'company_id' => $entreprise, 'first_name' => 'Prenom', 'last_name' => 'Nom', 'email' => "zz{$entreprise}@joignable.example.test", 'email_status' => 'valid']);
        $db->table('audience_members')->insert(['audience_id' => $audience, 'company_id' => $entreprise, 'workspace_id' => $ws]);
    }
}
