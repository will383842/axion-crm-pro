<?php

namespace App\Crm\Telephone;

use App\Crm\ProvenanceTiers\EmpreinteTelephone;

/**
 * NORMALISATION DES TÉLÉPHONES FRANÇAIS (métropole et outre-mer), sans dépendance.
 *
 * Forme canonique = forme nationale à 10 chiffres, « 0XXXXXXXXX ». Son empreinte
 * (`empreinte()`) égale celle des oppositions stockées en forme nationale, mais
 * PAS celle d'une opposition stockée en `+33…` (SiteGdprService ne retire que
 * espaces, points et tirets) : pour vérifier une opposition, utiliser
 * `empreintesARechercher()`, qui rend toutes les empreintes possibles.
 * `EmpreinteTelephone` n'est pas modifiée : les empreintes existantes restent valides.
 *
 * Valeur invalide ou numéro étranger → null (jamais d'exception).
 */
final class NormaliseurTelephone
{
    /** Indicatifs internationaux d'outre-mer dont le numéro national garde 9 chiffres après le 0. */
    private const INDICATIFS_OUTRE_MER = ['262', '590', '594', '596', '508'];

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

    /**
     * Forme INTERNATIONALE E.164, la même que celle de l'ingestion des fiches collectées (`NormaliseFiche::telephone`) :
     * métropole `+33…`, outre-mer avec SON indicatif (+262 La Réunion/Mayotte dont 0692/0693/0639, +590, +594, +596, +508)
     * même quand le numéro est saisi en national (06 92… → +262 692…) ou en « +33 6 92… ». Numéro étranger lisible
     * (+ ou 00, 8 à 15 chiffres) : gardé tel quel. Illisible → null (l'appelant doit alors FERMER les canaux, jamais les ouvrir).
     */
    public static function internationale(?string $brut): ?string
    {
        $national = self::normaliser($brut);
        if ($national !== null) {
            $indicatifs = self::indicatifsPossibles($national);

            return '+' . ($indicatifs[0] ?? '33') . substr($national, 1);
        }
        $texte = trim((string) $brut);
        if ($texte === '' || preg_match('/^[\d+\s.\-()\/\x{00A0}]+$/u', $texte) !== 1 || substr_count($texte, '+') > 1) {
            return null;
        }
        $chiffres = (string) preg_replace('/\D/', '', $texte);
        $etranger = str_starts_with($texte, '+') ? $chiffres : (str_starts_with($chiffres, '00') ? substr($chiffres, 2) : null);

        return $etranger !== null && ! str_starts_with($etranger, '0') && strlen($etranger) >= 8 && strlen($etranger) <= 15 ? '+' . $etranger : null;
    }

    /** Empreinte HMAC du numéro normalisé (identique à `EmpreinteTelephone::de()`), ou null si invalide. */
    public static function empreinte(?string $brut): ?string
    {
        $national = self::normaliser($brut);

        return $national === null ? null : EmpreinteTelephone::de($national);
    }

    /**
     * TOUTES les empreintes sous lesquelles une opposition a pu être stockée :
     * `de(brut)`, `de(forme nationale)` et `de(forme internationale +33 / outre-mer)`,
     * dédoublonnées. Numéro invalide : seule `de(brut)` est rendue (jamais de liste vide
     * pour une saisie non vide), ce qui garde le comportement historique.
     *
     * @return list<string>
     */
    public static function empreintesARechercher(?string $brut): array
    {
        if ($brut === null || trim($brut) === '') {
            return [];
        }
        $formes = [$brut];
        $national = self::normaliser($brut);
        if ($national !== null) {
            $formes[] = $national;
            $reste = substr($national, 1);
            $formes[] = '+33' . $reste;
            foreach (self::indicatifsPossibles($national) as $indicatif) {
                $formes[] = '+' . $indicatif . $reste;
            }
        }

        return array_values(array_unique(array_map(
            static fn (string $forme): string => EmpreinteTelephone::de($forme),
            $formes,
        )));
    }

    /** @return list<string> Indicatifs d'outre-mer compatibles avec le préfixe national. */
    private static function indicatifsPossibles(string $national): array
    {
        $par_prefixe = [
            '262' => ['0262', '0263', '0692', '0693', '0639'],
            '590' => ['0590', '0690', '0691'],
            '594' => ['0594', '0694'],
            '596' => ['0596', '0696'],
            '508' => ['0508'],
        ];
        $trouves = [];
        foreach ($par_prefixe as $indicatif => $prefixes) {
            foreach ($prefixes as $prefixe) {
                if (str_starts_with($national, $prefixe)) {
                    $trouves[] = (string) $indicatif;
                }
            }
        }

        return $trouves;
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
