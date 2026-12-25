<?php

namespace App\Services\Auth;

use App\Models\User;
use App\Services\Auth\CodeCourriel\CodesConnexionCourriel;
use App\Support\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * ENV-L4B — confirmation forte d'UN geste par la double authentification EXISTANTE du compte (application ou code de secours ; code
 * « geste » par courriel). Avoir franchi la 2FA à la connexion ne suffit pas. Fermé par défaut.
 * Un code ne sert qu'une fois, tous usages confondus : la mémoire est dans `TwoFactorService` (application, secours) et en base (courriel).
 * Le code voyage dans un en-tête : jamais dans l'URL, ni dans le corps (dont l'empreinte entre au journal d'audit).
 */
class ConfirmationForte
{
    public const ESSAIS_MAX = 5;

    private const FENETRE_ESSAIS_S = 600;

    public const ENTETE = 'X-Code-Confirmation';

    private const MESSAGES = [
        'double_auth_requise' => 'Activez la double authentification de votre compte pour effectuer ce geste.',
        'confirmation_requise' => 'Confirmez ce geste avec un code de double authentification.',
        'confirmation_refusee' => 'Code incorrect ou déjà utilisé. Attendez le code suivant et réessayez.',
        'trop_d_essais' => 'Trop de codes essayés. Réessayez dans quelques minutes.',
    ];

    public function __construct(private readonly TwoFactorService $totp, private readonly CodesConnexionCourriel $courriel) {}

    /**
     * Contrôle le code porté par la requête et journalise (`<journal>.accordee` / `.refusee`). Null = confirmé, sinon la réponse de refus.
     *
     * @param  array<string, mixed>  $contexte
     */
    public function exiger(Request $request, User $u, string $journal, array $contexte = []): ?JsonResponse
    {
        $refus = $this->verifier($u, $request->header(self::ENTETE));
        if ($refus !== 'confirmation_requise') {   // simple demande de code : rien à journaliser
            AuditLogger::log($journal . ($refus === null ? '.accordee' : '.refusee'), [
                'workspace_id' => (string) $u->current_workspace_id, 'motif' => $refus,
            ] + $contexte);
        }

        return $refus === null ? null : response()->json([
            'error' => $refus, 'message' => self::MESSAGES[$refus], 'methode' => CodesConnexionCourriel::methode($u),
        ], $refus === 'trop_d_essais' ? 429 : 403);
    }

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
            : $this->totp->verify($u, $code);
        if (! $bon) {
            return 'confirmation_refusee';
        }
        RateLimiter::clear($cle);

        return null;
    }
}
