<?php

namespace App\Envoi\Imap;

/**
 * Texte lisible d'un message pour la classification. Fonction pure.
 * Un échec d'analyse (UTF-8 invalide, limite PCRE) lève `EchecAnalyse` : jamais de chaîne vide silencieuse.
 * Borné à 4 000 caractères : on ne garde jamais plus que ce qu'il faut pour
 * reconnaître un STOP, et rien de cela n'est persisté.
 */
final class ExtraitTexte
{
    public const LIMITE = 4000;

    /** Repères internes (caractères de contrôle, retirés du HTML reçu) : début de citation, début de simple retrait, fin. */
    private const CITE = "\x02";

    private const RETRAIT = "\x03";

    private const FIN = "\x04";

    /** Le texte brut s'il existe, à défaut le HTML débarrassé de ses balises. */
    public static function choisir(string $texteBrut, string $html): string
    {
        $brut = trim($texteBrut);
        if ($brut !== '') {
            return self::borner($brut);
        }

        return self::depuisHtml($html);
    }

    public static function depuisHtml(string $html): string
    {
        // On borne AVANT d'analyser (un HTML énorme ne doit pas coûter cher), mais
        // assez large pour que les balises <style>/<head> n'occupent pas tout le budget.
        $html = substr($html, 0, 200_000);
        $html = Pcre::remplacer('#<(script|style|head)\b[^>]*>.*?</\1\s*>#is', ' ', $html);
        $html = str_replace([self::CITE, self::RETRAIT, self::FIN], '', $html);
        // Un `<blockquote>` nu n'est qu'un retrait : la personne a pu y écrire. Seul celui que la messagerie déclare cité est une citation.
        $html = Pcre::remplacer('#<blockquote\b[^>]*(type\s*=\s*["\']?cite|\bcite\s*=|gmail_quote|protonmail_quote)[^>]*>#i', "\n" . self::CITE . "\n", $html);
        $html = Pcre::remplacer('#<blockquote\b[^>]*>#i', "\n" . self::RETRAIT . "\n", $html);
        $html = Pcre::remplacer('#</blockquote\s*>#i', "\n" . self::FIN . "\n", $html);
        $html = Pcre::remplacer('#<br\s*/?>|</?(p|div|li|tr|h[1-6]|hr)\b[^>]*>#i', "\n", $html);
        $texte = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $texte = Pcre::remplacer('/[ \t\x{00A0}]+/u', ' ', $texte);
        $texte = Pcre::remplacer('/\s*\n\s*/u', "\n", $texte);

        return self::borner(self::marquerCitations(trim($texte)));
    }

    /** Trop long : les lignes citées (« > ») partent d'abord, pour garder ce que la personne a écrit SOUS la citation. */
    private static function borner(string $texte): string
    {
        if (mb_strlen($texte) > self::LIMITE) {
            $lignes = Pcre::decouper('/\R/u', $texte);
            // Une ligne par citation reste : c'est elle qui prouve que la suite n'est plus citée.
            $texte = implode("\n", array_filter($lignes, static fn (string $l, int $i): bool => ! Citation::marquee($l) || ! Citation::marquee($lignes[$i - 1] ?? ''), ARRAY_FILTER_USE_BOTH));
        }

        return mb_substr($texte, 0, self::LIMITE);
    }

    /** Lignes d'un `<blockquote>` cité : « > » devant, comme en texte. Balises mal fermées : rien n'est marqué (la frontière reste incertaine). */
    private static function marquerCitations(string $texte): string
    {
        $pile = $sortie = $marquees = [];
        $equilibre = true;
        foreach (explode("\n", $texte) as $ligne) {
            if ($ligne === self::CITE || $ligne === self::RETRAIT) {
                $pile[] = $ligne;
            } elseif ($ligne === self::FIN) {
                $equilibre = array_pop($pile) !== null && $equilibre;
            } else {
                $sortie[] = $ligne;
                $marquees[] = in_array(self::CITE, $pile, true) ? '> ' . $ligne : $ligne;
            }
        }

        return implode("\n", $equilibre && $pile === [] ? $marquees : $sortie);
    }
}
