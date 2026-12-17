<?php

namespace App\Envoi\Reponses;

/** Décision du classeur : `auto` = classée ET écartée du frein humain (règles sans équivoque) ; sinon simple suggestion. */
final class ResultatClassement
{
    public function __construct(
        public readonly string $classement,
        public readonly int $confiance,
        public readonly bool $auto,
        public readonly string $motif,
    ) {}
}
