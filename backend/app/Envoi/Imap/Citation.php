<?php

namespace App\Envoi\Imap;

/**
 * Sépare ce que la personne a ÉCRIT du message d'origine cité (Outlook, Gmail, Apple Mail, Thunderbird, Yahoo, mobiles ; fr et en). Fonction pure.
 *
 *  - Ligne marquée « > » (le HTML `<blockquote>` cité y est ramené par `ExtraitTexte`) : citée, donc jamais attribuée à la personne ;
 *    elle a pourtant pu écrire DANS la citation : ces lignes sont `incertain` elles aussi. Ce qui suit n'est plus cité.
 *  - En-tête de citation (« De : / Envoyé : », « Le … a écrit : », « -----Message d'origine----- ») suivi de lignes NON marquées :
 *    rien ne dit où la citation finit. Tout ce qui suit est `incertain`, en-tête compris : ni ignoré, ni attribué à la personne.
 */
final class Citation
{
    private const SEPARATEUR = '/^\W{2,}\s*(message d.origine|message original|original message|message transfere|message transmis|forwarded message)\s*\W{2,}$/';

    /** Champs qui, avec « De : », font un en-tête (deux au moins : une phrase qui commence par « De : » n'en est pas un). */
    private const CHAMPS = '/(?<![a-z])(envoye|sent|date|a|to|cc|objet|subject)\s?:/';

    private const DEBUT_ATTRIBUTION = '/^(le|on) .*\d/';

    private const LIGNES_ENTETE = 6;

    private const LIGNES_ATTRIBUTION = 4;

    /** @return array{ecrit: string, incertain: string} */
    public static function separer(string $corps): array
    {
        $lignes = Pcre::decouper('/\R/u', $corps);
        $ecrit = $incertain = [];
        for ($i = 0, $n = count($lignes); $i < $n; $i++) {
            if (self::marquee($lignes[$i])) {
                $incertain[] = $lignes[$i];

                continue;
            }
            $entete = self::entete($lignes, $i);
            if ($entete === 0) {
                $ecrit[] = $lignes[$i];

                continue;
            }
            array_push($incertain, ...array_slice($lignes, $i, $entete));
            $i += $entete;
            while ($i < $n && trim($lignes[$i]) === '') {
                $i++;
            }
            if ($i < $n && ! self::marquee($lignes[$i])) {
                array_push($incertain, ...array_slice($lignes, $i));
                break;
            }
            $i--;
        }

        return ['ecrit' => implode("\n", $ecrit), 'incertain' => implode("\n", $incertain)];
    }

    /** Minuscules sans accent (accents décomposés d'Apple compris), blancs réduits. */
    public static function normaliser(string $t): string
    {
        $t = \Normalizer::normalize($t, \Normalizer::FORM_C) ?: $t;
        $t = strtr(mb_strtolower($t), [
            'à' => 'a', 'â' => 'a', 'ä' => 'a', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
            'î' => 'i', 'ï' => 'i', 'ô' => 'o', 'ö' => 'o', 'ù' => 'u', 'û' => 'u', 'ü' => 'u',
            'ç' => 'c', '’' => ' ', "'" => ' ',
        ]);

        return Pcre::remplacer('/\s+/u', ' ', $t);
    }

    public static function marquee(string $ligne): bool
    {
        return str_starts_with(ltrim($ligne), '>');
    }

    /**
     * Nombre de lignes de l'en-tête de citation qui commence ici, 0 s'il n'y en a pas.
     *
     * @param  list<string>  $lignes
     */
    private static function entete(array $lignes, int $i): int
    {
        $ligne = trim(self::normaliser($lignes[$i]), ' *');
        if (Pcre::correspond(self::SEPARATEUR, $ligne)) {
            return 1;
        }
        if (Pcre::correspond('/^(de|from)\W{0,3}:/', $ligne)) {
            $bloc = self::normaliser(str_replace('*', '', implode("\n", array_slice($lignes, $i, self::LIGNES_ENTETE))));

            return count(array_unique(Pcre::tousLesGroupes1(self::CHAMPS, $bloc))) >= 2 ? 1 : 0;
        }
        // « Le <date>, X <x@y> a écrit : » : souvent coupé sur plusieurs lignes par la messagerie.
        if (Pcre::correspond(self::DEBUT_ATTRIBUTION, $ligne)) {
            for ($k = 1, $texte = ''; $k <= self::LIGNES_ATTRIBUTION && isset($lignes[$i + $k - 1]) && ! self::marquee($lignes[$i + $k - 1]); $k++) {
                $suite = trim(self::normaliser($lignes[$i + $k - 1]));
                if ($k > 1 && Pcre::correspond(self::DEBUT_ATTRIBUTION, $suite)) {
                    return 0; // l'attribution commence plus bas : cette ligne-ci est de la personne
                }
                $texte .= ' ' . $suite;
                if (Pcre::correspond('/(\d{1,2}[:h]\d{2}|\d{4}).*(a ecrit|wrote) ?:$/', $texte)) {
                    return $k;
                }
            }
        }

        return 0;
    }
}
