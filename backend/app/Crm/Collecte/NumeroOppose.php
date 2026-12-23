<?php

namespace App\Crm\Collecte;

use App\Crm\ProvenanceTiers\EmpreinteTelephone;
use App\Crm\Telephone\NormaliseurTelephone;
use App\Support\ListeSuppression;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * LE contrôle « ce numéro est-il opposé ? » des prospects apporteurs : collecte, correction, remplacement, fusion, écran et segments
 * passent tous par ici, pour qu'un refus vu par l'un le soit par les autres.
 *
 * - Toutes les écritures : nationale, +33, 0033, et chaque indicatif d'outre-mer (un numéro national est unique : aucun risque de viser
 *   quelqu'un d'autre), en clair comme en empreinte.
 * - Toutes les listes : `opt_out` (globale, TOUTES portées), registre manuel de l'espace, registre durable des fiches opposées.
 * - Clé d'empreinte absente : exception, jamais « non opposé ».
 */
final class NumeroOppose
{
    private const INDICATIFS = ['33', ...ListeSuppression::INDICATIFS_OUTRE_MER];

    /**
     * Un de ces numéros est-il opposé ?
     *
     * @param  list<string>  $numeros
     *
     * @throws RuntimeException clé d'empreinte absente
     */
    public static function parmi(string $espace, array $numeros): bool
    {
        if ($numeros === []) {
            return false;
        }
        $chiffres = array_values(array_unique(array_merge(...array_map(self::chiffres(...), $numeros))));
        $formes = array_merge($chiffres, array_map(static fn (string $c): string => '+' . $c, $chiffres), $numeros);
        $empreintes = array_values(array_unique(array_map(EmpreinteTelephone::de(...), $formes)));
        $anciennes = array_values(array_unique(array_map(static fn (string $f): string => hash('sha256', $f), $formes))); // sha256 : lecture seulement

        return DB::table('commerciaux_collectes_oppositions')->where('workspace_id', $espace)->where('nature', 'telephone')->whereIn('empreinte', $anciennes)->exists()
            || DB::table('envoi_oppositions_registre')->where('workspace_id', $espace)->where('portee', 'telephone')->whereIn('empreinte', [...$empreintes, ...$anciennes])->exists()
            || DB::table('opt_out')->whereIn('phone_hash', $empreintes)->exists()
            || ($chiffres !== [] && DB::table('opt_out')->whereNotNull('phone')
                ->whereRaw("regexp_replace(phone, '[^0-9]', '', 'g') IN (" . implode(', ', array_fill(0, count($chiffres), '?')) . ')', $chiffres)->exists());
    }

    /** @return list<string> toutes les écritures du numéro, réduites à leurs chiffres */
    private static function chiffres(string $numero): array
    {
        $formes = ListeSuppression::variantesTelephone($numero);
        foreach (array_filter([NormaliseurTelephone::normaliser($numero), $formes[0] ?? null]) as $national) {
            if (preg_match('/^0[1-9]\d{8}$/', $national) === 1) {
                $formes = array_merge($formes, ListeSuppression::ecritures($national, self::INDICATIFS));
            }
        }

        return array_values(array_unique($formes));
    }
}
