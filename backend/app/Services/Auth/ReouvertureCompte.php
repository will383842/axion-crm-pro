<?php

namespace App\Services\Auth;

use App\Crm\SuiviBoites\DepotSuiviBoites;
use App\Models\User;
use App\Services\Auth\CodeCourriel\AppareilsConfiance;
use Illuminate\Support\Facades\DB;

/**
 * Réinviter l'adresse d'un compte FERMÉ dans cet espace rouvre ce compte (`users.email` est unique : on ne peut pas en créer un second).
 *
 * Il repart comme un compte neuf : ni mot de passe, ni session, ni jeton, ni lien, ni double authentification, ni droit d'avant.
 * L'appelant ouvre la transaction, contrôle le droit d'inviter, pose le rôle et écrit le journal.
 */
final class ReouvertureCompte
{
    public function __construct(
        private readonly DeconnexionPartout $deconnexion,
        private readonly AppareilsConfiance $appareils,
        private readonly DepotSuiviBoites $boites,
    ) {}

    /**
     * Le compte à rouvrir, verrouillé ; `null` : l'adresse est prise, et l'appelant répond la même chose dans tous les cas.
     *
     * - Fermé par « Fermer » dans CET espace : appartenance révoquée. Un compte fermé par une demande d'effacement ne l'est pas, il reste fermé.
     * - Aucun accès ailleurs : `deleted_at` ferme le compte partout, le retirer rendrait aussi l'accès aux autres espaces.
     */
    public function candidat(string $email, string $espace): ?User
    {
        $compte = User::onlyTrashed()->where('email', $email)->where('current_workspace_id', $espace)->lockForUpdate()->first();
        if ($compte === null) {
            return null;
        }
        $appartenances = DB::table('user_workspaces')->where('user_id', $compte->id);
        $ferme = (clone $appartenances)->where('workspace_id', $espace)->whereNotNull('revoked_at')->exists();
        $ailleurs = (clone $appartenances)->where('workspace_id', '<>', $espace)->whereNull('revoked_at')->exists();
        foreach (['model_has_roles', 'model_has_permissions'] as $table) {
            $ailleurs = $ailleurs || DB::table($table)->where('model_type', $compte->getMorphClass())->where('model_id', $compte->id)
                ->whereRaw('team_id IS DISTINCT FROM ?::uuid', [$espace])->exists();
        }

        return $ferme && ! $ailleurs ? $compte : null;
    }

    public function rouvrir(User $compte, string $espace): void
    {
        // Sessions, cookie « se souvenir » et jetons d'API d'abord : le compte est encore fermé.
        $this->deconnexion->revoquerAcces($compte);
        $this->appareils->retirerTous($compte);
        $this->boites->debrancher($espace, (string) $compte->id);
        DB::table('magic_links')->where('user_id', $compte->id)->whereNull('consumed_at')->update(['consumed_at' => now()]);
        DB::table('codes_connexion_courriel')->where('user_id', $compte->id)->whereNull('consomme_le')->whereNull('remplace_le')->update(['remplace_le' => now()]);

        $compte->refresh()->forceFill([
            'password_hash' => null,
            'totp_secret' => null,
            'totp_enabled_at' => null,
            'totp_recovery_codes' => null,
            'double_auth_methode' => null,
            'first_login_completed_at' => null,
            'email_verified_at' => null,
            'failed_login_count' => 0,
            'last_failed_login_at' => null,
            'locked_until' => null,
            'deleted_at' => null,
        ])->save();
    }
}
