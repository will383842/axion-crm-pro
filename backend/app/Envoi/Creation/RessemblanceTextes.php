<?php

namespace App\Envoi\Creation;

use Illuminate\Support\Str;

/**
 * Lot P-C : à quel point deux messages (objet et corps) se ressemblent. Classe PURE : ni base, ni réseau, ni configuration.
 * Ce qui change d'un destinataire à l'autre (champs de fusion) et la mise en forme (casse, accents, ponctuation) ne comptent pas.
 */
final class RessemblanceTextes
{
    /** Mots consécutifs par suite : assez long pour ignorer les tournures courantes, assez court pour survivre à un prénom changé. */
    public const MOTS_PAR_SUITE = 5;

    /** Mots comparés par message, les premiers : un message fait quelques centaines de mots ; au-delà, on borne le calcul et la mémoire. */
    public const MOTS_MAX = 2000;

    /** Part de suites communes à partir de laquelle deux textes sont « presque les mêmes » (décision du lot P-C : 80 %, atteint = alerte). */
    public const SEUIL = 0.8;

    /**
     * Suites de 5 mots du message, sans doublon. Null = moins de 5 mots utiles, ou texte illisible : on ne sait pas comparer, ce n'est jamais « différent ».
     *
     * @return non-empty-array<string, true>|null
     */
    public static function suites(string $objet, string $corps): ?array
    {
        $mots = array_slice(self::mots($objet . "\n" . $corps), 0, self::MOTS_MAX);
        $suites = [];
        for ($i = 0, $n = count($mots) - self::MOTS_PAR_SUITE; $i <= $n; $i++) {
            $suites[implode(' ', array_slice($mots, $i, self::MOTS_PAR_SUITE))] = true;
        }

        return $suites === [] ? null : $suites;
    }

    /**
     * Part de suites communes, de 0 à 1, comptée sur le texte le plus COURT : un paragraphe ajouté ne cache pas une copie. Null si l'un n'est pas comparable.
     *
     * @param  non-empty-array<string, true>|null  $a
     * @param  non-empty-array<string, true>|null  $b
     */
    public static function part(?array $a, ?array $b): ?float
    {
        return $a === null || $b === null ? null : (float) (count(array_intersect_key($a, $b)) / min(count($a), count($b)));
    }

    public static function proche(float $part): bool
    {
        return $part >= self::SEUIL;
    }

    /** @return list<string> mots utiles, en minuscules sans accent ; aucun si le texte est illisible */
    public static function mots(string $texte): array
    {
        if (! mb_check_encoding($texte, 'UTF-8')) {
            return [];
        }
        // Le pied que l'envoi ajoute n'est pas dans le texte saisi ; un pied recopié à la main suit la même ligne « -- » (`ComposeurMessage`).
        $sansPied = preg_split('/^--[ \t]*\r?$/m', $texte, 2)[0] ?? '';
        $sansChamps = (string) preg_replace('/\{\{.*?\}\}/s', ' ', $sansPied);

        return preg_split('/[^a-z0-9]+/', Str::lower(Str::ascii($sansChamps)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }
}
