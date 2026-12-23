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
 *
 * V4-15 : un numéro trop long pour son pays n'est plus lu comme un numéro étranger valide, et le 0 de tête est toléré après un
 * indicatif d'outre-mer. Les valeurs rendues AVANT ce changement restent cherchées : {@see self::formesInternationales()}.
 */
final class NormaliseurTelephone
{
    /** Indicatifs internationaux d'outre-mer dont le numéro national garde 9 chiffres après le 0. */
    private const INDICATIFS_OUTRE_MER = ['262', '590', '594', '596', '508'];

    /** Indicatifs français dont le numéro est court : Saint-Pierre-et-Miquelon (écriture locale), Nouvelle-Calédonie, Polynésie. */
    private const COURTS = ['508' => 6, '687' => 6, '689' => 8];

    /**
     * Plans étrangers courants : [chiffres au plus après l'indicatif, 0 de tête à retirer, longueur toujours égale au maximum].
     * Un pays absent garde la seule borne E.164 (15 chiffres). Le 0 n'est jamais retiré où il fait partie du numéro (Italie…).
     */
    private const ETRANGERS = [
        '1' => [10, false, true], '7' => [10, false, true], '30' => [10, false, true], '31' => [10, true, false], '32' => [9, true, false],
        '34' => [9, false, true], '39' => [11, false, false], '40' => [9, true, true], '41' => [9, true, true], '43' => [13, true, false],
        '44' => [10, true, true], '45' => [8, false, true], '46' => [10, true, false], '47' => [8, false, true], '48' => [9, false, true],
        '49' => [13, true, false], '90' => [10, true, true], '212' => [9, true, true], '213' => [9, true, false], '216' => [8, false, true],
        '221' => [9, false, true], '225' => [10, false, true], '237' => [9, false, true], '351' => [9, false, true], '352' => [11, false, false],
        '353' => [10, true, false], '376' => [9, false, false], '377' => [9, true, false], '420' => [9, false, true],
    ];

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
        $etranger = self::lectureInternationale($texte);

        return $etranger === null || self::deuxNumeros($texte, $etranger) ? null : self::etranger($etranger);
    }

    /**
     * Toutes les formes INTERNATIONALES sous lesquelles ce numéro a pu être inscrit à un registre d'empreintes : celle de
     * {@see self::internationale()} d'abord, puis ses équivalentes et celles que rendait la lecture d'avant V4-15
     * (« +262 0692… » gardait son 0, un numéro trop long était gardé entier). Vide si rien n'est lisible.
     *
     * @return list<string>
     */
    public static function formesInternationales(?string $brut): array
    {
        $e164 = self::internationale($brut);
        $national = self::normaliser($brut);
        $formes = [$e164];
        if ($national !== null) {
            $reste = substr($national, 1);
            $formes[] = '+33' . $reste;
            foreach (self::indicatifsPossibles($national) as $indicatif) {
                array_push($formes, "+{$indicatif}{$reste}", "+{$indicatif}0{$reste}");
            }
            if (str_starts_with($national, '0508')) {
                array_push($formes, '+' . $reste, '+5080' . substr($reste, 3)); // écriture locale à six chiffres
            }
        } elseif ($e164 !== null) {
            $indicatif = self::indicatif(substr($e164, 1));
            $reste = substr($e164, 1 + strlen($indicatif));
            if (isset(self::COURTS[$indicatif]) || (self::ETRANGERS[$indicatif][1] ?? false)) {
                $formes[] = "+{$indicatif}0{$reste}";
            }
            if ($indicatif === '508') {
                array_push($formes, '+508508' . $reste, '+5080508' . $reste, '+33508' . $reste);
            }
        }
        // Un « +33 » lisible était déjà ramené à « +33XXXXXXXXX » : rien d'autre à chercher.
        $ancienne = $brut === null ? null : self::lectureInternationale(trim($brut));
        $formes[] = $ancienne === null || ($e164 !== null && str_starts_with($ancienne, '33')) ? null : '+' . $ancienne;

        return array_values(array_unique(array_filter($formes)));
    }

    /**
     * L'autre écriture internationale d'une ligne de Saint-Pierre-et-Miquelon (« +508 41 00 00 » et « +508 508 41 00 00 »), sinon null.
     */
    public static function equivalente(string $e164): ?string
    {
        return match (1) {
            preg_match('/^\+508(508)?(\d{6})$/', $e164, $m) => $m[1] === '' ? "+508508{$m[2]}" : "+508{$m[2]}",
            default => null,
        };
    }

    /**
     * Condition SQL : cette colonne porte un numéro que la comparaison de ses seuls chiffres ne retrouve pas (texte, plusieurs
     * numéros, poste, longueur anormale pour son pays). Il faut alors en extraire les numéros : {@see NumerosDuChamp}.
     */
    public static function irregulierSql(string $colonne): string
    {
        $longueurs = ['33(?!0?[1-9].{8}$)', '508(?!0?[1-9](.{8}|.{5})$)', '687(?!0?[1-9].{5}$)', '689(?!0?[1-9].{7}$)'];
        foreach (array_diff(self::INDICATIFS_OUTRE_MER, ['508']) as $indicatif) {
            $longueurs[] = $indicatif . '(?!0?[1-9].{8}$)';
        }
        foreach (self::ETRANGERS as $indicatif => [$max, $zero]) {
            $longueurs[] = $indicatif . '(?!' . ($zero ? '0?' : '') . ".{0,{$max}}$)";
        }

        $chiffres = "regexp_replace({$colonne}, '[^0-9]', '', 'g')";

        // Dernière ligne : sans « + » ni 0 de tête, seuls « 6 12 34 56 78 » et « 33 6 12 34 56 78 » se retrouvent à leurs chiffres.
        return "({$colonne} ~ '[^0-9+ ().-]| - ' OR {$chiffres} ~ '^(.{16,}$|000|0[1-9](?!.{8}$)|(00)?(" . implode('|', $longueurs) . "))'
            OR ({$colonne} !~ '[+]' AND {$chiffres} ~ '^[1-9](?!.{8}$)(?!3[1-9].{8}$)'))";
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
        array_push($formes, ...self::formesInternationales($brut));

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
                $reste = substr($chiffres, 3);

                // Le 0 de « +262 0692… » est toléré, comme pour « +33 0612… ».
                return self::nationalValide(strlen($reste) === 10 && $reste[0] === '0' ? $reste : '0' . $reste);
            }
        }

        return null;
    }

    private static function nationalValide(string $chiffres): ?string
    {
        return preg_match('/^0[1-9]\d{8}$/', $chiffres) === 1 ? $chiffres : null;
    }

    /** Les chiffres d'une écriture internationale (« + » ou « 00 »), de 8 à 15, sans juger de leur pays. */
    private static function lectureInternationale(string $texte): ?string
    {
        if (preg_match('/^[\d+\s.\-()\/\x{00A0}]+$/u', $texte) !== 1 || substr_count($texte, '+') > 1) {
            return null;
        }
        $chiffres = (string) preg_replace('/\D/', '', $texte);
        $lus = str_starts_with($texte, '+') ? $chiffres : (str_starts_with($chiffres, '00') ? substr($chiffres, 2) : '');

        return preg_match('/^[1-9]\d{7,14}$/', $lus) === 1 ? $lus : null;
    }

    /** Le numéro s'il a une longueur de son pays, sans le 0 de tête ; sinon null. Un numéro français n'arrive ici qu'illisible, ou court. */
    private static function etranger(string $chiffres): ?string
    {
        $indicatif = self::indicatif($chiffres);
        $reste = substr($chiffres, strlen($indicatif));
        if (isset(self::COURTS[$indicatif])) {
            $reste = strlen($reste) === self::COURTS[$indicatif] + 1 && $reste[0] === '0' ? substr($reste, 1) : $reste;

            return strlen($reste) === self::COURTS[$indicatif] && $reste[0] !== '0' ? "+{$indicatif}{$reste}" : null;
        }
        if ($indicatif === '33' || in_array($indicatif, self::INDICATIFS_OUTRE_MER, true)) {
            return null;
        }
        [$max, $zero] = self::ETRANGERS[$indicatif] ?? [15, false];
        $reste = $zero && $reste[0] === '0' ? substr($reste, 1) : $reste;

        return strlen($reste) <= $max ? "+{$indicatif}{$reste}" : null;
    }

    /** L'indicatif, s'il est connu d'ici ; '' sinon. Aucun indicatif n'est le début d'un autre. */
    private static function indicatif(string $chiffres): string
    {
        foreach ([1, 2, 3] as $longueur) {
            $indicatif = substr($chiffres, 0, $longueur);
            if ($indicatif === '33' || isset(self::ETRANGERS[$indicatif]) || isset(self::COURTS[$indicatif]) || in_array($indicatif, self::INDICATIFS_OUTRE_MER, true)) {
                return $indicatif;
            }
        }

        return '';
    }

    /**
     * « +376 800 070 / 071 » : une barre, ou un tiret entouré d'espaces, après un numéro déjà complet. Au doute, deux numéros.
     * Pas de doute si le tout a la longueur fixe de son pays, ou si la barre sépare chaque groupe (« +32/470/00/00/70 »).
     */
    private static function deuxNumeros(string $texte, string $chiffres): bool
    {
        $indicatif = self::indicatif($chiffres);
        [$max, $zero, $fixe] = self::ETRANGERS[$indicatif] ?? [0, false, false];
        $reste = substr($chiffres, strlen($indicatif));
        if ($fixe && strlen($zero ? ltrim($reste, '0') : $reste) === $max) {
            return false;
        }
        if (preg_match('~^\+?\d+(?:/\d+){3,}$~', $texte) === 1) {
            return false;
        }
        $morceaux = (array) preg_split('~/|\s-\s~u', $texte);
        array_pop($morceaux);

        return strlen(ltrim((string) preg_replace('/\D/', '', implode('', $morceaux)), '0')) >= 8;
    }
}
