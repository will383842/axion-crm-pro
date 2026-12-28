<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Pipeline\Pipeline;
use Spatie\Permission\Exceptions\UnauthorizedException;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Symfony\Component\HttpFoundation\Response;

/**
 * Documentation de l'API (`/docs`) : ouverte en `local` et `testing` ; ailleurs, réservée aux comptes
 * connectés portant `users.manage`, et 404 pour tous les autres.
 *
 * Les conditions sont celles des gardes de l'API, rejouées telles quelles ; seul leur refus change (404).
 * À placer après le groupe `web` et `SetCurrentWorkspace` (les rôles se lisent dans l'espace courant).
 */
class DocumentationReservee
{
    private const GARDES = [
        SessionsRevoquees::class,
        EnforceFirstLoginSetup::class,
        EnsureTwoFactorPassed::class,
        PermissionMiddleware::class . ':users.manage',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        if (! app()->environment('local', 'testing')) {
            abort_unless($this->autorise($request), 404);
        }

        return $next($request);
    }

    private function autorise(Request $request): bool
    {
        $franchi = false;

        try {
            app(Pipeline::class)->send($request)->through(self::GARDES)->then(function () use (&$franchi): Response {
                $franchi = true;

                return new Response;
            });
        } catch (UnauthorizedException) {
            return false;
        }

        return $franchi;
    }
}
