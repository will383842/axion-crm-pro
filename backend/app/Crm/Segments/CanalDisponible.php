<?php

namespace App\Crm\Segments;

use Illuminate\Database\Query\Builder;
use InvalidArgumentException;

/**
 * V2-49 — critère « canal disponible » d'un segment de prospects.
 *
 * Un prospect (`commerciaux_collectes`) est joignable sur un canal seulement si la donnée existe :
 *  - `telephone` : un numéro normalisé est connu ;
 *  - `sms` (préparé, rien ne part) : le numéro est un mobile français (+336 / +337) ou d'outre-mer
 *    (Réunion +262 69x, Mayotte +262 639, Guadeloupe +590 690/691, Guyane +594 694, Martinique +596 696/697) ;
 *  - `email` : AUCUNE colonne d'adresse n'existe encore sur la table (hypothèse : elle arrive avec
 *    `canaux_disponibles`, V2-46) → aucun prospect n'est disponible, jamais d'adresse devinée.
 * Mayotte est +262 639 (et non +269 639, indicatif des Comores). Les doublons fusionnés (`fusionnee_dans`) et les fiches opposées (`oppose_le`) ou effacées (`efface_le`) sont écartés. Ce critère ne supprime ni ne modifie rien ;
 * les oppositions par canal seront appliquées par V2-11 (hors de cette PR).
 */
final class CanalDisponible
{
    public const EMAIL = 'email';

    public const TELEPHONE = 'telephone';

    public const SMS = 'sms';

    /** Mobiles : France métropolitaine (+336/+337) et outre-mer (Réunion +262 69x, Mayotte +262 639, Guadeloupe +590 690/691, Guyane +594 694, Martinique +596 696/697). */
    private const MOBILE = '^\+(33[67][0-9]{8}|26269[0-9]{7}|262639[0-9]{6}|59069[01][0-9]{6}|594694[0-9]{6}|59669[67][0-9]{6})$';

    /** @var list<string> */
    public const CANAUX = [self::EMAIL, self::TELEPHONE, self::SMS];

    /** Pose le critère sur une requête portant sur `commerciaux_collectes`. */
    public static function appliquer(Builder $requete, string $canal): Builder
    {
        $requete->whereNull('commerciaux_collectes.fusionnee_dans')->whereNull('commerciaux_collectes.oppose_le')->whereNull('commerciaux_collectes.efface_le')
            ->whereRaw('NOT commerciaux_collectes_opposee(commerciaux_collectes.workspace_id, commerciaux_collectes.telephone, commerciaux_collectes.url)');

        return match ($canal) {
            self::TELEPHONE => $requete->whereNotNull('commerciaux_collectes.telephone'),
            self::SMS => $requete->where('commerciaux_collectes.telephone', '~', self::MOBILE),
            self::EMAIL => $requete->whereRaw('1 = 0'),
            default => throw new InvalidArgumentException("Canal inconnu : « {$canal} »."),
        };
    }

    public static function valide(string $canal): bool
    {
        return in_array($canal, self::CANAUX, true);
    }
}
