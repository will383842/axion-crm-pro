<?php

namespace Tests\Support;

/** Réponses des points de test des listes noires, pour les faux résolveurs : la preuve demandée par `SurveillanceListes`. */
final class PointsDeTestListes
{
    /** @return list<string>|null null : `$nom` n'est pas un point de test */
    public static function reponse(string $nom, bool $positifOk = true, bool $negatifOk = true): ?array
    {
        return match (true) {
            str_starts_with($nom, '2.0.0.127.') => $positifOk ? ['127.0.0.2'] : [],
            str_starts_with($nom, 'dbltest.com.') => $positifOk ? ['127.0.1.2'] : [],
            str_starts_with($nom, '1.0.0.127.'), str_starts_with($nom, 'invalid.') => $negatifOk ? [] : ['127.0.0.2'],
            default => null,
        };
    }
}
