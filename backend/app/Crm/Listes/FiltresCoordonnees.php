<?php

namespace App\Crm\Listes;

use App\Support\MasquageCoordonnees;
use Illuminate\Http\Request;

/**
 * Sans le droit de voir les coordonnées, un filtre qui en révèle la présence est REFUSÉ, avant toute lecture :
 * liste, export et nombres. Les filtres de liens, `has_email` et `email_confidence` ne le sont qu'avec `vue=fiches`.
 */
final class FiltresCoordonnees
{
    public const MESSAGE = 'Votre compte ne voit pas les coordonnées : retirez ce filtre.';

    private const TOUJOURS = ['a_email', 'a_telephone', 'a_linkedin'];

    private const AVEC_FICHES = ['youtube', 'linkedin', 'coordonnee', 'has_email', 'email_confidence'];

    public static function refus(Request $r): ?string
    {
        if (! MasquageCoordonnees::requis()) {
            return null;
        }
        $filtres = $r->query('filter');
        $filtres = is_array($filtres) ? $filtres : [];
        $vises = $r->query('vue') === 'fiches' ? [...self::TOUJOURS, ...self::AVEC_FICHES] : self::TOUJOURS;
        foreach ($vises as $nom) {
            if (isset($filtres[$nom]) && $filtres[$nom] !== '') {
                return self::MESSAGE;
            }
        }

        return ($filtres['coordonnee'] ?? null) === 'email' ? self::MESSAGE : null;
    }
}
