<?php

namespace App\Envoi\Sequence;

use Illuminate\Support\Facades\DB;

/**
 * Les fiches qui sont la MÊME entreprise par une fusion en cours : la gardée, les absorbées, de proche en proche. Les inscriptions et
 * leurs traces gardent l'entreprise d'alors : « a déjà répondu » se lit sur toute la famille. Une fusion annulée ne compte plus.
 */
final class MemeEntreprise
{
    /**
     * Table récursive `famille(demandee, id)`, pour une lecture qui la joint sans aller-retour. Paramètres : les fiches demandées
     * (`{1,2}`), l'espace, l'espace. `UNION` (sans ALL) : un couple déjà vu n'est pas revisité, la marche s'arrête toujours.
     */
    public const SQL_FAMILLE = 'famille(demandee, id) AS (
            SELECT e, e FROM unnest(?::bigint[]) e
            UNION
            SELECT f.demandee, l.id FROM famille f CROSS JOIN LATERAL (
                SELECT garde_id AS id FROM fusions_fiches WHERE workspace_id = ? AND absorbee_id = f.id AND annulee_at IS NULL
                UNION ALL
                SELECT absorbee_id FROM fusions_fiches WHERE workspace_id = ? AND garde_id = f.id AND annulee_at IS NULL) l
        )';

    /**
     * @param  list<int>  $entreprises
     * @return array<int, list<int>> fiche de la famille (demandées comprises) => les fiches demandées qu'elle vaut
     */
    public static function parMembre(string $ws, array $entreprises): array
    {
        if ($entreprises === []) {
            return [];
        }
        $membres = [];
        foreach (DB::select(
            'WITH RECURSIVE ' . self::SQL_FAMILLE . ' SELECT demandee, id FROM famille',
            ['{' . implode(',', $entreprises) . '}', $ws, $ws],
        ) as $r) {
            $membres[(int) $r->id][] = (int) $r->demandee;
        }

        return $membres;
    }

    /** @return list<int> */
    public static function de(string $ws, int $entreprise): array
    {
        return array_keys(self::parMembre($ws, [$entreprise]));
    }
}
