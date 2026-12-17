<?php

namespace App\Http\Middleware;

use App\Services\Auth\CodeCourriel\CodesConnexionCourriel;
use App\Services\Auth\ReenrolementRefuse;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\Response;

/**
 * Exige que la double authentification ait RÉELLEMENT été franchie.
 *
 * 🔴 POURQUOI CE FICHIER EXISTE. `TwoFactorController::verify()` posait
 * `2fa_passed_at` dans la session — et **rien, nulle part, ne le relisait**
 * (recherche exhaustive sur `app/`, `routes/`, `tests/`, `config/` et
 * `frontend/src` : une seule occurrence, celle qui écrit). La bascule vers
 * l'écran `/2fa` était purement côté navigateur (`LoginPage.tsx`) : qui
 * possédait le mot de passe possédait le CRM, 2FA activée ou non.
 * Mesuré le 2026-08-19 (audit 360, F35-003).
 *
 * Un drapeau de session que personne ne relit ne protège rien.
 *
 * Contrat :
 * - compte sans 2FA (`totp_enabled_at` nul) → laissé passer, rien à exiger ;
 * - compte avec 2FA et session portant un `2fa_passed_at` encore valide → passe ;
 * - sinon → **403 `two_factor_required`**, avec l'étape suivante.
 *
 * La liste blanche est celle qui permet, précisément, de franchir l'étape : se
 * regarder, se déconnecter, et vérifier son code.
 */
class EnsureTwoFactorPassed
{
    /** Durée de validité d'un franchissement de 2FA, en secondes. */
    public const VALIDITY_SECONDS = 43200; // 12 h

    /** @var list<string> */
    private const ALLOW_LIST = [
        'api/v1/auth/me',
        'api/v1/auth/logout',
        'api/v1/auth/2fa/verify',
        'api/v1/auth/code-email/verifier',
        'api/v1/auth/code-email/renvoyer',
    ];

    /**
     * Enrôlement : exempté seulement tant qu'aucune 2FA TOTP n'est active.
     *
     * @var list<string>
     */
    private const ENROLEMENT = [
        'api/v1/auth/2fa/setup',
        'api/v1/auth/2fa/confirm',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        // G3-B : la méthode effective (courriel ou TOTP) décide ; `null` = rien à exiger.
        if (! $user || CodesConnexionCourriel::methode($user) === null) {
            return $next($request);
        }

        if (in_array($request->path(), self::ALLOW_LIST, true)) {
            return $next($request);
        }

        if (in_array($request->path(), self::ENROLEMENT, true)) {
            if ($user->totp_enabled_at === null || self::franchieDansSession($request)) {
                return $next($request);
            }

            return response()->json([
                'error' => ReenrolementRefuse::CODE_ERREUR,
                'message' => 'La double authentification est déjà active.',
            ], 403);
        }

        if ($this->franchie($request)) {
            return $next($request);
        }

        $courriel = CodesConnexionCourriel::methode($user) === 'email';

        return response()->json([
            'error' => 'two_factor_required',
            'message' => $courriel
                ? 'Saisissez le code reçu par courriel pour continuer.'
                : 'Saisissez le code de votre application d\'authentification pour continuer.',
            'next_step' => $courriel ? '/2fa' : '/auth/2fa/verify',
        ], 403);
    }

    private function franchie(Request $request): bool
    {
        if (! $request->hasSession()) {
            // Requête par jeton d'API : pas de session, donc pas de 2FA de session.
            // Le jeton est un secret porteur, déjà soumis à `auth:sanctum`.
            return $request->user()?->currentAccessToken() !== null;
        }

        return self::franchieDansSession($request);
    }

    /**
     * Le second facteur a-t-il été franchi dans la SESSION courante (et pas encore expiré) ?
     * Sans session (jeton d'API), la réponse est non.
     */
    public static function franchieDansSession(Request $request): bool
    {
        if (! $request->hasSession()) {
            return false;
        }

        $passeA = $request->session()->get('2fa_passed_at');
        if (! is_string($passeA) || $passeA === '') {
            return false;
        }

        try {
            $quand = Carbon::parse($passeA);
        } catch (\Throwable) {
            return false;
        }

        return $quand->addSeconds(self::VALIDITY_SECONDS)->isFuture();
    }
}
