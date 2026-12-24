<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** `%00` dans l'adresse : PostgreSQL refuse ce caractère. Aucune ressource n'en porte : introuvable, pas une panne. */
class RefuserCaractereNul
{
    public function handle(Request $request, Closure $next): Response
    {
        if (str_contains(rawurldecode($request->getPathInfo()), "\0")) {
            return response()->json(['error' => 'introuvable', 'message' => 'Ressource introuvable.'], 404);
        }

        return $next($request);
    }
}
