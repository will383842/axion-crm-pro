<?php

namespace App\Crm\Opposition;

use App\Crm\Collecte\NumeroOppose;
use stdClass;

/**
 * Les oppositions par téléphone d'un espace, lues UNE fois pour juger des milliers de numéros (exports) : la comparaison reste celle de
 * {@see NumeroOppose} et d'{@see EcartTelephone}, seule la lecture n'est pas refaite à chaque lot. Une photo : jamais gardée après l'export.
 */
final readonly class OppositionsTelephone
{
    /**
     * @param  array{empreintes: array<string, true>, anciennes: array<string, true>, chiffres: array<int|string, true>, irreguliers: list<string>}  $listes
     * @param  array<int|string, list<stdClass>>  $marquees
     */
    private function __construct(public array $listes, public array $marquees) {}

    public static function lire(string $workspaceId): self
    {
        return new self(NumeroOppose::listes($workspaceId), EcartTelephone::marquees($workspaceId));
    }
}
