<?php

namespace App\Services\Auth;

use App\Crm\Journal\JournalActions;
use App\Models\User;
use App\Support\PanneSansCoordonnee;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/**
 * Magic Link (passwordless) :
 * - utilise table `magic_links` (token_hash sha256, expires_at 15 min)
 * - lien plain envoyé par email — jamais stocké côté serveur
 * - one-shot (consumed_at non null après usage)
 */
class MagicLinkService
{
    public const TTL_MINUTES = 15;

    /** Le serveur envoie-t-il les liens de connexion ? Un réglage, le même pour toute adresse : il ne dit rien d'un compte. */
    public static function courrielsActifs(): bool
    {
        return ! CourrielsAuthentification::simules('crm.mock_mode');
    }

    public function issue(string $email, ?string $ip = null): void
    {
        $user = User::query()->where('email', $email)->whereNull('deleted_at')->first();

        if ($user === null) {
            // Adresse inconnue : on ne revele rien a l'appelant (la reponse du
            // controleur est identique dans les deux cas), et surtout ON N'ECRIT
            // RIEN.
            //
            // Une ligne etait inseree meme sans compte, avec `user_id` a NULL. Or
            // `consume()` retrouvait l'utilisateur PAR ADRESSE : un lien emis pour
            // une adresse sans compte devenait utilisable des que le compte etait
            // cree, dans les 15 minutes. Quiconque connaissait l'adresse d'un futur
            // collaborateur pouvait ainsi preparer un lien et prendre sa session.
            // Accessoirement, la table grossissait sans borne (3 insertions par
            // minute et par IP, aucune purge) en stockant adresse et IP du
            // demandeur - donnees personnelles. Mesure (audit 360, F35-013).
            // Le journal garde une empreinte courte (à clé) : de quoi rapprocher deux demandes, pas l'adresse.
            \Log::info('Lien magique demande pour une adresse inconnue', ['empreinte' => substr(app(JournalActions::class)->empreinte($email), 0, 16)]);

            return;
        }

        $token = Str::random(64);
        $tokenHash = hash('sha256', $token);

        DB::table('magic_links')->insert([
            'id' => (string) Str::uuid(),
            'user_id' => $user->id,
            'email' => $email,
            'token_hash' => $tokenHash,
            'ip' => $ip,
            'expires_at' => now()->addMinutes(self::TTL_MINUTES),
            'created_at' => now(),
        ]);

        $link = config('app.frontend_url', 'https://app.localhost') . '/magic-link/verify?token=' . $token;

        // `config()`, jamais `env()` : avec `config:cache` - que l'entrypoint de
        // production tente a chaque demarrage - le `.env` n'est plus lu, et
        // `env('MOCK_MODE', true)` rendait alors TRUE en production. Le courriel
        // n'etait donc jamais envoye, meme avec un SMTP configure (F40-002).
        if (! self::courrielsActifs()) {
            // Courriel simulé : le journal dit pour quel compte, jamais l'adresse ni le lien.
            \Log::info('magic_link.simule', ['user_id' => $user->id]);

            return;
        }

        // Transport DEDIE a l'authentification : la decision « MAIL_MAILER reste
        // log » est respectee pour le courrier commercial, sans couper la seule
        // porte de secours d'un compte (cf. config/mail.php).
        // Une panne d'envoi ne change pas la réponse, comme au mot de passe oublié : elle va au journal, sans l'adresse.
        try {
            Mail::mailer(CourrielsAuthentification::mailer())->raw("Connexion à Axion CRM Pro :\n\n{$link}\n\nLien valable 15 minutes, à usage unique.", function ($m) use ($email) {
                $m->to($email)->subject('Lien de connexion Axion CRM Pro');
            });
        } catch (Throwable $e) {
            PanneSansCoordonnee::journaliser('magic_link.envoi_echoue', $e, ['user_id' => $user->id]);
        }
    }

    public function consume(string $token): ?User
    {
        $tokenHash = hash('sha256', $token);

        // 🔴 ANTI-REJEU ATOMIQUE (lot S1). « Lire puis marquer consommé » laissait deux
        // requêtes simultanées lire toutes deux la ligne libre, et ouvrir deux sessions
        // avec un seul lien. Un seul UPDATE conditionnel désigne UN gagnant : la base
        // sérialise les écritures, les perdants ne modifient aucune ligne.
        $row = DB::selectOne(
            'UPDATE magic_links SET consumed_at = ? WHERE token_hash = ? AND consumed_at IS NULL AND expires_at > ? RETURNING user_id',
            [now(), $tokenHash, now()],
        );

        if (! $row) {
            return null;
        }

        // On resout par `user_id`, jamais par adresse : un lien vaut pour LE compte
        // auquel il a ete emis, pas pour le compte qui portera cette adresse plus
        // tard (F35-013).
        if ($row->user_id === null) {
            return null;
        }

        return User::query()->where('id', $row->user_id)->whereNull('deleted_at')->first();
    }
}
