<?php

namespace App\Crm\Doublons;

use Illuminate\Support\Facades\DB;

/**
 * L'ordre de verrous de `FusionFiches`, pour les autres écritures de contacts : leurs fiches, puis eux, par identifiant croissant. À appeler
 * EN PREMIER dans la transaction, avec les contacts qu'elle va écrire. Une fusion en cours sur l'une de ces fiches est alors attendue sans
 * rien tenir qu'elle voudrait : aucune des deux ne tombe en interblocage.
 */
final class VerrousContacts
{
    /** @param  list<int>  $contacts */
    public static function prendre(string $ws, array $contacts): void
    {
        $ids = '{' . implode(',', $contacts) . '}';
        $tenues = [];
        // Une fusion validée pendant l'attente a pu les déplacer : leur nouvelle fiche est prise aussi.
        for ($i = 0; $i < 5; $i++) {
            $nouvelles = array_diff(array_map('intval', array_column(DB::select(
                'SELECT DISTINCT company_id FROM contacts WHERE workspace_id = ? AND id = ANY(?::bigint[])',
                [$ws, $ids],
            ), 'company_id')), $tenues);
            if ($nouvelles === []) {
                break;
            }
            DB::select('SELECT id FROM companies WHERE workspace_id = ? AND id = ANY(?::bigint[]) ORDER BY id FOR NO KEY UPDATE', [$ws, '{' . implode(',', $nouvelles) . '}']);
            $tenues = [...$tenues, ...$nouvelles];
        }
        DB::select('SELECT id FROM contacts WHERE workspace_id = ? AND id = ANY(?::bigint[]) ORDER BY id FOR NO KEY UPDATE', [$ws, $ids]);
    }
}
