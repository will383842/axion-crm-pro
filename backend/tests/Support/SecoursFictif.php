<?php

/**
 * Décor commun des essais du secours de connexion : espace, propriétaire et courrier FICTIFS (rien ne part).
 */

use App\Models\User;
use App\Models\Workspace;
use App\Socle\Alertes\CourrielTransactionnel;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;
use Spatie\Permission\PermissionRegistrar;

function secoursDecor(): Workspace
{
    test()->seed(PermissionsAndRolesSeeder::class);
    $espace = Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'ws-secours', 'name' => 'Espace fictif', 'settings' => []]);
    app(PermissionRegistrar::class)->setPermissionsTeamId($espace->id);
    config(['crm.ingest.business_workspace' => 'ws-secours', 'crm.mock_mail' => false, 'mail.auth_mailer' => 'array']);
    Mail::fake();

    return $espace;
}

function secoursProprietaire(Workspace $espace, bool $inscrit = true): User
{
    $u = User::create([
        'id' => (string) Str::uuid(), 'email' => Str::uuid() . '@example.test', 'name' => 'Personne factice',
        'password_hash' => Hash::make('MotDePasseDeTest12345!'), 'current_workspace_id' => $espace->id,
        'first_login_completed_at' => $inscrit ? now() : null,
        'totp_secret' => $inscrit ? (new Google2FA)->generateSecretKey() : null,
        'totp_enabled_at' => $inscrit ? now() : null,
    ]);
    setPermissionsTeamId($espace->id);
    $u->assignRole('owner');
    DB::table('user_workspaces')->insertOrIgnore([
        'user_id' => $u->id, 'workspace_id' => $espace->id, 'role_slug' => 'owner',
        'invited_at' => now(), 'joined_at' => now(), 'revoked_at' => null,
    ]);

    return $u->fresh();
}

/** Le code du dernier courriel qui en porte un. */
function secoursCodeRecu(): string
{
    $code = '';
    foreach (Mail::sent(CourrielTransactionnel::class) as $courriel) {
        if (preg_match('/Votre code de secours : ([A-Za-z0-9]{10})/', $courriel->corps, $m) === 1) {
            $code = $m[1];
        }
    }

    return $code;
}
