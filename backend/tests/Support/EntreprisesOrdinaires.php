<?php

namespace Tests\Support;

use App\Crm\Campagnes\Segments;
use App\Envoi\Gardes\EnvoiAutorise;
use App\Socle\Espace\FonctionsEspace;

/**
 * Fiches d'essai SANS étiquette de segment : depuis le segment « entreprises » (fermé par défaut), elles ne sont retenues que
 * si ce sont des entreprises ordinaires ET que l'espace a ouvert le segment. Ce support fait les deux.
 */
final class EntreprisesOrdinaires
{
    private static int $suite = 60000000;

    /** SIREN fictif à clé de contrôle valide (Luhn). */
    public static function siren(): string
    {
        $base = (string) ++self::$suite;
        for ($cle = 0; $cle < 9 && ! EnvoiAutorise::sirenValide($base . $cle); $cle++) {
        }

        return $base . $cle;
    }

    /**
     * @param  array<string, mixed>  $plus  colonnes de la fiche, qui priment
     * @return array<string, mixed>
     */
    public static function fiche(string $ws, array $plus): array
    {
        FonctionsEspace::regler($ws, Segments::ENTREPRISES, true);

        return $plus + ['entity_nature' => 'entreprise', 'legal_form' => '5710'] + (array_key_exists('siren', $plus) ? [] : ['siren' => self::siren()]);
    }
}
