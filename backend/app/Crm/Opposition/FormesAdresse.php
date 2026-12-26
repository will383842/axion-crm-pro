<?php

namespace App\Crm\Opposition;

/**
 * X7 / M5 — les FORMES sous lesquelles une même adresse peut se présenter, pour que l'opposition la retrouve.
 *
 * Une opposition posée sur `nom@exemple.test` doit aussi arrêter `Nom@Exemple.test.` (point final), `nom+x@exemple.test`
 * (alias), `nom@exemple.test` suivi d'un espace insécable, ou le même domaine accentué (IDN) face à sa forme `xn--`.
 *
 * LECTURE SEULE, sans base ni réseau. On ne touche PAS à `ListeSuppression::empreinte` (source unique, partagée avec le site) :
 * l'appelant calcule l'empreinte de CHAQUE variante avec elle.
 *
 * Limite assumée : on ne peut pas énumérer des empreintes. Une opposition enregistrée sur `nom+x@…` ne couvre donc PAS
 * `nom@…`. On accepte de trop exclure, jamais de trop envoyer.
 */
final class FormesAdresse
{
    /** Espaces Unicode : blancs, insécable, fine insécable, chiffre, largeur nulle, joint, mot-lieur, BOM. */
    private const ESPACES = '/[\s\x{00A0}\x{2007}\x{202F}\x{200B}-\x{200D}\x{2060}\x{FEFF}]+/u';

    /** {@see self::ESPACES}, telle que Postgres la lit. */
    private const ESPACES_BASE = '[[:space:]\\u00A0\\u2007\\u202F\\u200B-\\u200D\\u2060\\uFEFF]';

    /** Plafond de formes : borne le nombre de paramètres SQL par lot (7 × 1000 lignes ≪ 65 535). */
    public const MAX = 7;

    /**
     * @return list<string> formes dédoublonnées, la forme d'origine (minuscule, rognée) en tête ; jamais vide
     */
    public static function variantes(string $brute): array
    {
        $origine = mb_strtolower(trim($brute));
        $formes = [$origine];

        $sans = preg_replace(self::ESPACES, '', $origine);
        $sans = is_string($sans) ? $sans : $origine;
        $formes[] = $sans;

        $arobase = strrpos($sans, '@');
        if ($arobase !== false && $arobase > 0) {
            $locale = substr($sans, 0, $arobase);
            $domaine = rtrim(substr($sans, $arobase + 1), '.');

            $domaines = [$domaine];
            if ($domaine !== '') {
                foreach ([IDNA_NONTRANSITIONAL_TO_ASCII => 'idn_to_ascii', IDNA_NONTRANSITIONAL_TO_UNICODE => 'idn_to_utf8'] as $option => $fonction) {
                    $converti = $fonction($domaine, $option, INTL_IDNA_VARIANT_UTS46);
                    if (is_string($converti) && $converti !== '') {
                        $domaines[] = $converti;
                    }
                }
            }

            $plus = strpos($locale, '+');
            $locales = $plus === false || $plus === 0 ? [$locale] : [$locale, substr($locale, 0, $plus)];

            foreach ($locales as $l) {
                foreach ($domaines as $dom) {
                    $formes[] = $l . '@' . $dom;
                }
            }
        }

        return array_slice(array_values(array_unique(array_filter($formes, static fn (string $f): bool => $f !== ''))), 0, self::MAX) ?: [$origine];
    }

    /**
     * Les casses d'une même adresse pour une colonne `citext` : la base ignore la casse des lettres simples, pas celle des lettres accentuées. Presque toujours une seule.
     *
     * @return non-empty-list<string> la forme de référence, tout en minuscules, en tête
     */
    public static function casses(string $brute): array
    {
        $minuscule = mb_strtolower(trim($brute));
        $premiere = mb_strtoupper(mb_substr($minuscule, 0, 1)) . mb_substr($minuscule, 1);

        $casses = array_map('strtolower', [$minuscule, trim($brute), $premiere, mb_strtoupper($minuscule)]);

        // « ß » devient « SS » en majuscules, et « ss » est l'adresse de quelqu'un d'autre : on ne garde que ce qui redonne la même adresse en minuscules.
        return array_values(array_unique(array_filter($casses, static fn (string $a): bool => mb_strtolower($a) === $minuscule))) ?: [$minuscule];
    }

    /**
     * {@see self::casses()} de chacune de ces formes : ce qu'une lecture cherche dans une colonne `citext`. La réponse se compare en minuscules.
     *
     * @param  array<array-key, string>  $formes
     * @return list<string>
     */
    public static function toutesCasses(array $formes): array
    {
        return array_values(array_unique(array_merge([], ...array_map(self::casses(...), array_values($formes)))));
    }

    /** {@see self::casses()}, en un tableau SQL à comparer par `= ANY(?::citext[])`. */
    public static function cassesSql(string $brute): string
    {
        return '{' . implode(',', array_map(static fn (string $a): string => '"' . addcslashes($a, '"\\') . '"', self::casses($brute))) . '}';
    }

    /**
     * Ce que `empreinte_adresse_sql` calcule pour chacune de ces casses. Pour CHERCHER seulement : l'empreinte enregistrée reste celle de la forme minuscule.
     *
     * @return non-empty-list<string>
     */
    public static function empreintesEnBase(string $brute): array
    {
        return array_map(static fn (string $a): string => hash('sha256', $a), self::casses($brute));
    }

    /**
     * Le domaine d'une adresse sous toutes ses formes (sans point final), pour le registre de domaines.
     *
     * @return list<string>
     */
    public static function domaines(string $brute): array
    {
        $liste = [];
        foreach (self::variantes($brute) as $forme) {
            $pos = strrpos($forme, '@');
            if ($pos !== false) {
                $liste[rtrim(substr($forme, $pos + 1), '.')] = true;
            }
        }
        unset($liste['']);

        return array_map('strval', array_keys($liste));
    }

    /**
     * Les écritures d'une adresse sans son alias : deux adresses qui en partagent une arrivent dans la même boîte. Jumelle SQL : {@see self::sansAliasSql()}.
     *
     * @return list<string>
     */
    public static function sansAlias(string $brute): array
    {
        $sans = array_map(static fn (string $f): string => rtrim((string) preg_replace([self::ESPACES, '/(?<=.)\\+[^@]*@/u'], ['', '@'], $f), '.'), self::variantes($brute));

        return array_values(array_unique($sans));
    }

    /** L'expression SQL de {@see self::sansAlias()} pour une colonne ; le domaine y garde l'écriture de la base, comparée à toutes celles de l'adresse. */
    public static function sansAliasSql(string $colonne): string
    {
        return "rtrim(regexp_replace(regexp_replace(lower({$colonne}::text), '" . self::ESPACES_BASE . "+', '', 'g'), '(.)\\+[^@]*@', '\\1@'), '.')";
    }

    /** Un motif `LIKE` que porte toute écriture de cette adresse : ses lettres locales dans l'ordre, puis l'arobase. */
    public static function motifSql(string $adresse): string
    {
        $locale = mb_str_split((string) strstr($adresse, '@', true));

        return '%' . implode('%', array_map(static fn (string $c): string => addcslashes($c, '%_\\'), $locale)) . '%@%';
    }
}
