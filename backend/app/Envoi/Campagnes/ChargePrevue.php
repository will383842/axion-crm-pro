<?php

namespace App\Envoi\Campagnes;

use App\Envoi\Sequence\JoursOuvres;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Charge à venir d'une inscription, jour ouvré par jour ouvré (Paris) : son prochain départ ET les relances qui suivront. Les relances
 * passent avant les nouvelles personnes : la préparation leur garde leur place avant d'ajouter quelqu'un.
 */
final class ChargePrevue
{
    /** Colonne : délais, en jours ouvrés, des étapes qui suivent l'étape en cours (« 3,4 »). */
    public const SUITE_SQL = "(SELECT string_agg(e.v->>'delai_jours_ouvres', ',' ORDER BY e.o)
        FROM jsonb_array_elements(version_figee->'etapes') WITH ORDINALITY AS e(v, o) WHERE e.o > etape_courante)";

    /** @return list<int> */
    public static function delais(?string $suite): array
    {
        return $suite === null || $suite === '' ? [] : array_map('intval', explode(',', $suite));
    }

    /**
     * @param  list<int>  $delais
     * @return list<string> jours 'Y-m-d' des relances d'un départ prévu le jour $jour
     */
    public static function joursSuite(DateTimeImmutable $jour, array $delais): array
    {
        $jours = [];
        foreach ($delais as $delai) {
            $jour = JoursOuvres::ajouter($jour, $delai);
            $jours[] = $jour->format('Y-m-d');
        }

        return $jours;
    }

    /**
     * @param  array<string,int>  $par  jour => départs prévus
     * @param  list<int>  $delais
     */
    public static function ajouter(array &$par, string $jour, array $delais, int $n): void
    {
        $par[$jour] = ($par[$jour] ?? 0) + $n;
        foreach (self::joursSuite(new DateTimeImmutable($jour . ' 12:00', new DateTimeZone(JoursOuvres::FUSEAU)), $delais) as $suivant) {
            $par[$suivant] = ($par[$suivant] ?? 0) + $n;
        }
    }
}
