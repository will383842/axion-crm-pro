<?php

namespace App\Crm\RelationsLinkedin;

use App\Envoi\Conformite\RegistreOppositionLinkedin;
use App\Support\LinkedinSlug;
use Normalizer;

/**
 * Ce qu'on lit d'une ligne du fichier des relations : la clé du profil, le nom à comparer, la date.
 * Aucune lecture de LinkedIn : tout vient du texte reçu.
 */
final class ProfilRelation
{
    /** Débuts de mois français et anglais, sans accent (« juin » et « juil » avant toute coupe plus courte). */
    private const MOIS = [
        'jan' => 1, 'fev' => 2, 'feb' => 2, 'mar' => 3, 'avr' => 4, 'apr' => 4, 'mai' => 5, 'may' => 5, 'juin' => 6, 'jun' => 6,
        'juil' => 7, 'jul' => 7, 'aou' => 8, 'aug' => 8, 'sep' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12,
    ];

    /**
     * Clé d'un profil de personne : slug en minuscules, accents recomposés. Null : « sans lien sûr » (page
     * d'entreprise, lien court, identifiant interne `ACoAA…`, texte illisible).
     */
    public static function cle(string $url): ?string
    {
        if (stripos($url, '/in/') === false) {
            return null;
        }
        $slug = self::cleDeContact($url);

        return $slug === null || (str_starts_with($slug, 'acoaa') && strlen($slug) >= 20) ? null : $slug;
    }

    /** Même clé pour un lien déjà au CRM, qui peut n'être qu'un identifiant nu. */
    public static function cleDeContact(string $lien): ?string
    {
        $slug = LinkedinSlug::normalize($lien);
        if ($slug === null) {
            return null;
        }
        $nfc = Normalizer::normalize($slug, Normalizer::FORM_C);

        return $nfc === false ? $slug : mb_strtolower($nfc);
    }

    /** @return list<string> les deux écritures des accents, comme le registre des refus a pu les recevoir */
    public static function formes(string $cle): array
    {
        $nfd = Normalizer::normalize($cle, Normalizer::FORM_D);

        return $nfd === false || $nfd === $cle ? [$cle] : [$cle, $nfd];
    }

    /** Empreinte rangée en table : celle du registre des refus, pour un profil lisible. */
    public static function empreinte(string $cle): string
    {
        return RegistreOppositionLinkedin::empreinte($cle);
    }

    public static function lien(string $cle): string
    {
        return 'https://www.linkedin.com/in/' . rawurlencode($cle);
    }

    /** Sert à COMPARER seulement : sans emojis, parenthèses, ni ce qui suit une virgule. Le nom gardé reste celui du fichier. */
    public static function nomPourComparer(string $texte): string
    {
        $texte = (string) preg_replace('/\([^)]*\)?|,.*$|[\p{So}\p{Sk}\x{FE0F}\x{200D}\x{1F3FB}-\x{1F3FF}]/u', ' ', $texte);

        return trim((string) preg_replace('/\s+/u', ' ', $texte));
    }

    /** « 30 Dec 2025 », « 3 févr. 2024 » ou « 2025-12-30 » ; sinon null, jamais devinée. */
    public static function date(string $texte): ?string
    {
        $texte = trim($texte);
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $texte, $m) === 1) {
            [$a, $mois, $j] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } elseif (preg_match('/^(\d{1,2})(?:er)?[ -](\p{L}+)\.?[ -](\d{4})$/u', $texte, $m) === 1) {
            $nu = strtr(mb_strtolower($m[2]), ['é' => 'e', 'è' => 'e', 'û' => 'u']);
            $mois = self::MOIS[substr($nu, 0, 4)] ?? self::MOIS[substr($nu, 0, 3)] ?? 0;
            [$a, $j] = [(int) $m[3], (int) $m[1]];
        } else {
            return null;
        }

        return checkdate($mois, $j, $a) ? sprintf('%04d-%02d-%02d', $a, $mois, $j) : null;
    }
}
