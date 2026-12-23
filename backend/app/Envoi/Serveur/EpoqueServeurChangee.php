<?php

namespace App\Envoi\Serveur;

use RuntimeException;

/** Pendant une reprise demandée par un humain : la passerelle a une nouvelle époque (base recréée), à lire depuis son début. */
final class EpoqueServeurChangee extends RuntimeException
{
    public function __construct(public readonly string $epoque)
    {
        parent::__construct('époque de la passerelle changée.');
    }
}
