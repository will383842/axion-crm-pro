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

    /**
     * Condition (inscription `i`) : une relance qui partira d'elle-même. Ni séquence en pause, ni cible indisponible, ni message retenu par un
     * filtre anti-spam : celles-là attendent quelqu'un, elles ne prennent la place de personne.
     */
    public const RELANCE_VIVE_SQL = "i.statut = 'active' AND i.population = 'entreprises' AND i.etape_courante > 1
        AND i.derniere_erreur IS DISTINCT FROM '" . AppartenanceCible::MOTIF_ILLISIBLE . "'
        AND NOT EXISTS (SELECT 1 FROM envoi_validations v WHERE v.inscription_id = i.id AND v.decision IS NULL)
        AND COALESCE((SELECT g.geste FROM envoi_sequences_gestes g WHERE g.workspace_id = i.workspace_id AND g.sequence_id = i.sequence_id
                      ORDER BY g.cree_le DESC, g.id DESC LIMIT 1), 'reprise') <> 'pause'";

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
