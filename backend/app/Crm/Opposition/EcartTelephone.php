<?php

namespace App\Crm\Opposition;

use Illuminate\Support\Facades\DB;

/**
 * V4-15 — la marque « cette personne refuse les appels et les SMS », posée sur ses fiches contact (`metadata.telephone_ecarte_le`).
 *
 * Le registre d'opposition ne connaît que des numéros : un numéro tronqué, illisible ou remplacé ensuite y perdrait le refus. La
 * marque suit la fiche. Posée une fois, date gardée, jamais retirée. Corbeille comprise. Filtre d'espace EXPLICITE.
 */
final class EcartTelephone
{
    /** Marque toutes les fiches de la personne. Rend le nombre de fiches nouvellement marquées. */
    public static function marquerPersonne(string $workspaceId, string $personKey): int
    {
        return self::marquer($workspaceId, 'person_key = ?', $personKey);
    }

    /** Marque une seule fiche. Rend vrai si la marque est née. */
    public static function marquerFiche(string $workspaceId, int $contactId): bool
    {
        return self::marquer($workspaceId, 'id = ?', $contactId) > 0;
    }

    /** Cette fiche, ou une fiche de l'une de ces personnes, est-elle marquée ? */
    public static function marquee(string $workspaceId, int $contactId, ?string ...$personKeys): bool
    {
        // Une recherche par index chacune : un OR entre les deux lirait tout l'espace.
        $lire = static fn (string $condition, int|string $valeur): bool => DB::selectOne(
            "SELECT 1 AS x FROM contacts WHERE workspace_id = ? AND {$condition} AND metadata ->> 'telephone_ecarte_le' IS NOT NULL LIMIT 1",
            [$workspaceId, $valeur],
        ) !== null;
        foreach (array_unique(array_filter($personKeys, static fn (?string $c): bool => $c !== null && trim($c) !== '')) as $cle) {
            if ($lire('person_key = ?', $cle)) {
                return true;
            }
        }

        return $lire('id = ?', $contactId);
    }

    private static function marquer(string $workspaceId, string $condition, int|string $valeur): int
    {
        // Un contenu qui n'est pas un objet (« [] ») ne garderait pas la clé.
        return DB::update(
            "UPDATE contacts SET metadata = CASE WHEN jsonb_typeof(metadata) = 'object' THEN metadata ELSE '{}'::jsonb END || jsonb_build_object('telephone_ecarte_le', ?::text), updated_at = now()
             WHERE workspace_id = ? AND {$condition} AND metadata ->> 'telephone_ecarte_le' IS NULL",
            [now('Europe/Paris')->toDateString(), $workspaceId, $valeur],
        );
    }
}
