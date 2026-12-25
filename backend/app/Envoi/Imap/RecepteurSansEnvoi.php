<?php

namespace App\Envoi\Imap;

/**
 * Maillon qui sait agir sur une réponse dont l'envoi d'origine est INCONNU : seule l'adresse de l'expéditeur est visée, jamais une autre.
 * Séparé de `RecepteurRetours` : les autres maillons (CRM, freins) comptent par envoi et n'ont rien à en faire.
 */
interface RecepteurSansEnvoi
{
    /** `$stop` vrai : l'adresse est mise à l'écart (opposition) ; faux (doute) : ses séquences sont suspendues, une personne lit. */
    public function recevoirSansEnvoi(string $workspaceId, string $adresse, bool $stop): void;
}
