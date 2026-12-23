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
        . '|(?:\+|00)[1-9](?:' . self::ENTRE . '\d){7,14}?(?=\s+-\s|' . self::ENTRE . '(?:\+|00|[|/,;&]|(?:ou|et)\b|$)|[\s.()-]+0[1-9])';

    /** Numéros courts de Saint-Pierre-et-Miquelon, de Nouvelle-Calédonie et de Polynésie. */
    private const COURT = '(?:\+|00)' . self::ENTRE . '(?:(?:508|687)' . self::ENTRE . '(?:0' . self::ENTRE . ')?[1-9](?:' . self::ENTRE . '\d){5}|689' . self::ENTRE . '(?:0' . self::ENTRE . ')?[1-9](?:' . self::ENTRE . '\d){7})(?!\d)';

    /** « 01 99 00 00 71 / 72 » : seule la fin du second numéro est écrite. */
    private const FINS = '(?<fins>(?:\s*(?:[/,;&-]|\b(?:ou|et)\b)\s*\d{1,4}(?![\s.]*\d))+)';

    /** @return list<string> E.164 */
    public static function lire(string $brut): array
    {
        $texte = self::nettoyer($brut);
        $entier = NormaliseurTelephone::internationale($brut) ?? NormaliseurTelephone::internationale($texte);
        if ($entier !== null) {
            return [$entier];
        }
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
                preg_match_all('/\d+/', $trouve['fins'], $fins);
                foreach ($fins[0] as $fin) {
                    $trouves[] = substr($e164, 0, -strlen($fin)) . $fin;
                }
            }
        }
        if ($trouves === [] && preg_match('/^[1-9][\d\s.\-()]+$/', trim($texte)) === 1) {
            $trouves[] = NormaliseurTelephone::internationale('+' . trim($texte)); // indicatif étranger sans « + »
        }

        return array_values(array_unique(array_filter($trouves)));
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
            array_push($formes, $national, '33' . $national, '0033' . $national);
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
        $texte = (string) preg_replace(['/\p{Cf}+/u', '/\p{Z}/u', '/[\p{Pd}\x{2212}]/u'], ['', ' ', '-'], mb_convert_kana($brut, 'a', 'UTF-8'));

        return trim($texte);
    }
}
