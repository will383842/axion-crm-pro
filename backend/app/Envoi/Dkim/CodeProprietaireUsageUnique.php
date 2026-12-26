<?php

namespace App\Envoi\Dkim;

use App\Envoi\Creation\ErreurCreation;
use App\Envoi\Serveur\Acces\ChangementAccesServeur;
use App\Models\User;
use App\Services\Auth\DernierProprietaire;
use App\Socle\Alertes\CanalEmail;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

/**
 * EM-14 — le code du propriétaire est celui des autres réglages d'envoi ({@see ChangementAccesServeur}) : même table, 10 minutes, 5 essais
 * comptés avant la comparaison, 3 codes par quart d'heure pour tout l'espace. `$geste` est mêlé à l'empreinte du code : un code d'un autre
 * geste est refusé ici, celui-ci est refusé partout ailleurs. Une seule demande à la fois : un nouveau code annule le précédent.
 */
final class CodeProprietaireUsageUnique implements CodeProprietaire
{
    /** Rangement de ces demandes dans la table des codes. Leur geste y vaut « retire » : le seul qui ne porte aucun accès chiffré. */
    private const SOURCE = 'cles-dkim';

    public function __construct(private readonly ChangementAccesServeur $codes) {}

    public function disponible(): bool
    {
        return CanalEmail::transportSur();
    }

    public function envoyer(string $workspaceId, string $userId, string $geste, string $quoi): bool
    {
        // Même règle qu'EM-13 : le code part à qui demande s'il est propriétaire, sinon au plus ancien propriétaire de l'espace.
        $user = User::query()->find($userId);
        $courriel = $user?->hasRole('owner') ? $user->email : DernierProprietaire::actifs($workspaceId)->orderBy('uw.joined_at')->orderBy('u.id')->value('u.email');
        if (! is_string($courriel) || $courriel === '') {
            throw new RefusDkim('proprietaire_absent', 'Aucun propriétaire de cet espace ne peut recevoir le code.');
        }
        try {
            $this->codes->emettre($workspaceId, $userId, $courriel, self::SOURCE, 'retire', ['acces_chiffre' => null, 'cle_empreinte' => null], $geste, $quoi, static function (): void {});
        } catch (ErreurCreation $e) {
            throw new RefusDkim($e->erreur, $e->getMessage(), $e->statut);
        }

        return true;
    }

    public function verifier(string $workspaceId, string $userId, string $geste, #[SensitiveParameter] string $code): bool
    {
        // Six chiffres exactement : le code et le geste sont accolés dans l'empreinte, rien d'autre ne doit pouvoir s'y glisser.
        if (preg_match('/^[0-9]{6}$/D', $code) !== 1) {
            return false;
        }
        $demande = WorkspaceContext::run($workspaceId, fn () => DB::table('envoi_serveurs_acces')->where('workspace_id', $workspaceId)
            ->where('source', self::SOURCE)->where('etat', 'en_attente')->value('id'));
        if ($demande === null) {
            return false;
        }
        try {
            $this->codes->consommer($workspaceId, $userId, (string) $demande, $code, $geste, static function () use ($workspaceId, $demande): void {
                DB::table('envoi_serveurs_acces')->where('workspace_id', $workspaceId)->where('id', $demande)
                    ->update(['etat' => 'clos', 'confirme_le' => DB::raw('now()'), 'clos_le' => DB::raw('now()')]);
            });
        } catch (ErreurCreation) {
            return false;
        }

        return true;
    }
}
