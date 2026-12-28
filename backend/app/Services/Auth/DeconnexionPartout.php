<?php

namespace App\Services\Auth;

use App\Crm\Journal\JournalActions;
use App\Models\User;
use Illuminate\Auth\SessionGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * CRM v2 · L8-06 — « déconnecter partout ».
 *
 * Le geste pose `users.sessions_valides_depuis` (le middleware `SessionsRevoquees` de L8-05 refuse
 * alors toute session ou tout jeton ouvert avant), renouvelle le jeton « se souvenir » et supprime les jetons d'API. Le journal est
 * écrit EN PREMIER et en mode strict, dans la même transaction : s'il échoue (503), rien n'est révoqué.
 * Le journal ne porte jamais d'adresse IP.
 */
class DeconnexionPartout
{
    public function __construct(private readonly JournalActions $journal) {}

    /** Ferme toutes mes AUTRES sessions et jetons ; la session (ou le jeton) courant survit. */
    public function fermerMesAutres(User $moi, Request $requete): int
    {
        $instant = now();
        // Jeton d'API : son identifiant. Session (jeton transitoire Sanctum, sans identifiant) : null.
        $idCourant = data_get($moi->currentAccessToken(), 'id');

        $nb = DB::transaction(function () use ($moi, $instant, $idCourant): int {
            $this->journal->ecrire('sessions.fermees', 'user', (string) $moi->getKey(), ['portee' => 'soi']);

            return $this->revoquer((string) $moi->getKey(), $instant, $idCourant);
        });

        // La session courante reçoit une marque postérieure à la révocation (borne fermée côté middleware),
        // et l'appareil courant un cookie « se souvenir » neuf s'il en avait un (comme `PasswordChangeController`).
        if ($requete->hasSession()) {
            /** @var SessionGuard $garde */
            $garde = Auth::guard('web');
            if ($idCourant === null && $requete->cookies->has($garde->getRecallerName())) {
                $garde->login($moi->refresh(), true);
            }
            $requete->session()->put('connecte_le', $instant->getTimestamp() + 1);
        }
        if ($idCourant !== null) {
            DB::table('personal_access_tokens')->where('id', $idCourant)
                ->update(['created_at' => $instant->copy()->addSecond()]);
        }

        return $nb;
    }

    /** Ferme toutes les sessions et jetons d'un tiers (geste d'un responsable). */
    public function fermerTiers(User $cible): int
    {
        return DB::transaction(function () use ($cible): int {
            $this->journal->ecrire('sessions.fermees', 'user', (string) $cible->getKey(), ['portee' => 'tiers']);

            return $this->revoquer((string) $cible->getKey(), now(), null);
        });
    }

    /**
     * Fermeture de compte : le journal `compte.ferme` est déjà écrit par l'appelant (même transaction),
     * on ne révoque donc que les accès.
     */
    public function revoquerAcces(User $cible): int
    {
        return $this->revoquer((string) $cible->getKey(), now(), null);
    }

    /**
     * Marque (`connecte_le`) d'une session qui s'ouvre maintenant : toujours postérieure à la dernière révocation, même dans la même
     * seconde (la marque est en secondes entières et la borne du middleware est fermée).
     */
    public static function marqueOuverture(User $u): int
    {
        return max(now()->getTimestamp(), ($u->sessions_valides_depuis?->getTimestamp() ?? 0) + 1);
    }

    private function revoquer(string $userId, \DateTimeInterface $instant, int|string|null $garderJeton): int
    {
        DB::table('users')->where('id', $userId)->update(['sessions_valides_depuis' => $instant, 'remember_token' => Str::random(60)]);

        return DB::table('personal_access_tokens')
            ->where('tokenable_type', User::class)
            ->where('tokenable_id', $userId)
            ->when($garderJeton !== null, fn ($q) => $q->where('id', '!=', $garderJeton))
            ->delete();
    }
}
