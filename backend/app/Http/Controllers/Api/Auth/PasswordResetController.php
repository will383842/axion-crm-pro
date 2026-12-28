<?php

namespace App\Http\Controllers\Api\Auth;

use App\Http\Controllers\Api\ApiController;
use App\Models\User;
use App\Rules\NotPwnedPassword;
use App\Services\Auth\AuthService;
use App\Services\Auth\CodeCourriel\AppareilsConfiance;
use App\Services\Auth\CourrielsAuthentification;
use App\Services\Auth\DeconnexionPartout;
use App\Support\PanneSansCoordonnee;
use App\Support\PrefixeIp;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class PasswordResetController extends ApiController
{
    /** Duree de vie d'un jeton de reinitialisation, en minutes. */
    public const TOKEN_TTL_MINUTES = 60;

    /**
     * @OA\Post(path="/auth/password/forgot", tags={"Auth"}, summary="Envoie email reset password (anti-enum, throttled)",
     *
     *     @OA\RequestBody(required=true, @OA\JsonContent(required={"email"},
     *
     *         @OA\Property(property="email", type="string", format="email"))),
     *
     *     @OA\Response(response=200, description="Envoyé (toujours)"))
     */
    public function forgot(Request $request): JsonResponse
    {
        $request->validate(['email' => ['required', 'email', 'max:254']]);

        $key = 'password-reset:' . PrefixeIp::de($request->ip());
        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw ValidationException::withMessages([
                'email' => __('auth.throttle', ['seconds' => RateLimiter::availableIn($key)]),
            ]);
        }
        RateLimiter::hit($key, 900);

        $email = (string) $request->input('email');

        // Limiteur PAR COMPTE (lot S1) : demande absorbée en silence, même réponse.
        if (AuthService::limiteurCompteActif()) {
            $cleCompte = AuthService::cleCompte('password-reset', $email);
            if (RateLimiter::tooManyAttempts($cleCompte, min(3, AuthService::essaisMaxParCompte()))) {
                return $this->ok(['sent' => true, 'courriels_actifs' => ! CourrielsAuthentification::simules()]);
            }
            RateLimiter::hit($cleCompte, 900);
        }
        $token = Str::random(64);
        // Pour les journaux seulement : on y écrit l'identifiant, jamais l'adresse ni le lien, courriel simulé compris.
        $userId = User::query()->where('email', $email)->whereNull('deleted_at')->value('id');

        DB::table('password_reset_tokens')->updateOrInsert(
            ['email' => $email],
            ['token' => hash('sha256', $token), 'created_at' => now()],
        );

        // `config()`, jamais `env()` : avec `config:cache` - que l'entrypoint de
        // production tente a chaque demarrage - le `.env` n'est plus lu, et
        // `env('MOCK_MODE', true)` rendait alors TRUE en production. Le courriel
        // n'etait donc jamais envoye, meme avec un SMTP configure (F40-002).
        // `crm.mock_mail` — meme raison que dans `UsersController::store()` :
        // deverrouiller le courriel ne doit pas obliger a deverrouiller les
        // imports et le scan nocturne. Repli sur `MOCK_MODE` si non pose.
        if (CourrielsAuthentification::simules()) {
            \Log::info('password_reset.simule', ['user_id' => $userId]);
        } else {
            $link = config('app.frontend_url') . '/password-reset?token=' . $token . '&email=' . urlencode($email);

            // 🔴 L'ENVOI NE DOIT PAS POUVOIR CHANGER LA REPONSE.
            //
            // Cette route est ANTI-ENUMERATION : elle rend `sent: true` que
            // l'adresse existe ou non, et c'est tout son interet. Sans ce
            // try/catch, un transport en echec — SMTP injoignable, jeton
            // ZeptoMail refuse, domaine non verifie — la faisait repondre 500.
            // La promesse « toujours la meme reponse » tombait donc au premier
            // incident de messagerie, et l'ecran affichait une erreur serveur
            // pour une demande parfaitement valide.
            try {
                // Transport DEDIE a l'authentification (cf. config/mail.php).
                Mail::mailer(CourrielsAuthentification::mailer())->raw("Réinitialisez votre mot de passe :\n\n{$link}\n\nValide 60 minutes.", function ($m) use ($email) {
                    $m->to($email)->subject('Réinitialisation du mot de passe — Axion CRM Pro');
                });

                // 🔑 TRACE D'ENVOI — meme raison que dans
                // `UsersController::remettreInvitation()` : le 2026-08-24, on ne
                // savait pas repondre a « ce courriel est-il parti ? ». Les
                // journaux ne portaient RIEN, ni succes ni echec, et il a fallu
                // lire la base pour deviner qu'une adresse avait ete mal saisie.
                //
                // ⚠️ LE LIEN N'EST PAS JOURNALISE : il vaut mot de passe pendant
                // une heure, et les journaux sont lus par plus de monde qu'une
                // boite aux lettres. On note QUI et QUAND, jamais QUOI.
                \Log::info('password_reset.envoye', [
                    // `user_id`, jamais l'adresse (revue A09, PR #283) : null
                    // quand l'adresse ne correspond à aucun compte.
                    'user_id' => $userId,
                    'mailer' => CourrielsAuthentification::mailer(),
                ]);
            } catch (\Throwable $e) {
                PanneSansCoordonnee::journaliser('password_reset.envoi_echoue', $e, ['user_id' => $userId]);
            }
        }

        return $this->ok(['sent' => true, 'courriels_actifs' => ! CourrielsAuthentification::simules()]);
    }

    /**
     * @OA\Post(path="/auth/password/reset", tags={"Auth"}, summary="Reset password via token (vérif HIBP)",
     *
     *     @OA\RequestBody(required=true, @OA\JsonContent(required={"email","token","password"},
     *
     *         @OA\Property(property="email", type="string", format="email"),
     *         @OA\Property(property="token", type="string", maxLength=64),
     *         @OA\Property(property="password", type="string", minLength=12),
     *         @OA\Property(property="password_confirmation", type="string"))),
     *
     *     @OA\Response(response=200, description="Reset OK"),
     *     @OA\Response(response=401, description="Token invalide/expiré"),
     *     @OA\Response(response=422, description="Password compromis (HIBP) ou validation"))
     */
    public function reset(Request $request): JsonResponse
    {
        $request->validate([
            'email' => ['required', 'email'],
            'token' => ['required', 'string', 'size:64'],
            'password' => ['required', 'string', 'confirmed', Password::min(12), new NotPwnedPassword],
        ]);

        $email = (string) $request->input('email');
        $tokenHash = hash('sha256', (string) $request->input('token'));

        // Limiteur PAR COMPTE (lot S1) : on ne devine pas un jeton depuis plusieurs
        // adresses. Même réponse qu'un jeton invalide.
        $cleCompte = AuthService::cleCompte('password-reset-essai', $email);
        $limiteCompte = AuthService::limiteurCompteActif();
        if ($limiteCompte && RateLimiter::tooManyAttempts($cleCompte, AuthService::essaisMaxParCompte())) {
            return response()->json(['error' => 'invalid_token'], 401);
        }

        $row = DB::table('password_reset_tokens')->where('email', $email)->first();
        if (! $row || ! hash_equals((string) $row->token, $tokenHash)) {
            if ($limiteCompte) {
                RateLimiter::hit($cleCompte, AuthService::FENETRE_LIMITEUR_COMPTE);
            }

            return response()->json(['error' => 'invalid_token'], 401);
        }

        // -- Expiration : 60 minutes -----------------------------------------
        // Le test precedent etait `now()->diffInMinutes($row->created_at) > 60`.
        // Depuis Carbon 3, `diffIn*()` rend une valeur SIGNEE (`absolute` valait
        // `true` par defaut en Carbon 2, plus depuis). `now()` etant a gauche et la
        // creation dans le passe, le resultat etait TOUJOURS negatif : la
        // comparaison etait toujours fausse et le jeton n'expirait JAMAIS.
        // Mesure : -179,99 pour 3 h, -43 199,98 pour 30 jours (audit 360, F35-005).
        // On compare desormais une date a maintenant, ce qui n'a pas de signe.
        $creeA = $row->created_at ? Carbon::parse($row->created_at) : null;
        if ($creeA === null || $creeA->addMinutes(self::TOKEN_TTL_MINUTES)->isPast()) {
            return response()->json(['error' => 'expired_token'], 401);
        }

        // 🔴 ANTI-REJEU ATOMIQUE (lot S1) : le jeton est RÉCLAMÉ par une suppression
        // conditionnelle AVANT tout effet. Deux requêtes simultanées avec le même jeton
        // passaient toutes deux les contrôles ci-dessus ; une seule supprime la ligne.
        $reclame = DB::table('password_reset_tokens')
            ->where('email', $email)
            ->where('token', $tokenHash)
            ->delete();
        if ($reclame !== 1) {
            return response()->json(['error' => 'invalid_token'], 401);
        }

        // Pas de compte : même réponse qu'un jeton invalide (ne pas révéler l'existence).
        $user = User::query()->where('email', $email)->whereNull('deleted_at')->first();
        if (! $user) {
            return response()->json(['error' => 'invalid_token'], 401);
        }

        // SEC-APP : une seule transaction (mot de passe, « se souvenir », sessions, jetons, liens, appareils de confiance). Erreur => rien ne change.
        $retires = DB::transaction(function () use ($user, $request): int {
            $user->password_hash = Hash::make((string) $request->input('password'));
            $user->failed_login_count = 0;
            $user->last_failed_login_at = null;
            $user->locked_until = null;
            $user->save();

            // -- Couper tous les acces ouverts avec l'ANCIEN mot de passe ---------
            // La reinitialisation ne revoquait rien. C'est pourtant le geste que fait
            // un utilisateur PARCE QU'IL SE CROIT COMPROMIS : il doit fermer la porte.
            // Les sessions web etaient deja couvertes par `AuthenticateSession`
            // (Sanctum compare le hachage du mot de passe stocke en session) ; les
            // jetons d'API, eux, survivaient indefiniment - d'autant que
            // `sanctum.expiration` valait `null`. Mesure (audit 360, F35-006).
            // Même geste que « déconnecter partout » : `sessions_valides_depuis`, jeton « se souvenir », jetons d'API.
            app(DeconnexionPartout::class)->revoquerAcces($user);
            // Les liens de connexion en cours du compte sont consommés.
            DB::table('magic_links')->where('user_id', $user->id)->whereNull('consumed_at')->update(['consumed_at' => now()]);

            // Celui qui réinitialise se croit compromis : TOUS les appareils de confiance sont retirés, cookie compris.
            return app(AppareilsConfiance::class)->retirerTous($user);
        });
        \Log::info('appareils_confiance.retires', ['user_id' => $user->id, 'nombre' => $retires, 'cause' => 'reinitialisation']);

        if (config('session.driver') === 'database') {
            DB::table(config('session.table', 'sessions'))->where('user_id', $user->id)->delete();
        }

        // Diagnostic (constat prod du 2026-10-02) : QUI et QUAND, jamais la valeur.
        \Log::info('password_reset.effectue', ['user_id' => $user->id]);

        return $this->ok(['reset' => true]);
    }
}
