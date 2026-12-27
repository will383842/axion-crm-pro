<?php

namespace App\Support;

use App\Crm\Telephone\NormaliseurTelephone;
use Illuminate\Contracts\Database\Query\Builder;

/**
 * CHERCHER PAR NUMÉRO dans une colonne au format international : « 06… », « 06 39 … », « +336… » et « 00336… » visent la même personne.
 */
final class RechercheNumero
{
    private const INDICATIFS = ['33', '262', '590', '594', '596', '508'];

    /** Ajoute, en OU, les écritures possibles du numéro saisi ; rien si la saisie n'est pas un numéro. */
    public static function ou(Builder $requete, string $colonne, string $saisie): Builder
    {
        foreach (self::motifs($saisie) as $motif) {
            $requete->orWhere($colonne, 'like', $motif);
        }

        return $requete;
    }

    /** @return list<string> motifs `LIKE`, en OU ; vide si la saisie n'est pas un numéro */
    public static function motifs(string $saisie): array
    {
        $texte = trim($saisie);
        if (preg_match('/^[\d+\s.\-()\/\x{00A0}\x{202F}]+$/u', $texte) !== 1) {
            return [];
        }
        $texte = (string) preg_replace(['/[\x{00A0}\x{202F}]/u', '/\(\s*0\s*\)/'], [' ', ''], $texte);
        $chiffres = (string) preg_replace('/\D/', '', $texte);
        if ($chiffres === '') {
            return [];
        }

        // La suite de chiffres, n'importe où dans le numéro ; puis le numéro complet sous toutes ses formes internationales.
        $motifs = ['%' . $chiffres . '%', ...NormaliseurTelephone::formesInternationales($texte)];
        // Un DÉBUT de numéro (« 06 39 ») n'a pas de forme complète : on lit son préfixe.
        $international = str_starts_with($texte, '+') ? $chiffres : (str_starts_with($chiffres, '00') ? substr($chiffres, 2) : null);
        if ($international !== null && $international !== '') {
            $motifs[] = '+' . preg_replace('/^(' . implode('|', self::INDICATIFS) . ')0/', '$1', $international) . '%';
        } elseif ($international === null && preg_match('/^0([1-9]\d{0,8})$/', $chiffres, $m) === 1) {
            foreach (self::INDICATIFS as $indicatif) {
                $motifs[] = '+' . $indicatif . $m[1] . '%';
            }
        }

        return array_values(array_unique($motifs));
    }
}
