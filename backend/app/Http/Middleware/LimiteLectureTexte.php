<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lot 3 F4 : 30 lectures de texte par minute et par compte, comptées APRÈS les droits.
 *
 * `throttle:` est trié par Laravel avant les vérificateurs de droits : un refus 403
 * consommait donc le quota (un compte sans droit épuisait ses lectures permises).
 * Cette classe n'est pas dans la liste de priorité : elle s'exécute à sa place
 * déclarée, après `permission:`, et ne compte que les réponses qui ne sont pas des refus.
 */
final class LimiteLectureTexte
{
    private const MAX_PAR_MINUTE = 30;

    public function handle(Request $request, Closure $next): Response
    {
        $cle = 'fiche-texte|' . ($request->user()?->id ?: $request->ip());

        if (RateLimiter::tooManyAttempts($cle, self::MAX_PAR_MINUTE)) {
            abort(429, 'Trop de lectures.', ['Retry-After' => (string) RateLimiter::availableIn($cle)]);
        }

        $reponse = $next($request);

        if ($reponse->getStatusCode() !== 403) {
            RateLimiter::hit($cle, 60);
        }

        return $reponse;
    }
}
