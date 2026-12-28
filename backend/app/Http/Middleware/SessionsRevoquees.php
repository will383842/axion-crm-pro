<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Auth\DeconnexionPartout;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Auth\SessionGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * L8-05 — refuse (401) une session ou un jeton ouverts au plus tard à `users.sessions_valides_depuis`.
 * Colonne NULL : aucun effet.
 *
 * Session : comparée à `connecte_le` (posé à chaque connexion : mot de passe, lien magique) ; une
 * session sans cette marque est considérée comme ancienne dès que la colonne est posée, sauf si le
 * cookie « se souvenir » vient de la rouvrir : la révocation renouvelle le jeton de ce cookie, donc un
 * cookie accepté lui est postérieur, et la session reçoit sa marque. Jeton : comparé à son `created_at`. Borne fermée (`<=`) : un instant égal à la révocation est révoqué.
 *
 * Une session révoquée est INVALIDÉE (garde `web` vidé, session et jeton CSRF renouvelés), sinon le
 * cookie continuerait d'authentifier la personne et elle ne pourrait plus se reconnecter. Les trois
 * routes d'entrée (connexion, lien magique, déconnexion) ne sont donc pas bloquées par ce refus :
 * après l'invalidation la requête est anonyme et suit son cours normal.
 *
 * Le compte en corbeille est en pratique déjà refusé par `auth:sanctum` (la portée SoftDeletes
 * empêche le garde de le résoudre) ; le test ci-dessous reste une seconde ceinture, et non la
 * garde qui fait passer le test « corbeille → 401 ».
 */
class SessionsRevoquees
{
    /** Routes d'entrée : la requête anonyme (après invalidation) doit pouvoir aboutir. */
    private const ROUTES_ENTREE = ['api/v1/auth/login', 'api/v1/auth/magic-link/verify'];

    private const ROUTE_SORTIE = 'api/v1/auth/logout';

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user('sanctum') ?? $request->user();
        if (! $user instanceof User) {
            return $next($request);
        }

        if ($user->trashed()) {
            return $this->refus();
        }

        if (! $this->revoquee($request, $user)) {
            return $next($request);
        }

        if (! $this->estUneSession($user)) {
            return $this->refus(); // jeton : simplement refusé
        }

        $this->invalider($request);

        if ($request->is(self::ROUTES_ENTREE)) {
            return $next($request);
        }
        if ($request->is(self::ROUTE_SORTIE)) {
            return new JsonResponse(['ok' => true], 204);
        }

        return $this->refus();
    }

    private function refus(): JsonResponse
    {
        return new JsonResponse(['message' => 'Unauthenticated.'], 401);
    }

    private function estUneSession(User $user): bool
    {
        return ! $user->currentAccessToken() instanceof PersonalAccessToken;
    }

    private function invalider(Request $request): void
    {
        // Cet appareil seulement : le jeton « se souvenir », déjà renouvelé par la révocation, sert aux connexions plus récentes.
        /** @var SessionGuard $garde */
        $garde = Auth::guard('web');
        $garde->logoutCurrentDevice();
        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }
    }

    private function revoquee(Request $request, User $user): bool
    {
        $depuis = $user->sessions_valides_depuis;
        if ($depuis === null) {
            return false;
        }

        /** @var mixed $jeton PersonalAccessToken, ou TransientToken (session), ou null */
        $jeton = $user->currentAccessToken();
        if ($jeton instanceof PersonalAccessToken) {
            $cree = $jeton->getAttribute('created_at');

            return ! $cree instanceof CarbonInterface || $cree->lte($depuis);
        }

        if (! $request->hasSession()) {
            return false;
        }

        $connecteLe = $request->session()->get('connecte_le');
        if ($connecteLe === null && Auth::guard('web')->viaRemember()) {
            $request->session()->put('connecte_le', DeconnexionPartout::marqueOuverture($user));

            return false;
        }

        return ! is_numeric($connecteLe) || (int) $connecteLe <= $depuis->getTimestamp();
    }
}
