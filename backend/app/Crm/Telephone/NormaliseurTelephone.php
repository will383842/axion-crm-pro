<?php

namespace App\Crm\Telephone;

use App\Crm\ProvenanceTiers\EmpreinteTelephone;

/**
 * NORMALISATION DES TÉLÉPHONES FRANÇAIS (métropole et outre-mer), sans dépendance.
 *
 * Forme canonique = forme nationale à 10 chiffres, « 0XXXXXXXXX » : c'est
 * exactement ce que `EmpreinteTelephone::normaliser()` produit pour un numéro
 * saisi à la française, donc `06 12 34 56 78`, `+33 6 12 34 56 78` et
 * `0033 (0)6.12.34.56.78` donnent la MÊME empreinte que celle déjà stockée
 * dans `opt_out.phone_hash`. `EmpreinteTelephone` n'est pas modifiée.
 *
 * Valeur invalide ou numéro étranger → null (jamais d'exception).
 */
final class NormaliseurTelephone
{
    /** Indicatifs internationaux d'outre-mer dont le numéro national garde 9 chiffres après le 0. */
    private const INDICATIFS_OUTRE_MER = ['262', '269', '590', '594', '596', '508'];

    public static function normaliser(?string $brut): ?string
    {
        if ($brut === null) {
            return null;
        }
        $texte = trim($brut);
        // Caractères admis : chiffres, +, espaces, points, tirets, parenthèses, barres, NBSP.
        if ($texte === '' || preg_match('/^[\d+\s.\-()\/\x{00A0}]+$/u', $texte) !== 1) {
            return null;
        }
        // « (0) » facultatif après l'indicatif pays : +33 (0)6… ; retiré avant le nettoyage.
        $texte = (string) preg_replace('/\(\s*0\s*\)/', '', $texte);
        $plus = str_starts_with($texte, '+');
        $chiffres = (string) preg_replace('/\D/', '', $texte);
        // Un « + » ailleurs qu'en tête est une saisie incohérente.
        if (substr_count($texte, '+') > ($plus ? 1 : 0)) {
            return null;
        }

        if ($plus || str_starts_with($chiffres, '00')) {
            $international = $plus ? $chiffres : substr($chiffres, 2);

            return self::depuisInternational($international);
        }

        return self::nationalValide($chiffres);
    }

    /** Empreinte HMAC du numéro normalisé (identique à `EmpreinteTelephone::de()`), ou null si invalide. */
    public static function empreinte(?string $brut): ?string
    {
        $national = self::normaliser($brut);

        return $national === null ? null : EmpreinteTelephone::de($national);
    }

    private static function depuisInternational(string $chiffres): ?string
    {
        if (str_starts_with($chiffres, '33')) {
            $reste = substr($chiffres, 2);
            // Le 0 de « +33 0612… » est toléré.
            if (strlen($reste) === 10 && $reste[0] === '0') {
                $reste = substr($reste, 1);
            }

            return self::nationalValide('0' . $reste);
        }
        foreach (self::INDICATIFS_OUTRE_MER as $indicatif) {
            if (str_starts_with($chiffres, $indicatif)) {
                return self::nationalValide('0' . substr($chiffres, 3));
            }
        }

        return null;
    }

    private static function nationalValide(string $chiffres): ?string
    {
        return preg_match('/^0[1-9]\d{8}$/', $chiffres) === 1 ? $chiffres : null;
    }
}
