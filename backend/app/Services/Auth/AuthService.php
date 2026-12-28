<?php

namespace App\Services\Auth;

use App\Crm\Journal\JournalActions;
use App\Models\User;
use App\Services\Auth\CodeCourriel\CodesConnexionCourriel;
use App\Support\EmpreinteIp;
use App\Support\PrefixeIp;
use App\Support\WorkspaceContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * Service orchestrant la connexion Sanctum SPA :
 * - plafond 5/min par IP+adresse (RateLimiter "login"), en plus du `throttle:login` de la route
 * - vérifie le verrou de compte, PUIS les identifiants
 * - démarre la session web (cookie HttpOnly + Secure + SameSite=lax)
 * - retourne `{user, requires_2fa}` ; la 2FA est exigée si `totp_enabled_at` est non nul
 */
class AuthService
{
    public const MAX_FAILED_ATTEMPTS = 10;

    public const LOCK_DURATION_SECONDS = 86400; // 24 h

    /**
     * Au-delà de ce silence, les échecs précédents sont oubliés.
     *
     * 🔴 Sans fenêtre d'oubli, `failed_login_count` ne redescendait JAMAIS autrement
     * que par une connexion réussie ou une réinitialisation. Dix fautes de frappe
     * étalées sur six mois verrouillaient donc un compte légitime pour 24 h, et la
     * cause était introuvable. Mesuré le 2026-08-19 (audit 360, F35-012).
     */
    public const FAILURE_MEMORY_SECONDS = 1800; // 30 min

    /**
     * Hachage bcrypt d'une valeur qui n'est le mot de passe de personne.
     *
     * 🔴 ÉNUMÉRATION DE COMPTES PAR LE TEMPS. `Hash::check()` n'était appelé que si
     * l'utilisateur existait : une adresse inconnue répondait sans travail
     * cryptographique, une adresse connue payait un bcrypt de coût 12. Les corps de
     * réponse étaient identiques, les durées ne l'étaient pas — et un écart de temps
     * est une énumération aussi. On paie donc toujours le même prix.
     * Mesuré le 2026-08-19 (audit 360, F35-009).
     */
    /** @var array<string, string> hachage factice, mémorisé PAR COÛT bcrypt */
    private static array $hachagesFactices = [];

    /**
     * Un hachage valide, du MÊME coût que ceux de la base, qui n'est le mot de
     * passe de personne.
     *
     * Figer une constante en dur donnerait un coût différent de
     * `hashing.bcrypt.rounds` et déplacerait simplement l'écart de temps au lieu
     * de le supprimer. On mémorise donc par coût : calculer le hachage à chaque
     * tentative doublerait le travail, mais le mémoriser sans tenir compte du
     * coût rendrait la mesure fausse dès que la configuration change.
     */
    private function hachageFactice(): string
    {
        $cout = (string) config('hashing.bcrypt.rounds', 12);

        return self::$hachagesFactices[$cout] ??= Hash::make('aucun-compte-ne-porte-ce-mot-de-passe');
    }

    /** Fenêtre du limiteur par compte, en secondes (15 min). */
    public const FENETRE_LIMITEUR_COMPTE = 900;

    /**
     * Le limiteur PAR COMPTE (lot S1) est-il actif ? Éteint par défaut : le plafond
     * par adresse suffit tant qu'on n'a pas décidé de l'allumer en production.
     * Retour arrière : `crm.auth_limiteur_compte` = false.
     */
    public static function limiteurCompteActif(): bool
    {
        return (bool) config('crm.auth_limiteur_compte', false);
    }

    /** Nombre d'essais tolérés par compte et par fenêtre, toutes adresses confondues. */
    public static function essaisMaxParCompte(): int
    {
        return max(1, (int) config('crm.auth_limite_compte_essais', 8));
    }

    /**
     * Clé de limiteur d'un compte. L'adresse est normalisée puis hachée : elle ne
     * s'écrit jamais en clair dans le cache, et la clé existe que le compte existe ou non
     * (sans quoi le limiteur révélerait l'existence du compte).
     */
    public static function cleCompte(string $portee, string $email): string
    {
        return $portee . ':compte:' . sha1(strtolower(trim($email)));
    }

    /**
     * @return array{user: User, requires_2fa: bool}
     */
    public function attemptLogin(Request $request, string $email, string $password, bool $remember = false): array
    {
        $throttleKey = 'login:' . PrefixeIp::de($request->ip()) . ':' . strtolower($email);
        if (RateLimiter::tooManyAttempts($throttleKey, 5)) {
            self::journaliserEchec('limite_essais', $request);
            throw ValidationException::withMessages([
                'email' => __('auth.throttle', ['seconds' => RateLimiter::availableIn($throttleKey)]),
            ]);
        }

        // Limiteur PAR COMPTE : plusieurs adresses qui visent le même compte.
        // Même message pour un compte inconnu (la clé ne dépend pas de l'existence).
        $cleCompte = self::cleCompte('login', $email);
        $limiteCompte = self::limiteurCompteActif();
        if ($limiteCompte && RateLimiter::tooManyAttempts($cleCompte, self::essaisMaxParCompte())) {
            self::journaliserEchec('limite_essais_compte', $request);
            throw ValidationException::withMessages([
                'email' => __('auth.throttle', ['seconds' => RateLimiter::availableIn($cleCompte)]),
            ]);
        }

        /** @var User|null $user */
        $user = User::query()->where('email', $email)->whereNull('deleted_at')->first();

        // ── 1. Le verrou d'abord. ────────────────────────────────────────────
        // Il était vérifié APRÈS `Hash::check()` : un compte verrouillé continuait
        // donc de payer un bcrypt par tentative (levier d'épuisement CPU) et son
        // compteur d'échecs continuait de monter. Le verrou doit couper avant.
        if ($user && $user->locked_until && $user->locked_until->isFuture()) {
            RateLimiter::hit($throttleKey, 60);
            if ($limiteCompte) {
                RateLimiter::hit($cleCompte, self::FENETRE_LIMITEUR_COMPTE);
            }
            $verrou = ValidationException::withMessages([
                'email' => __('auth.locked', ['until' => $user->locked_until->toIso8601String()]),
            ]);
            self::journaliserEchec('verrouille', $request, $user);
            throw $verrou;
        }

        // Verrou expiré : on repart de zéro, sans quoi la 11ᵉ tentative reverrouille
        // aussitôt le compte que les 24 h viennent de libérer.
        if ($user && $user->locked_until && $user->locked_until->isPast()) {
            $user->forceFill(['locked_until' => null, 'failed_login_count' => 0])->save();
        }

        // ── 2. Le mot de passe, au même coût pour tout le monde. ─────────────
        $hachage = ($user && $user->password_hash) ? $user->password_hash : $this->hachageFactice();
        $motDePasseValide = Hash::check($password, $hachage);

        if (! $user || ! $user->password_hash || ! $motDePasseValide) {
            RateLimiter::hit($throttleKey, 60);
            if ($limiteCompte) {
                RateLimiter::hit($cleCompte, self::FENETRE_LIMITEUR_COMPTE);
            }
            if ($user) {
                $this->enregistrerEchec($user);
            }
            self::journaliserEchec(
                $user ? 'mot_de_passe' : 'compte_inconnu',
                $request,
                $user,
                $user && ! $user->password_hash ? ['aucun_mot_de_passe_defini' => true] : [],
            );
            throw ValidationException::withMessages(['email' => __('auth.failed')]);
        }

        // ── 3. Succès. ───────────────────────────────────────────────────────
        RateLimiter::clear($throttleKey);
        $user->forceFill([
            'failed_login_count' => 0,
            'last_failed_login_at' => null,
            'locked_until' => null,
            'last_login_at' => now(),
            'last_login_ip' => $request->ip(),
            'last_login_user_agent' => substr((string) $request->userAgent(), 0, 255),
        ])->save();

        Auth::login($user, $remember);
        $request->session()->regenerate();
        MarquesSession::oublier($request);
        // L8-05 : marque d'ouverture, comparée à `users.sessions_valides_depuis`.
        $request->session()->put('connecte_le', DeconnexionPartout::marqueOuverture($user));
        // Secours de connexion : son code ne vaut que dans une session ouverte par le mot de passe.
        SecoursDoubleAuth::marquerMotDePasse($request, $user);
        self::journaliserConnexion('mot_de_passe', $request, $user);

        return [
            'user' => $user->fresh(),
            'requires_2fa' => CodesConnexionCourriel::methode($user) !== null,
        ];
    }

    /**
     * Incrémente le compteur d'échecs, en oubliant ceux qui sont trop anciens,
     * et verrouille le compte au seuil.
     */
    private function enregistrerEchec(User $user): void
    {
        $dernier = $user->last_failed_login_at;
        $oublie = $dernier === null
            || $dernier->lt(now()->subSeconds(self::FAILURE_MEMORY_SECONDS));

        $compte = $oublie ? 1 : ((int) ($user->failed_login_count ?? 0)) + 1;

        $user->failed_login_count = $compte;
        $user->last_failed_login_at = now();

        if ($compte >= self::MAX_FAILED_ATTEMPTS) {
            $user->locked_until = now()->addSeconds(self::LOCK_DURATION_SECONDS);
        }

        $user->save();
    }

    /**
     * DIAGNOSTIC — chaque échec de connexion, avec sa cause CATÉGORISÉE.
     *
     * Constat prod du 2026-10-02 : le propriétaire ne parvenait plus à se
     * connecter après une réinitialisation RÉUSSIE, et les journaux ne disaient
     * rien — impossible de distinguer un mot de passe faux (gestionnaire du
     * navigateur qui pré-remplit l'ancien), un compte verrouillé, un plafond
     * d'essais ou une session absente. Une ligne `info` par échec, sans le mot
     * de passe ni son hachage — jamais.
     *
     * 🔴 NI L'ADRESSE TAPÉE (revue sécurité A09, PR #283) : un mot de passe
     * collé par erreur dans le champ e-mail finirait en clair dans les journaux,
     * et une adresse inconnue est une donnée personnelle d'un tiers. Seuls la
     * catégorie et l'`user_id` d'un compte EXISTANT sont écrits.
     *
     * Causes : `compte_inconnu`, `mot_de_passe`, `verrouille`, `limite_essais`,
     * `session_absente_419` (posée par `AuthController` et le rendu des 419).
     *
     * @param  array<string, mixed>  $extra
     */
    public static function journaliserEchec(string $cause, Request $request, ?User $user = null, array $extra = []): void
    {
        Log::info('auth.login.echec', [
            'cause' => $cause,
            'user_id' => $user?->id,
            'ip' => $request->ip(),
            'failed_login_count' => $user?->failed_login_count,
        ] + $extra);
    }

    /**
     * L8-07 — une ligne `connexion` dans le journal métier à chaque connexion réussie (l'éventuel
     * second facteur vient APRÈS). NON BLOQUANT, à l'inverse de L8-03 : un journal en panne ne ferme
     * pas la porte. La transaction isole l'échec, le contexte d'espace sert la RLS. Ni IP ni
     * navigateur en clair : une empreinte, et un libellé tiré d'une liste fermée.
     */
    public static function journaliserConnexion(string $methode, Request $request, User $user): void
    {
        $espace = WorkspaceContext::validIdOrNull($user->current_workspace_id);
        if ($espace === null) {
            return; // une ligne du journal appartient toujours à un espace
        }

        try {
            WorkspaceContext::run($espace, fn () => DB::transaction(
                fn () => app(JournalActions::class)->ecrire('connexion', 'user', (string) $user->getKey(), [
                    'methode' => $methode,
                    'appareil' => self::appareil((string) $request->userAgent()),
                    'empreinte_ip' => EmpreinteIp::de($request->ip()),
                ]),
            ));
        } catch (\Throwable $e) {
            Log::warning('auth.login.journal_indisponible', ['user_id' => $user->id, 'exception' => $e::class]);
        }
    }

    /** « Navigateur sur système », tiré de listes fermées : l'en-tête brut est un texte libre d'un tiers. */
    private static function appareil(string $agent): string
    {
        $trouver = static function (array $motifs) use ($agent): ?string {
            foreach ($motifs as $motif => $nom) {
                if (preg_match('/' . $motif . '/i', $agent) === 1) {
                    return $nom;
                }
            }

            return null;
        };

        // L'ordre compte : Edge et Opera s'annoncent aussi « Chrome », Chrome aussi « Safari »,
        // un iPhone aussi « Mac OS X », Android aussi « Linux ».
        $navigateur = $trouver(['Edg' => 'Edge', 'OPR\/' => 'Opera', 'Firefox|FxiOS' => 'Firefox', 'Chrome|CriOS' => 'Chrome', 'Safari' => 'Safari']);
        $systeme = $trouver(['iPhone|iPad' => 'iOS', 'Android' => 'Android', 'Windows' => 'Windows', 'Mac OS X' => 'macOS', 'Linux' => 'Linux']);

        return ($navigateur ?? 'Navigateur inconnu') . ' sur ' . ($systeme ?? 'système inconnu');
    }

    public function logout(Request $request): void
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
    }
}
