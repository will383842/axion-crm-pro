<?php

namespace App\Envoi\Dkim;

/** Repli quand le code ne peut pas être émis (`TransportServiceProvider`) : REFUSE toujours, la création de clé reste donc fermée. */
final class CodeProprietaireAbsent implements CodeProprietaire
{
    public function disponible(): bool
    {
        return false;
    }

    public function envoyer(string $workspaceId, string $userId, string $geste, string $quoi): bool
    {
        return false;
    }

    public function verifier(string $workspaceId, string $userId, string $geste, #[\SensitiveParameter] string $code): bool
    {
        return false;
    }
}
