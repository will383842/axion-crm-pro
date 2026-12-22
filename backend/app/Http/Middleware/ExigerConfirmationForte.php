<?php

namespace App\Http\Middleware;

use App\Services\Auth\CodeCourriel\CodesConnexionCourriel;
use App\Services\Auth\ConfirmationForte;
use App\Support\AuditLogger;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * ENV-L4B — `confirmation-forte:<droit>` : exige le droit fin PUIS un code de double authentification propre à ce geste.
 * Le code voyage dans un en-tête : jamais dans l'URL, ni dans le corps (dont l'empreinte entre au journal d'audit).
 */
class ExigerConfirmationForte
{
    public const ENTETE = 'X-Code-Confirmation';

    private const MESSAGES = [
        'double_auth_requise' => 'Activez la double authentification de votre compte pour effectuer ce geste.',
        'confirmation_requise' => 'Confirmez ce geste avec un code de double authentification.',
        'confirmation_refusee' => 'Code incorrect ou déjà utilisé. Attendez le code suivant et réessayez.',
        'trop_d_essais' => 'Trop de codes essayés. Réessayez dans quelques minutes.',
    ];

    public function __construct(private readonly ConfirmationForte $confirmation) {}

    public function handle(Request $request, Closure $next, string $droit): Response
    {
        $user = $request->user();
        if ($user === null || ! $user->can($droit)) {
            return response()->json(['error' => 'interdit', 'message' => 'Vous n’avez pas la permission d’effectuer cette action.'], 403);
        }

        $refus = $this->confirmation->verifier($user, $request->header(self::ENTETE));
        if ($refus !== 'confirmation_requise') {   // simple demande de code : rien à journaliser
            AuditLogger::log($refus === null ? 'envoi.confirmation.accordee' : 'envoi.confirmation.refusee', [
                'workspace_id' => (string) $user->current_workspace_id, 'droit' => $droit, 'motif' => $refus,
            ]);
        }
        if ($refus !== null) {
            return response()->json([
                'error' => $refus, 'message' => self::MESSAGES[$refus], 'methode' => CodesConnexionCourriel::methode($user),
            ], $refus === 'trop_d_essais' ? 429 : 403);
        }

        return $next($request);
    }
}
