<?php

namespace App\Crm\SuiviBoites;

/** Les en-têtes d'un message envoyé, EN MÉMOIRE seulement : ce qui n'est pas retenu n'est écrit nulle part. */
final class MessageEnvoye
{
    /** @param  list<string>  $destinataires  adresses en minuscules, sans doublon (À, Cc, Cci) */
    public function __construct(
        public readonly int $uid,
        public readonly string $messageId,
        public readonly array $destinataires,
        public readonly string $objet,
        public readonly \DateTimeImmutable $partiLe,
        public readonly ?int $taille,
    ) {}
}
