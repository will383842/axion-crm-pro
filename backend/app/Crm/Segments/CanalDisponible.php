<?php

namespace App\Crm\Segments;

use Illuminate\Database\Query\Builder;
use InvalidArgumentException;

/**
 * V2-49 — critère « canal disponible » d'un segment de prospects.
 *
 * Un prospect (`commerciaux_collectes`) est joignable sur un canal seulement si la donnée existe :
 *  - `telephone` : un numéro normalisé est connu ;
 *  - `sms` (préparé, rien ne part) : le numéro est un mobile français (+336 / +337) ;
 *  - `email` : AUCUNE colonne d'adresse n'existe encore sur la table (hypothèse : elle arrive avec
 *    `canaux_disponibles`, V2-46) → aucun prospect n'est disponible, jamais d'adresse devinée.
 * Les doublons fusionnés (`fusionnee_dans`) sont écartés. Ce critère ne supprime ni ne modifie rien ;
 * les oppositions par canal seront appliquées par V2-11 (hors de cette PR).
 */
final class CanalDisponible
{
    public const EMAIL = 'email';

    public const TELEPHONE = 'telephone';

    public const SMS = 'sms';

    /** @var list<string> */
    public const CANAUX = [self::EMAIL, self::TELEPHONE, self::SMS];

    /** Pose le critère sur une requête portant sur `commerciaux_collectes`. */
    public static function appliquer(Builder $requete, string $canal): Builder
    {
        $requete->whereNull('fusionnee_dans');

        return match ($canal) {
            self::TELEPHONE => $requete->whereNotNull('telephone'),
            self::SMS => $requete->where('telephone', '~', '^\+33[67][0-9]{8}$'),
            self::EMAIL => $requete->whereRaw('1 = 0'),
            default => throw new InvalidArgumentException("Canal inconnu : « {$canal} »."),
        };
    }

    public static function valide(string $canal): bool
    {
        return in_array($canal, self::CANAUX, true);
    }
}
