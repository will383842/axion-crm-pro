<?php

namespace App\Http\Controllers\Api\Auth;

use App\Http\Controllers\Api\ApiController;
use App\Http\Middleware\EnsureTwoFactorPassed;
use App\Models\User;
use App\Services\Auth\CodeCourriel\CodesConnexionCourriel;
use App\Services\Auth\ConfirmationForte;
use App\Services\Auth\ReenrolementRefuse;
use App\Services\Auth\SecoursDoubleAuth;
use App\Services\Auth\TwoFactorService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

class TwoFactorController extends ApiController
{
    /** Durée laissée pour confirmer un remplacement commencé avec une preuve forte. */
    private const PREUVE_S = 600;

    public function __construct(private readonly TwoFactorService $service, private readonly ConfirmationForte $confirmation, private readonly SecoursDoubleAuth $secours) {}

    /**
     * @OA\Post(path="/auth/2fa/setup", tags={"Auth"}, summary="Initie l'enrolment TOTP (QR code + secret)",
     *     security={{"sanctumCookie":{}}},
     *
     *     @OA\Response(response=200, description="QR + secret retournés (sans code de confirmation pendant une réinscription après secours)"),
     *     @OA\Response(response=401, description="Unauthenticated"),
     *     @OA\Response(response=403, description="Double authentification déjà active : code exigé dans l'en-tête X-Code-Confirmation"),
     *     @OA\Response(response=429, description="Trop de codes essayés"))
     */
    public function setup(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['error' => 'unauthenticated'], 401);
        }

        // ENV-L4B : la confirmation forte s'appuie sur ce réglage. Dès qu'une méthode est active, le changer exige la même preuve.
        $active = CodesConnexionCourriel::methode($user) !== null;
        $franchie = EnsureTwoFactorPassed::franchieDansSession($request);

        try {
            if ($active && ! $franchie) {
                throw new ReenrolementRefuse('La double authentification est déjà active.');
            }
            // Après un secours, le code qui a ouvert la session tient lieu de preuve : l'ancien téléphone n'existe plus.
            if ($active && ! $this->secours->enCours($request) && ($refus = $this->confirmation->exiger($request, $user, 'compte.double_auth.confirmation')) !== null) {
                return $refus;
            }
            $enrolement = $this->service->startEnrolment($user, $franchie);
            if ($active) {
                Cache::put($this->clePreuve($user), true, self::PREUVE_S);
            }

            return $this->ok($enrolement);
        } catch (ReenrolementRefuse $e) {
            return $this->reenrolementRefuse($e);
        }
    }

    /**
     * @OA\Post(path="/auth/2fa/confirm", tags={"Auth"}, summary="Confirme l'enrolment TOTP (active 2FA + génère recovery codes)",
     *     security={{"sanctumCookie":{}}},
     *
     *     @OA\RequestBody(required=true, @OA\JsonContent(required={"code"},
     *
     *         @OA\Property(property="code", type="string", maxLength=6))),
     *
     *     @OA\Response(response=200, description="2FA activé + recovery_codes"))
     */
    public function confirm(Request $request): JsonResponse
    {
        $request->validate(['code' => ['required', 'string', 'size:6']]);
        $user = $request->user();
        if (! $user) {
            return response()->json(['error' => 'unauthenticated'], 401);
        }
        $active = CodesConnexionCourriel::methode($user) !== null;
        $clePreuve = $this->clePreuve($user);
        $cleEssais = 'enrolement-2fa|' . $user->id;
        try {
            if ($active && ! Cache::has($clePreuve)) {
                throw new ReenrolementRefuse('La double authentification est déjà active.');
            }
            if ($active && RateLimiter::tooManyAttempts($cleEssais, ConfirmationForte::ESSAIS_MAX)) {
                return response()->json(['error' => 'trop_d_essais', 'message' => 'Trop de codes essayés. Réessayez dans quelques minutes.'], 429);
            }
            RateLimiter::hit($cleEssais, self::PREUVE_S);
            $apresSecours = $this->secours->enCours($request);
            $recoveryCodes = DB::transaction(function () use ($request, $user, $apresSecours): array {
                $codes = $this->service->confirmEnrolment(
                    $user,
                    (string) $request->input('code'),
                    EnsureTwoFactorPassed::franchieDansSession($request),
                );
                if ($apresSecours) {
                    $this->secours->terminer($request, $user);
                }

                return $codes;
            });
        } catch (ReenrolementRefuse $e) {
            return $this->reenrolementRefuse($e);
        }
        Cache::forget($clePreuve);
        RateLimiter::clear($cleEssais);

        return $this->ok(['recovery_codes' => $recoveryCodes]);
    }

    /**
     * @OA\Post(path="/auth/2fa/verify", tags={"Auth"}, summary="Vérifie un code TOTP au login",
     *
     *     @OA\RequestBody(required=true, @OA\JsonContent(required={"code"},
     *
     *         @OA\Property(property="code", type="string"))),
     *
     *     @OA\Response(response=200, description="Vérifié ; `reinscription: true` si le code de secours envoyé par e-mail a servi"),
     *     @OA\Response(response=422, description="Code invalide, ou trop d'essais : le message donne l'attente en secondes"))
     */
    public function verify(Request $request): JsonResponse
    {
        $request->validate(['code' => ['required', 'string']]);
        $user = $request->user();
        if (! $user) {
            return response()->json(['error' => 'unauthenticated'], 401);
        }

        // Essais comptés PAR COMPTE, même règle que `ConfirmationForte` (compteur à part), en plus de la limite par adresse de la route.
        // Application et codes de secours confondus. Compteur illisible : l'erreur remonte et aucun code n'est accepté, comme là-bas.
        $cle = 'connexion-2fa|' . $user->id;
        // Compté AVANT la vérification. La fenêtre part du premier essai et ne se prolonge pas : dix minutes d'attente au plus.
        if (RateLimiter::tooManyAttempts($cle, ConfirmationForte::ESSAIS_MAX)
            || RateLimiter::hit($cle, ConfirmationForte::FENETRE_ESSAIS_S) > ConfirmationForte::ESSAIS_MAX) {
            throw ValidationException::withMessages(['code' => __('auth.throttle', ['seconds' => RateLimiter::availableIn($cle)])]);
        }

        $code = (string) $request->input('code');
        $reinscription = false;
        if (! $this->service->verify($user, $code)) {
            // Secours de connexion : essayé ici seulement, jamais pour confirmer un geste (`ConfirmationForte`).
            $reinscription = $this->secours->consommer($request, $user, $code);
            if (! $reinscription) {
                throw ValidationException::withMessages(['code' => 'Code incorrect ou déjà utilisé. Attendez le code suivant et réessayez.']);
            }
        }

        RateLimiter::clear($cle);
        $request->session()->put('2fa_passed_at', now()->toIso8601String());

        return $this->ok(['verified' => true] + ($reinscription ? ['reinscription' => true] : []));
    }

    /** La preuve est liée au secret posé par ce remplacement : elle ne vaut pour aucun autre. */
    private function clePreuve(User $user): string
    {
        return 'enrolement-2fa-prouve|' . $user->id . '|' . hash('sha256', (string) $user->totp_secret);
    }

    private function reenrolementRefuse(ReenrolementRefuse $e): JsonResponse
    {
        return response()->json([
            'error' => ReenrolementRefuse::CODE_ERREUR,
            'message' => $e->getMessage(),
        ], 403);
    }
}
