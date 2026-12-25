<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * V4-02 — la limite de débit du canal « espace apporteur ». Compteur injoignable : 503 vide, comme la
 * mémoire anti-rejeu, au lieu d'un 500. Étend le limiteur de Laravel pour garder sa place dans l'ordre.
 */
final class LimiteCanalEspace extends ThrottleRequests
{
    /** @param Request $request */
    public function handle($request, Closure $next, $maxAttempts = 60, $decayMinutes = 1, $prefix = ''): Response
    {
        $traitee = false;

        try {
            return parent::handle($request, function ($r) use ($next, &$traitee) {
                $traitee = true;

                return $next($r);
            }, 'espace-apporteur');
        } catch (Throwable $e) {
            // Un 429, ou une erreur venue de la suite, n'est pas une panne du limiteur.
            if ($traitee || $e instanceof HttpExceptionInterface) {
                throw $e;
            }
            report($e);

            return new Response('', 503);
        }
    }

    /** Aucun compteur sur une réponse : il dirait à un inconnu, refusé en 404, que le canal est ouvert. */
    protected function addHeaders(Response $response, $maxAttempts, $remainingAttempts, $retryAfter = null): Response
    {
        return $response;
    }
}
