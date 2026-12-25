<?php

namespace App\Envoi\Imap;

/**
 * Retrouve un message ENVOYÉ par son Message-ID. Interface seule : le registre
 * des messages envoyés est tenu par le lot d'injection ; tant qu'il n'est pas
 * branché, tout retour va dans la file « à rattacher » (jamais d'effet auto).
 */
interface RegistreMessagesEnvoyes
{
    /** @param list<string> $messageIds sans chevrons, par ordre de préférence */
    public function retrouver(string $workspaceId, array $messageIds): ?MessageOrigine;

    /**
     * Dernier message envoyé à cette adresse (de préférence depuis cette boîte), pour une demande de désinscription par le lien
     * `mailto:` : elle ne cite aucun Message-ID. Null si l'on n'a jamais écrit à cette adresse.
     */
    public function dernierEnvoiA(string $workspaceId, string $adresse, string $boite): ?MessageOrigine;

    /** Rattachement par un jeton VERP DÉJÀ vérifié (`Verp`) : l'injection → son message d'origine. */
    public function retrouverParInjection(string $workspaceId, string $idInjection): ?MessageOrigine;
}
