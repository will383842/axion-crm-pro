<?php

namespace App\Envoi\Dkim;

/** Seule mise en œuvre livrée : REFUSE toujours. La création de clé reste donc fermée tant qu'EM-13 n'est pas raccordée. */
final class CodeProprietaireAbsent implements CodeProprietaire
{
    public function disponible(): bool
    {
        return false;
    }

    public function envoyer(string $workspaceId, string $userId, string $geste): bool
    {
        return false;
    }

    public function verifier(string $workspaceId, string $userId, string $geste, #[\SensitiveParameter] string $code): bool
    {
        return false;
    }
}
