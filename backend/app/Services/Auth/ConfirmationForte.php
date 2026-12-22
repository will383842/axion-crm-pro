<?php

namespace App\Services\Auth;

use App\Models\User;
use App\Services\Auth\CodeCourriel\CodesConnexionCourriel;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

/**
 * ENV-L4B — confirmation forte d'UN geste par la double authentification EXISTANTE du compte (application ou code de secours ; code
 * « geste » par courriel). Avoir franchi la 2FA à la connexion ne suffit pas. Un code ne confirme qu'un seul geste. Fermé par défaut.
 */
class ConfirmationForte
{
    public const ESSAIS_MAX = 5;

    private const FENETRE_ESSAIS_S = 600;

    /** Un code d'application reste valable 90 s (fenêtre de ±1 pas) : on retient les codes servis un peu plus longtemps. */
    private const MEMOIRE_CODE_S = 120;

    public function __construct(private readonly TwoFactorService $totp, private readonly CodesConnexionCourriel $courriel) {}

    /** Rend null si le geste est confirmé, sinon le code du refus. */
    public function verifier(User $u, ?string $code): ?string
    {
        $methode = CodesConnexionCourriel::methode($u);
        if ($methode === null) {
            return 'double_auth_requise';
        }
        if ($code === null || $code === '') {
            return 'confirmation_requise';
        }
        $cle = 'confirmation-forte|' . $u->id;
        if (RateLimiter::tooManyAttempts($cle, self::ESSAIS_MAX)) {
            return 'trop_d_essais';
        }
        // Compté AVANT la vérification : des essais simultanés ne dépassent pas le plafond.
        RateLimiter::hit($cle, self::FENETRE_ESSAIS_S);

        $bon = $methode === 'email'
            ? $this->courriel->verifier($u, 'geste', $code)
            : $this->totp->verify($u, $code) && Cache::add($cle . '|' . hash('sha256', $code), true, self::MEMOIRE_CODE_S);
        if (! $bon) {
            return 'confirmation_refusee';
        }
        RateLimiter::clear($cle);

        return null;
    }
}
