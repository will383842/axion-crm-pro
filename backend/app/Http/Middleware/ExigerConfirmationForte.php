<?php

namespace App\Http\Middleware;

use App\Services\Auth\ConfirmationForte;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * ENV-L4B — `confirmation-forte:<droit>` : exige le droit fin PUIS un code de double authentification propre à ce geste.
 */
class ExigerConfirmationForte
{
    public function __construct(private readonly ConfirmationForte $confirmation) {}

    public function handle(Request $request, Closure $next, string $droit): Response
    {
        $user = $request->user();
        if ($user === null || ! $user->can($droit)) {
            return response()->json(['error' => 'interdit', 'message' => 'Vous n’avez pas la permission d’effectuer cette action.'], 403);
        }

        $refus = $this->confirmation->exiger($request, $user, 'envoi.confirmation', ['droit' => $droit]);
        if ($refus !== null) {
            return $refus;
        }

        return $next($request);
    }
}
