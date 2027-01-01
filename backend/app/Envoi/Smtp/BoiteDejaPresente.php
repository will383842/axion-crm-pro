<?php

namespace App\Envoi\Smtp;

use RuntimeException;

/** L'espace a déjà une boîte d'envoi à cette adresse (casse ignorée) : rien n'est écrit. */
final class BoiteDejaPresente extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Cette adresse d’envoi existe déjà dans cet espace.');
    }
}
