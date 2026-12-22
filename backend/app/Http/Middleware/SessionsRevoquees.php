<?php

namespace App\Http\Middleware;

use App\Models\User;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * L8-05 — refuse (401) une session ou un jeton antérieurs à `users.sessions_valides_depuis`,
 * et tout compte en corbeille. Colonne NULL : aucun effet.
 * Session : comparée à `connecte_le` (posé à la connexion) ; une session sans cette marque est
 * considérée comme ancienne dès que la colonne est posée. Jeton : comparé à son `created_at`.
 */
class SessionsRevoquees
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user('sanctum') ?? $request->user();
        if (! $user instanceof User) {
            return $next($request);
        }

        if ($user->trashed() || $this->revoquee($request, $user)) {
            return new JsonResponse(['message' => 'Unauthenticated.'], 401);
        }

        return $next($request);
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

            return ! $cree instanceof CarbonInterface || $cree->lt($depuis);
        }

        if (! $request->hasSession()) {
            return false;
        }

        $connecteLe = $request->session()->get('connecte_le');

        return ! is_numeric($connecteLe) || (int) $connecteLe < $depuis->getTimestamp();
    }
}
