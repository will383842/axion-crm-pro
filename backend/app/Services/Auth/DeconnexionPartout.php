<?php

namespace App\Services\Auth;

use App\Crm\Journal\JournalActions;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * CRM v2 · L8-06 — « déconnecter partout ».
 *
 * Le geste pose `users.sessions_valides_depuis` (le middleware `SessionsRevoquees` de L8-05 refuse
 * alors toute session ou tout jeton ouvert avant) et supprime les jetons d'API. Le journal est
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
        $courant = $moi->currentAccessToken();
        $idCourant = $courant instanceof PersonalAccessToken ? $courant->getKey() : null;

        $nb = DB::transaction(function () use ($moi, $instant, $idCourant): int {
            $this->journal->ecrire('sessions.fermees', 'user', (string) $moi->getKey(), ['portee' => 'soi']);

            return $this->revoquer((string) $moi->getKey(), $instant, $idCourant);
        });

        // La session courante reçoit une marque postérieure à la révocation (borne fermée côté middleware).
        if ($requete->hasSession()) {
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

    private function revoquer(string $userId, \DateTimeInterface $instant, int|string|null $garderJeton): int
    {
        DB::table('users')->where('id', $userId)->update(['sessions_valides_depuis' => $instant]);

        return DB::table('personal_access_tokens')
            ->where('tokenable_type', User::class)
            ->where('tokenable_id', $userId)
            ->when($garderJeton !== null, fn ($q) => $q->where('id', '!=', $garderJeton))
            ->delete();
    }
}
