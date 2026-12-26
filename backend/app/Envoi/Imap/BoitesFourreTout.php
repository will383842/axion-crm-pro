<?php

namespace App\Envoi\Imap;

use Illuminate\Support\Str;

/**
 * ENV-RELEVE-N : les boîtes fourre-tout (une par domaine d'envoi, TRENTE au plus), lues de la configuration (donc de l'environnement).
 * Une entrée invalide (domaine mal formé, identifiant non UUID, doublon de boîte, au-delà de la 30e) est ÉCARTÉE et comptée,
 * jamais devinée : la relève des autres continue. Aucun secret ici : seul le lien domaine -> identifiant de boîte.
 */
final class BoitesFourreTout
{
    public const MAX = 30;

    /** @param array<string, string> $boites domaine => identifiant de boîte */
    private function __construct(public readonly array $boites, public readonly int $ecartees) {}

    public static function depuisConfig(): self
    {
        return self::depuis((array) config('envoi.fourre_tout.boites', []));
    }

    /** @param array<mixed> $brut */
    public static function depuis(array $brut): self
    {
        $retenues = [];
        $ecartees = 0;
        foreach ($brut as $domaine => $boite) {
            $domaine = Str::lower(trim((string) $domaine));
            $valide = is_string($boite)
                && Str::isUuid($boite)
                && preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $domaine) === 1
                && ! isset($retenues[$domaine])
                && ! in_array(Str::lower($boite), $retenues, true)
                && count($retenues) < self::MAX;
            if ($valide) {
                $retenues[$domaine] = Str::lower($boite);
            } else {
                $ecartees++;
            }
        }

        return new self($retenues, $ecartees);
    }
}
