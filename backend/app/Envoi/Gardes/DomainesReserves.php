<?php

namespace App\Envoi\Gardes;

/**
 * Les domaines réservés aux clients (`envoi.liens.domaines_clients`) : jamais de prospection depuis eux. SEULE lecture de ce réglage : minuscules,
 * espaces retirés, nom exact (un sous-domaine se déclare à part). Réglage vide = aucun domaine réservé.
 */
final class DomainesReserves
{
    public static function contient(string $domaine): bool
    {
        $domaine = self::normaliser($domaine);

        return $domaine !== '' && in_array($domaine, array_map(self::normaliser(...), array_filter((array) config('envoi.liens.domaines_clients'), is_string(...))), true);
    }

    private static function normaliser(string $domaine): string
    {
        return mb_strtolower((string) preg_replace('/\s+/u', '', $domaine));
    }
}
