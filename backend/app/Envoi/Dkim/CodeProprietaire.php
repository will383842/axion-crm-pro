<?php

namespace App\Envoi\Dkim;

/**
 * EM-14 — code à usage unique envoyé au PROPRIÉTAIRE de l'espace (10 minutes, 5 essais). `$geste` lie le code à UN domaine, UNE clé et UN
 * sélecteur. En service : {@see CodeProprietaireUsageUnique} ; repli qui refuse toujours : {@see CodeProprietaireAbsent}.
 */
interface CodeProprietaire
{
    /** Un code peut-il être envoyé ? Sans réseau : lu à l'affichage. */
    public function disponible(): bool;

    /**
     * @param  string  $quoi  suite de « Votre code pour … » : le courriel dit exactement ce que le code autorise
     * @return bool faux : rien n'est parti
     *
     * @throws RefusDkim refus qui a sa propre phrase (trop de codes, courriel en panne…)
     */
    public function envoyer(string $workspaceId, string $userId, string $geste, string $quoi): bool;

    /** Vrai une seule fois par code : le consomme. */
    public function verifier(string $workspaceId, string $userId, string $geste, #[\SensitiveParameter] string $code): bool;
}
