<?php

namespace App\Crm\Telephone;

/**
 * V4-15 — TOUS les numéros d'un champ de téléphone libre, et toutes les écritures d'un numéro. Pur, sans base.
 *
 * Sert à RELIER et à OPPOSER, jamais à composer : au doute un numéro est rendu de trop, jamais un de moins. Un champ que
 * {@see NormaliseurTelephone::internationale()} ne lit pas en entier reste illisible, donc non proposable.
 */
final class NumerosDuChamp
{
    private const ENTRE = '[\s.()-]*';

    /** Un numéro français ou d'outre-mer, où qu'il soit ; à défaut un numéro étranger, jusqu'au suivant. */
    private const NUMERO = '(?:(?:\+|00)' . self::ENTRE . '(?:33|262|590|594|596|508)|33|(?<!\d)(?:262|590|594|596|508))' . self::ENTRE . '(?:0' . self::ENTRE . ')?[1-9](?:' . self::ENTRE . '\d){8}'
        . '|0' . self::ENTRE . '[1-9](?:' . self::ENTRE . '\d){8}'
        . '|(?:\+|00)[1-9](?:' . self::ENTRE . '\d){7,14}?(?=\s+-\s|[\s.()-]+00|' . self::ENTRE . '(?:\+|[|/,;&\\\\]|(?:ou|et|à|puis)\b|$)|[\s.()-]+0[1-9])';

    /** Numéros courts de Saint-Pierre-et-Miquelon, de Nouvelle-Calédonie et de Polynésie. */
    private const COURT = '(?:\+|00)' . self::ENTRE . '(?:(?:508|687)' . self::ENTRE . '(?:0' . self::ENTRE . ')?[1-9](?:' . self::ENTRE . '\d){5}|689' . self::ENTRE . '(?:0' . self::ENTRE . ')?[1-9](?:' . self::ENTRE . '\d){7})(?!\d)';

    /** Ce qui sépare deux numéros, un mot entre parenthèses avant et « fax » après compris. */
    private const SEPARATEUR = '(?:\s*\([^\d()]{0,30}\))?[\s(]*(?:(?:[/,;&|\\\\-]|\+(?=\s)|\b(?:ou|et|à|puis)\b)[\s(]*)+(?:(?:fax|t[ée]l)\b[\s.:]*)?';

    /** « 01 99 00 00 71 / 72 », « … 71 / 00 72 » : seule la fin du second numéro est écrite, groupée ou non. */
    private const FINS = '(?<fins>(?:' . self::SEPARATEUR . '\d(?:[\s.]*\d){0,8}(?![\s.]*\d))+)';

    /** Neuf chiffres groupés à la française, sans le 0 de tête. */
    private const SANS_ZERO = '(?:[1-9](?:[\s.()-]+\d{2}){4}|[1-9]\d{8}|[1-9]\d{2}(?:[\s.()-]+\d{2}){3})(?!\d)';

    /** @return list<string> E.164 */
    public static function lire(string $brut): array
    {
        $texte = self::nettoyer($brut);
        $entier = NormaliseurTelephone::internationale($brut) ?? NormaliseurTelephone::internationale($texte);
        $trouves = $entier === null ? self::lireTexte($texte) : [$entier];
        // Indicatif étranger sans « + » : à côté d'un numéro déjà lu, dix chiffres au moins (une fin abrégée n'en est pas un).
        $minimum = array_filter($trouves) === [] ? 8 : 10;
        $corrige = self::retablirPrefixes($texte);
        if ($corrige !== $texte) {
            array_push($trouves, ...self::lireTexte($corrige));
        }
        $etranger = self::parSuite($texte, static fn (string $n): string => $n[0] >= '1' && $n[0] <= '9' && self::longueur($n) >= $minimum
            && preg_match('/^' . self::SANS_ZERO . '[\s.()-]/', $n) !== 1 ? "+{$n}" : $n);
        if ($etranger !== $texte) {
            array_push($trouves, ...self::lireTexte($etranger));
        }
        if (array_filter($trouves) === [] && preg_match('/\p{L}/u', $texte) !== 1) {
            $trouves = self::lireTexte((string) preg_replace('/[^\d+]+/u', ' ', $texte)); // « 01,99,00,00,70 » : un signe entre les groupes
        }

        return array_values(array_unique(array_filter($trouves)));
    }

    /**
     * Le champ tel quel s'il porte un seul numéro, ou aucun ; sinon chacun de ses numéros. Pour qui va ôter espaces et tirets avant
     * d'inscrire une opposition : « 01 99 00 00 72 - 70 » y perdrait le second.
     *
     * @return list<string>
     */
    public static function separes(string $champ): array
    {
        $lus = NormaliseurTelephone::internationale($champ) === null ? self::lire($champ) : [];

        return $lus === [] ? [$champ] : $lus;
    }

    /** @return list<?string> */
    private static function lireTexte(string $texte): array
    {
        $trouves = [];
        // La barre sépare deux numéros… ou les groupes d'un seul : les deux lectures comptent.
        foreach ([(string) preg_replace('/[^\d+\s.\-()]+/u', '|', $texte), (string) preg_replace(['~/~', '/[^\d+\s.\-()]+/u'], [' ', '|'], $texte)] as $lecture) {
            foreach (explode('|', $lecture) as $morceau) {
                $lu = NormaliseurTelephone::internationale($morceau);
                array_push($trouves, ...($lu === null ? self::extraire($morceau) : [$lu]));
            }
        }
        preg_match_all('~(?<n>' . self::NUMERO . '|' . self::COURT . ')' . self::FINS . '~iu', $texte, $m, PREG_SET_ORDER);
        foreach ($m as $trouve) {
            foreach (array_filter(self::extraire($trouve['n'])) as $e164) {
                preg_match_all('/\d(?:[\s.]*\d)*/', $trouve['fins'], $fins);
                foreach ($fins[0] as $fin) {
                    $fin = (string) preg_replace('/\D/', '', $fin);
                    $trouves[] = NormaliseurTelephone::internationale(substr($e164, 0, -strlen($fin)) . $fin);
                }
            }
        }

        return $trouves;
    }

    /** Rend son 0 ou son « + » à chaque numéro français ou d'outre-mer mal préfixé : « 1 99 00 00 70 », « 033 1 99… », « +0033 1 99… ». */
    private static function retablirPrefixes(string $texte): string
    {
        return self::parSuite($texte, static function (string $n): string {
            if (preg_match('/^[1-9]/', $n) === 1) {
                // Neuf chiffres, quels que soient les groupes ; au-delà, un poste ou un autre numéro suit.
                return self::longueur($n) === 9 ? "0{$n}" : (preg_match('/^' . self::SANS_ZERO . '/', $n) === 1 ? (string) preg_replace('/(?<!\d)(?=' . self::SANS_ZERO . ')/', '0', $n) : $n);
            }
            if (preg_match('/^\+?[\s.()-]*0[\s.()0-]*(33|262|590|594|596|508)[\s.()-]*(?:0[\s.()-]*)?([1-9](?:[\s.()-]*\d){8})$/', $n, $m) === 1) {
                return "+{$m[1]}{$m[2]}";
            }
            if (preg_match('/^\+[\s.()-]*([1-9](?:[\s.()-]+\d{2}){4})$/', $n, $m) === 1) {
                return "0{$m[1]}"; // un « + » en trop : aucun pays n'écrit ainsi neuf chiffres
            }

            return (string) preg_replace('/((?:(?:\+|00)[\s.()-]*33[\s.()-]*(?:0[\s.()-]*)?|0)[1-9](?:[\s.()-]*\d){8}[\s.()-]+)(?=' . self::SANS_ZERO . ')/', '${1}0', $n);
        });
    }

    /** @param  callable(string): string  $change  appliqué à chaque suite de chiffres, avec ses espaces, points, tirets et parenthèses */
    private static function parSuite(string $texte, callable $change): string
    {
        return (string) preg_replace_callback('/\+?(?:(?<=\+)[\s.()-]*)?\d(?:[\s.()-]*\d)*/', static fn (array $m): string => $change($m[0]), $texte);
    }

    private static function longueur(string $suite): int
    {
        return strlen((string) preg_replace('/\D/', '', $suite));
    }

    /**
     * Les chiffres d'un numéro E.164 sous toutes ses écritures, comme un registre ou une fiche a pu les garder.
     *
     * @return list<string>
     */
    public static function chiffres(string $e164): array
    {
        $formes = [];
        foreach (NormaliseurTelephone::formesInternationales($e164) as $forme) {
            array_push($formes, substr($forme, 1), '00' . substr($forme, 1));
        }
        $national = NormaliseurTelephone::normaliser(str_starts_with($e164, '+508') && strlen($e164) === 10 ? '0' . substr($e164, 1) : $e164);
        if ($national !== null) {
            array_push($formes, $national, '33' . $national, '0033' . $national, substr($national, 1)); // la dernière : un tableur a mangé le 0
        }

        return array_values(array_unique($formes));
    }

    /** @return list<?string> */
    private static function extraire(string $morceau): array
    {
        preg_match_all('~' . self::NUMERO . '~u', $morceau, $suite);
        // Un premier numéro tronqué décale la lecture : chaque début de groupe est aussi essayé.
        preg_match_all('~(?<![\d+])(?=(' . self::NUMERO . '))~u', $morceau, $groupes);
        preg_match_all('~' . self::COURT . '~u', $morceau, $courts);
        $trouves = [];
        foreach (array_unique([...$suite[0], ...$groupes[1], ...$courts[0]]) as $n) {
            $n = trim(preg_match('/^(?:\+|0)/', $n) === 1 ? $n : "+{$n}");
            $lu = NormaliseurTelephone::internationale($n);
            $trouves[] = $lu;
            // Numéro étranger suivi d'un poste : on retire les derniers groupes jusqu'à le lire.
            while ($lu === null && preg_match('/^(.*\d)[\s.()-]+\d+$/su', $n, $m) === 1) {
                $n = $m[1];
                $trouves[] = NormaliseurTelephone::internationale($n);
            }
        }

        return $trouves;
    }

    /** Espaces, tirets et chiffres typographiques ramenés à leur forme simple. */
    private static function nettoyer(string $brut): string
    {
        // Un tableur rend « 199000070.0 » ou « 1.9900007E8 ».
        $brut = (string) preg_replace_callback('/^\s*(\d)[.,](\d+)E\+?(\d{1,2})\s*$/i', static fn (array $m): string => strlen($m[2]) <= (int) $m[3] && strlen($m[2]) >= (int) $m[3] - 2
            ? $m[1] . str_pad($m[2], (int) $m[3], '0') : $m[0], (string) preg_replace('/(?<=\d{9})[.,]0+\s*$/', '', $brut));
        $texte = (string) preg_replace(['/\p{Cf}+/u', '/\p{Z}/u', '/[\p{Pd}\x{2212}]/u'], ['', ' ', '-'], mb_convert_kana($brut, 'a', 'UTF-8'));

        return trim($texte);
    }
}
