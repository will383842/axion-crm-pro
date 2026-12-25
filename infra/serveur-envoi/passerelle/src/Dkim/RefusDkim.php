<?php

declare(strict_types=1);

namespace Passerelle\Dkim;

/** Refus d'une création de clé : code HTTP et mot fixe, jamais un chemin ni un contenu. */
final class RefusDkim extends \RuntimeException
{
    public function __construct(int $statut, string $erreur)
    {
        parent::__construct($erreur, $statut);
    }
}
