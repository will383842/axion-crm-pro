<?php

namespace App\Services\Auth;

use App\Crm\Console\ConsoleAccess;
use App\Crm\Journal\JournalActions;
use App\Models\User;
use App\Services\Auth\CodeCourriel\AppareilsConfiance;
use App\Services\Auth\CodeCourriel\CodesConnexionCourriel;
use App\Socle\Alertes\CanalEmail;
use App\Support\WorkspaceContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;

/**
 * Secours de connexion : quand le téléphone et les codes de secours sont perdus.
 *
 * La double authentification n'est jamais retirée. Un code à usage unique part à l'adresse du compte ; il ne vaut qu'APRÈS le mot de
 * passe, dans la même session, et oblige à réinscrire un téléphone avant tout autre écran. Il n'est pas un code de confirmation
 * ({@see ConfirmationForte} ne le connaît pas).
 *
 * Ni le code, ni une adresse, ni un identifiant ne sont écrits dans un journal ou une exception.
 */
class SecoursDoubleAuth
{
    /** Durée de vie du code envoyé. */
    public const DUREE_S = 1200;

    /** Temps laissé pour réinscrire un téléphone après usage du code. */
    public const REINSCRIPTION_S = 1800;

    /** Marque de session posée par la seule connexion par mot de passe (elle porte le compte). */
    private const MARQUE_MOT_DE_PASSE = MarquesSession::MOT_DE_PASSE;

    private const MARQUE_SECOURS = MarquesSession::SECOURS;

    public function __construct(
        private readonly JournalActions $journal,
        private readonly CanalEmail $canal,
    ) {}

    public static function marquerMotDePasse(Request $request, User $user): void
    {
        $request->session()->put(self::MARQUE_MOT_DE_PASSE, (string) $user->getKey());
    }

    /** Lecture seule : le secours pourrait-il partir ? N'exige pas encore la double authentification du compte. */
    public function pret(): bool
    {
        $espace = ConsoleAccess::espacePrincipalId();
        if ($espace === null || ! $this->courrierPret()) {
            return false;
        }

        return WorkspaceContext::run($espace, function () use ($espace): bool {
            $inscrits = count($this->comptesInscrits($espace));

            return $inscrits === 1 || ($inscrits === 0 && DernierProprietaire::actifs($espace)->count() === 1);
        });
    }

    /**
     * Ferme les accès du compte puis lui envoie un code. Faux : rien n'est utilisable (le motif reste au journal du serveur).
     */
    public function emettre(): bool
    {
        $espace = ConsoleAccess::espacePrincipalId();
        if ($espace === null) {
            return $this->refuser('espace');
        }

        return WorkspaceContext::run($espace, function () use ($espace): bool {
            $comptes = $this->comptesInscrits($espace);
            if (count($comptes) !== 1) {
                return $this->refuser('comptes');
            }
            if (! $this->courrierPret()) {
                return $this->refuser('courrier');
            }

            // Journal d'abord et strict : s'il échoue, rien n'est fermé et aucun code ne part.
            $compte = DB::transaction(function () use ($comptes): User {
                $compte = User::query()->whereKey($comptes[0]->getKey())->lockForUpdate()->firstOrFail();
                $this->journal->ecrire('compte.double_auth.secours.emis', 'user', (string) $compte->getKey());
                app(DeconnexionPartout::class)->revoquerAcces($compte);
                app(AppareilsConfiance::class)->retirerTous($compte);
                DB::table('magic_links')->where('user_id', $compte->getKey())->whereNull('consumed_at')->update(['consumed_at' => now()]);

                return $compte;
            });

            $code = Str::random(10);
            Cache::put($this->cleCode($compte), [
                'code' => $this->empreinte($code),
                'mot_de_passe' => $this->empreinte((string) $compte->password_hash),
            ], self::DUREE_S);
            // Des essais ratés avant le secours ne doivent pas bloquer le propriétaire.
            RateLimiter::clear('connexion-2fa|' . $compte->getKey());

            $remis = $this->canal->envoyerA(
                (string) $compte->email,
                'Axion CRM Pro : votre code de secours',
                "Votre code de secours : {$code}\n\n"
                . "Il est valable 20 minutes et ne sert qu'une fois.\n"
                . "Connectez-vous avec votre mot de passe, puis choisissez « Utiliser un code de secours ».\n\n"
                . "Vous n'avez rien demandé ? N'utilisez pas ce code, changez votre mot de passe GitHub et fermez ses sessions.",
            );
            if (! $remis) {
                Cache::forget($this->cleCode($compte));

                return $this->refuser('envoi');
            }

            return true;
        });
    }

    /** Le code envoyé ouvre la réinscription, une seule fois, et seulement après le mot de passe dans cette session. */
    public function consommer(Request $request, User $user, string $code): bool
    {
        if (! $request->hasSession()
            || $request->session()->get(self::MARQUE_MOT_DE_PASSE) !== (string) $user->getKey()
            || CodesConnexionCourriel::methode($user) !== 'totp') {
            return false;
        }

        $attendu = Cache::get($this->cleCode($user));
        $espace = ConsoleAccess::espacePrincipalId();
        if ($espace === null
            || ! is_array($attendu)
            || ! hash_equals((string) ($attendu['code'] ?? ''), $this->empreinte($code))
            || ! hash_equals((string) ($attendu['mot_de_passe'] ?? ''), $this->empreinte((string) $user->password_hash))) {
            return false;
        }

        // Écriture atomique : deux requêtes simultanées ne passent pas toutes les deux.
        if (! Cache::add('secours-double-auth-servi|' . $user->getKey() . '|' . $this->empreinte($code), true, self::DUREE_S)) {
            return false;
        }
        Cache::forget($this->cleCode($user));

        // Le téléphone perdu et les anciens codes de secours ne valent plus rien. `totp_enabled_at` reste posé : le mot de passe
        // seul n'ouvre toujours rien ailleurs. Ce qui s'est ouvert depuis l'envoi du code est refermé.
        WorkspaceContext::run($espace, fn () => DB::transaction(function () use ($user): void {
            $this->journal->ecrire('compte.double_auth.secours.utilise', 'user', (string) $user->getKey());
            $user->forceFill([
                'totp_secret' => (new Google2FA)->generateSecretKey(),
                'totp_recovery_codes' => [],
                'first_login_completed_at' => null,
            ])->save();
            app(DeconnexionPartout::class)->revoquerAcces($user);
            app(AppareilsConfiance::class)->retirerTous($user);
        }));

        $request->session()->regenerate();
        // La révocation vient de dater les sessions : celle-ci reçoit une marque postérieure.
        $user->refresh();
        $request->session()->put('connecte_le', DeconnexionPartout::marqueOuverture($user));
        $request->session()->put(MarquesSession::SECOND_FACTEUR, now()->toIso8601String());
        $request->session()->put(self::MARQUE_SECOURS, [
            'compte' => (string) $user->getKey(),
            'jusqua' => now()->getTimestamp() + self::REINSCRIPTION_S,
        ]);

        // Simple avertissement : son échec ne change rien (le canal ne lève pas).
        $this->canal->envoyerA(
            (string) $user->email,
            'Axion CRM Pro : un code de secours a servi',
            "Un code de secours vient d'ouvrir votre compte. Un nouveau téléphone doit être inscrit avant tout autre écran.\n\n"
            . "Ce n'était pas vous ? Changez tout de suite votre mot de passe du CRM et celui de GitHub.",
        );

        return true;
    }

    /** Cette session vient-elle d'entrer par le secours, sans avoir encore réinscrit de téléphone ? */
    public function enCours(Request $request): bool
    {
        $user = $request->user();
        if (! $user instanceof User || ! $request->hasSession() || $user->first_login_completed_at !== null) {
            return false;
        }
        $marque = $request->session()->get(self::MARQUE_SECOURS);

        return is_array($marque)
            && ($marque['compte'] ?? null) === (string) $user->getKey()
            && (int) ($marque['jusqua'] ?? 0) > now()->getTimestamp();
    }

    /** Le téléphone est réinscrit : à appeler dans la transaction de la confirmation (journal strict). */
    public function terminer(Request $request, User $user): void
    {
        // Même espace que `.utilise`, quel que soit l'espace courant du compte.
        WorkspaceContext::run(
            (string) ConsoleAccess::espacePrincipalId(),
            fn () => $this->journal->ecrire('compte.double_auth.secours.reinscrit', 'user', (string) $user->getKey()),
        );
        $request->session()->forget(self::MARQUE_SECOURS);
    }

    /**
     * Les propriétaires de l'espace principal dont la méthode effective est l'application. Contexte d'espace posé par l'appelant.
     *
     * @return list<User>
     */
    private function comptesInscrits(string $espace): array
    {
        $ids = DernierProprietaire::actifs($espace)->whereNotNull('u.totp_enabled_at')->pluck('uw.user_id')->all();

        return array_values(User::query()->whereIn('id', $ids)->get()
            ->filter(static fn (User $u): bool => CodesConnexionCourriel::methode($u) === 'totp')
            ->all());
    }

    private function courrierPret(): bool
    {
        return ! CourrielsAuthentification::simules() && CanalEmail::transportSur();
    }

    private function cleCode(User $user): string
    {
        return 'secours-double-auth|' . $user->getKey();
    }

    private function empreinte(string $valeur): string
    {
        return hash_hmac('sha256', $valeur, (string) config('app.key'));
    }

    private function refuser(string $motif): bool
    {
        Log::warning('secours_double_auth.refuse', ['motif' => $motif]);

        return false;
    }
}
