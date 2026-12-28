<?php

namespace App\Services\Auth;

/**
 * Les courriels qui portent un lien (connexion, réinitialisation, invitation) partent-ils vraiment, ou sont-ils simulés ?
 * Simulé : rien n'est remis à un transport, et le journal ne garde qu'un identifiant. Une seule réponse pour tous les appelants.
 */
final class CourrielsAuthentification
{
    /** @param  string  $drapeau  le réglage de simulation de l'appelant (`crm.mock_mail` ou `crm.mock_mode`) */
    public static function simules(string $drapeau = 'crm.mock_mail'): bool
    {
        // Même résolution que `Mail::mailer()` : un nom vide désigne le mailer par défaut.
        $mailer = (string) (config('mail.auth_mailer') ?: config('mail.default'));

        return (bool) config($drapeau, true) || self::ecritAuJournal($mailer, []);
    }

    /**
     * Vrai si ce mailer, ou l'un de ses secours, écrit les messages dans le journal. Un mailer inconnu n'est pas un journal :
     * l'envoi échoue alors comme une panne, et se voit comme telle.
     *
     * @param  list<string>  $vus  mailers déjà parcourus (un secours qui se cite lui-même ne boucle pas)
     */
    private static function ecritAuJournal(string $mailer, array $vus): bool
    {
        if (in_array($mailer, $vus, true)) {
            return false;
        }
        if (config("mail.mailers.{$mailer}.transport") === 'log') {
            return true;
        }
        foreach ((array) config("mail.mailers.{$mailer}.mailers", []) as $suivant) {
            if (is_string($suivant) && self::ecritAuJournal($suivant, [...$vus, $mailer])) {
                return true;
            }
        }

        return false;
    }
}
