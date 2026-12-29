<?php

namespace App\Services\Auth;

use App\Crm\SuiviBoites\DepotSuiviBoites;
use App\Models\User;
use App\Services\Auth\CodeCourriel\AppareilsConfiance;
use App\Support\ListeSuppression;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Réinviter l'adresse d'un compte FERMÉ dans cet espace rouvre ce compte (`users.email` est unique : on ne peut pas en créer un second).
 *
 * Il repart comme un compte neuf : ni mot de passe, ni session, ni jeton, ni lien, ni double authentification, ni droit d'avant.
 * L'appelant ouvre la transaction, contrôle le droit d'inviter, pose le rôle et écrit le journal.
 */
final class ReouvertureCompte
{
    /**
     * « Fermer » date `revoked_at` et `deleted_at` ensemble. Un effacement traité ensuite repousse `deleted_at` d'au moins cette durée
     * (`GdprErasureService`) : c'est sa marque, visible de tous les espaces, et la date de fermeture reste dans `revoked_at`.
     */
    public const MARQUE_EFFACEMENT_S = 60;

    public function __construct(
        private readonly DeconnexionPartout $deconnexion,
        private readonly AppareilsConfiance $appareils,
        private readonly DepotSuiviBoites $boites,
    ) {}

    /**
     * Le compte à rouvrir, verrouillé ; `null` : l'adresse est prise, et l'appelant répond la même chose dans tous les cas.
     *
     * - Fermé par « Fermer » dans CET espace : appartenance révoquée. Un compte fermé par une demande d'effacement ne l'est pas, il reste fermé.
     * - Aucune demande d'effacement pour cette adresse, ni avant ni après la fermeture ({@see self::effacementDemande()}).
     * - Aucun accès ailleurs : `deleted_at` ferme le compte partout, le retirer rendrait aussi l'accès aux autres espaces.
     */
    public function candidat(string $email, string $espace): ?User
    {
        $compte = User::onlyTrashed()->where('email', $email)->where('current_workspace_id', $espace)->lockForUpdate()->first();
        if ($compte === null) {
            return null;
        }
        $appartenances = DB::table('user_workspaces')->where('user_id', $compte->id);
        $fermeLe = (clone $appartenances)->where('workspace_id', $espace)->whereNotNull('revoked_at')->value('revoked_at');
        if ($fermeLe === null || $this->effacementDemande($compte, (string) $fermeLe, $espace)) {
            return null;
        }
        $ailleurs = (clone $appartenances)->where('workspace_id', '<>', $espace)->whereNull('revoked_at')->exists();
        foreach (['model_has_roles', 'model_has_permissions'] as $table) {
            $ailleurs = $ailleurs || DB::table($table)->where('model_type', $compte->getMorphClass())->where('model_id', $compte->id)
                ->whereRaw('team_id IS DISTINCT FROM ?::uuid', [$espace])->exists();
        }

        return $ailleurs ? null : $compte;
    }

    /** Un ancien propriétaire ne revient que par quelqu'un qui peut nommer un propriétaire, quel que soit le rôle choisi. */
    public function etaitProprietaire(User $compte, string $espace): bool
    {
        return DB::table('user_workspaces')->where('user_id', $compte->id)->where('workspace_id', $espace)->where('role_slug', 'owner')->exists()
            || DB::table('model_has_roles AS mr')->join('roles AS r', 'r.id', '=', 'mr.role_id')
                ->where('mr.model_type', $compte->getMorphClass())->where('mr.model_id', $compte->id)->where('mr.team_id', $espace)->where('r.name', 'owner')->exists();
    }

    /**
     * Trois preuves, car aucune ne suffit seule : la demande n'est lisible que dans son espace, l'opposition garde l'origine de son
     * PREMIER motif, et la marque du compte n'existe que sur les effacements traités depuis qu'elle est posée.
     * D'où la source seule, sans regarder le motif : une opposition venue du site a pu être suivie d'un effacement qu'elle ne dit pas.
     */
    private function effacementDemande(User $compte, string $fermeLe, string $espace): bool
    {
        $adresse = mb_strtolower(trim($compte->email));

        return $compte->deleted_at?->gte(Carbon::parse($fermeLe)->addSeconds(self::MARQUE_EFFACEMENT_S)) === true
            || DB::table('rgpd_requests')->where('workspace_id', $espace)->where('type', 'erasure')->where('status', '<>', 'rejected')->where('subject_email', $adresse)->exists()
            || DB::table('opt_out')->where('email_hash', ListeSuppression::empreinte($adresse))->where('source', 'like', 'gdpr\\_erasure%')->exists();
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
