<?php

namespace App\Crm\Opposition;

use App\Crm\Collecte\NumeroOppose;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Les oppositions par téléphone d'un espace, lues UNE fois pour juger des milliers de numéros (exports) : la comparaison reste celle de
 * {@see NumeroOppose} et d'{@see EcartTelephone}, seule la lecture n'est pas refaite à chaque lot. Une photo : jamais gardée après l'export.
 */
final readonly class OppositionsTelephone
{
    /**
     * @param  array{empreintes: array<string, true>, anciennes: array<string, true>, chiffres: array<int|string, true>, irreguliers: list<string>}  $listes
     * @param  array<int|string, list<stdClass>>  $marquees  fiches contact marquées, par chiffres
     * @param  array<int|string, true>  $connus  numéros des prospects collectés, portés, passés ou vus : hors d'eux, aucune question à leur poser
     * @param  array<int|string, true>  $ailleurs  chiffres portés par une ligne `personnes` ou `journalists` peut-être opposée
     */
    private function __construct(public array $listes, public array $marquees, public array $connus, public array $ailleurs) {}

    public static function lire(string $workspaceId): self
    {
        $connus = DB::select("SELECT telephone AS n FROM commerciaux_collectes WHERE workspace_id = ? AND telephone IS NOT NULL
            UNION SELECT valeur FROM commerciaux_collectes_historique WHERE workspace_id = ? AND champ = 'telephone' AND valeur IS NOT NULL
            UNION SELECT valeur FROM commerciaux_collectes_valeurs WHERE workspace_id = ? AND champ = 'telephone' AND valeur IS NOT NULL", [$workspaceId, $workspaceId, $workspaceId]);
        // Corbeille comprise (`deleted_at`), comme `PersonneDuRefus::opposeesAilleurs`, qui juge ensuite chaque ligne.
        $ailleurs = DB::select("SELECT regexp_replace(phone, '[^0-9]', '', 'g') AS n FROM personnes WHERE workspace_id = ? AND opposition_at IS NOT NULL AND phone IS NOT NULL
            UNION SELECT regexp_replace(phone, '[^0-9]', '', 'g') FROM journalists WHERE workspace_id = ? AND (opt_out OR contact_id IS NOT NULL) AND phone IS NOT NULL", [$workspaceId, $workspaceId]);

        return new self(NumeroOppose::listes($workspaceId), EcartTelephone::marquees($workspaceId), array_fill_keys(array_column($connus, 'n'), true), array_fill_keys(array_column($ailleurs, 'n'), true));
    }
}
