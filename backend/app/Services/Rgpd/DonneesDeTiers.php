<?php

namespace App\Services\Rgpd;

use stdClass;

/**
 * Ce qui, dans le dossier d'une personne, appartient à quelqu'un d'autre (art. 15 § 4) : les autres adresses e-mail d'un texte sont masquées, et une
 * ligne rattachée à une autre personne ne livre que sa date et sa nature.
 */
final class DonneesDeTiers
{
    public const ADRESSE_MASQUEE = '[adresse d’une autre personne]';

    public const CONTENU_MASQUE = 'Cet échange concerne une autre personne et cite votre adresse : son contenu est masqué.';

    private const ADRESSE = '/[\p{L}\p{N}._%+\'-]+@[\p{L}\p{N}-]+(?:\.[\p{L}\p{N}-]+)+/u';

    /** Motif `ILIKE` qui contient l'adresse telle quelle : `_` et `%` n'y sont pas des jokers. */
    public static function motif(string $email): string
    {
        return '%' . addcslashes($email, '\\%_') . '%';
    }

    /** L'adresse ENTIÈRE figure-t-elle dans la valeur ? `x<adresse>` et `<adresse>.org` sont à quelqu'un d'autre. */
    public static function cite(mixed $valeur, string $email): bool
    {
        if (is_array($valeur)) {
            foreach ($valeur as $v) {
                if (self::cite($v, $email)) {
                    return true;
                }
            }

            return false;
        }
        $adresse = preg_quote($email, '/');

        return is_string($valeur) && preg_match("/(?<![\\p{L}\\p{N}._%+-]){$adresse}(?![\\p{L}\\p{N}-]|\\.[\\p{L}\\p{N}])/iu", $valeur) === 1;
    }

    /** Toute adresse e-mail autre que la sienne, à toute profondeur, clés comprises. */
    public static function masquer(mixed $valeur, string $email): mixed
    {
        if (is_array($valeur)) {
            $rendu = [];
            foreach ($valeur as $cle => $v) {
                $rendu[is_string($cle) ? self::masquer($cle, $email) : $cle] = self::masquer($v, $email);
            }

            return $rendu;
        }
        if (! is_string($valeur)) {
            return $valeur;
        }

        return preg_replace_callback(self::ADRESSE, static fn (array $m): string => mb_strtolower($m[0]) === $email ? $m[0] : self::ADRESSE_MASQUEE, $valeur)
            ?? self::ADRESSE_MASQUEE; // texte illisible : on ne livre pas ce qu'on n'a pas pu contrôler
    }

    /** Le contenu d'une activité sans l'identifiant du collègue qui a annulé ; l'écran, lui, le lit en base. */
    public static function sansCollegue(mixed $contenu): mixed
    {
        if (is_array($contenu)) {
            unset($contenu['annule_par']);
        }

        return $contenu;
    }

    /**
     * Une ligne d'activité telle que la personne peut la lire, ou null si elle ne la concerne pas.
     *
     * @param  list<string>  $cles  ses clés de personne
     * @param  list<int>  $fiches  ses contacts
     * @return array<string, mixed>|null
     */
    public static function activite(stdClass $ligne, string $email, array $cles, array $fiches): ?array
    {
        $l = (array) $ligne;
        unset($l['user_id']); // le collègue qui a agi
        $l['payload'] = self::sansCollegue(json_decode((string) $l['payload'], true));
        $sienne = self::sienne($ligne, $cles, $fiches, false);
        if (! $sienne && ! self::cite([$l['payload'], $l['content'], $l['title']], $email)) {
            return null;
        }
        if (! $sienne && ($l['person_key'] !== null || $l['contact_id'] !== null)) {
            return array_intersect_key($l, ['id' => 1, 'type' => 1, 'kind' => 1, 'occurred_at' => 1, 'created_at' => 1]) + ['title' => null, 'content' => self::CONTENU_MASQUE];
        }

        return (array) self::masquer($l, $email);
    }

    /**
     * Cette activité est-elle rattachée à elle ? `$adressePartagee` : si elle nomme un contact, lui seul compte, la clé de personne ne prouve plus rien.
     *
     * @param  list<string>  $cles
     * @param  list<int>  $fiches
     */
    public static function sienne(stdClass $l, array $cles, array $fiches, bool $adressePartagee): bool
    {
        $parContact = in_array((int) $l->contact_id, $fiches, true);

        return $adressePartagee && $l->contact_id !== null ? $parContact : $parContact || in_array($l->person_key, $cles, true);
    }

    /**
     * Rattachée à l'une des personnes de l'adresse, ou citant l'adresse entière.
     *
     * @param  list<string>  $cles
     * @param  list<int>  $fiches
     */
    public static function concerne(stdClass $l, string $email, array $cles, array $fiches): bool
    {
        return self::sienne($l, $cles, $fiches, false) || self::cite([json_decode((string) $l->payload, true), $l->content, $l->title], $email);
    }

    /**
     * Une fiche à elle, sans les adresses de quelqu'un d'autre. Les colonnes JSON sont lues avant d'être masquées, puis réécrites telles quelles.
     *
     * @return array<string, mixed>
     */
    public static function fiche(stdClass $ligne, string $email): array
    {
        return array_map(static function (mixed $v) use ($email): mixed {
            $lu = is_string($v) && in_array($v[0] ?? '', ['{', '['], true) ? json_decode($v, true) : null;

            return is_array($lu) && $lu !== [] ? json_encode(self::masquer($lu, $email), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : self::masquer($v, $email);
        }, (array) $ligne);
    }

    /**
     * Un courriel échangé avec la personne, ou null s'il n'est ni d'elle ni à elle.
     *
     * @return array<string, mixed>|null
     */
    public static function courriel(stdClass $ligne, string $email): ?array
    {
        $l = (array) $ligne;

        return self::cite([$l['from_address'], $l['to_addresses']], $email) ? (array) self::masquer($l, $email) : null;
    }
}
