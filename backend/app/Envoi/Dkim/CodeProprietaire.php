<?php

namespace App\Envoi\Dkim;

/**
 * EM-14 — code à usage unique envoyé au PROPRIÉTAIRE de l'espace (10 minutes, 5 essais). `$geste` lie le code à UN domaine et UNE clé.
 *
 * RACCORD À FAIRE avec la fiche EM-13 (`App\Envoi\Serveur\Acces\ChangementAccesServeur`, table `envoi_serveurs_acces`). Son code n'est
 * pas réutilisable tel quel : la table n'admet que les gestes « pose » et « retire », et confirmer change l'accès au serveur dans la même
 * transaction. Il faut d'abord, dans EM-13, en sortir l'envoi et la vérification du code pour un geste quelconque ; puis une classe d'ici
 * l'appelle et remplace {@see CodeProprietaireAbsent} dans `TransportServiceProvider`. À garder : essai compté AVANT la comparaison, usage
 * unique même pour deux requêtes simultanées, code lié à l'espace, à la personne et au geste, courriel au propriétaire, jamais journalisé.
 */
interface CodeProprietaire
{
    /** Un code peut-il être envoyé ? Sans réseau : lu à l'affichage. */
    public function disponible(): bool;

    /** Faux : rien n'est parti. */
    public function envoyer(string $workspaceId, string $userId, string $geste): bool;

    /** Vrai une seule fois par code : le consomme. */
    public function verifier(string $workspaceId, string $userId, string $geste, #[\SensitiveParameter] string $code): bool;
}
