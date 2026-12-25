<?php

namespace App\Crm\EspaceApporteur;

use RuntimeException;

/** V4-03 — demande refusée (400). Le code est tout ce que l'appelant apprend ; aucune valeur reçue n'y figure. */
final class RequeteAnnuaireRefusee extends RuntimeException
{
    private function __construct(public readonly string $erreur)
    {
        parent::__construct($erreur);
    }

    public static function invalide(): self
    {
        return new self('requete_invalide');
    }

    public static function filtreRequis(): self
    {
        return new self('filtre_requis');
    }
}
