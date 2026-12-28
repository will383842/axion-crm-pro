<?php

namespace App\Services\Auth;

/**
 * Les courriels qui portent un lien (connexion, réinitialisation, invitation) : partent-ils vraiment, et par quel transport ?
 * Simulé : rien n'est remis à un transport, et le journal ne garde qu'un identifiant. Une seule réponse pour tous les appelants.
 */
final class CourrielsAuthentification
{
    /** @param  string  $drapeau  le réglage de simulation de l'appelant (`crm.mock_mail` ou `crm.mock_mode`) */
    public static function simules(string $drapeau = 'crm.mock_mail'): bool
    {
        return (bool) config($drapeau, true) || self::mailer() === null;
    }

    /**
     * Le mailer à employer, jamais `log`. Un groupe (`failover`, `roundrobin`) qui contient `log` est remplacé par son premier vrai
     * transport ; un groupe sans `log` est employé tel quel. Null : il n'y a que `log`.
     */
    public static function mailer(): ?string
    {
        // Même résolution que `Mail::mailer()` : un nom vide désigne le mailer par défaut.
        return self::sansJournal((string) (config('mail.auth_mailer') ?: config('mail.default')), []);
    }

    /**
     * Un mailer inconnu est rendu tel quel : l'envoi échoue alors comme une panne, et se voit comme telle.
     *
     * @param  list<string>  $vus  mailers déjà parcourus (un groupe qui se cite lui-même ne boucle pas)
     */
    private static function sansJournal(string $mailer, array $vus): ?string
    {
        if (in_array($mailer, $vus, true) || config("mail.mailers.{$mailer}.transport") === 'log') {
            return null;
        }
        $suivants = array_values(array_filter((array) config("mail.mailers.{$mailer}.mailers", []), 'is_string'));
        $resolus = array_map(fn (string $suivant): ?string => self::sansJournal($suivant, [...$vus, $mailer]), $suivants);

        return $resolus === $suivants ? $mailer : array_values(array_filter($resolus))[0] ?? null;
    }
}
