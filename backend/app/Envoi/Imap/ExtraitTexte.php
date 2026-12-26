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

    /** @return list<string> adresses des liens, telles qu'écrites : lues seulement, jamais ouvertes ni rendues */
    public static function liens(string $html): array
    {
        return array_map(
            static fn (string $u): string => html_entity_decode($u, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            array_slice(Pcre::tousLesGroupes1('#<a\b[^<>]*?\bhref\s*=\s*["\']?\s*(https?://[^"\'\s<>]+)#i', substr($html, 0, 200_000)), 0, 200),
        );
    }

    public static function depuisHtml(string $html): string
    {
        // On borne AVANT d'analyser (un HTML énorme ne doit pas coûter cher), mais
        // assez large pour que les balises <style>/<head> n'occupent pas tout le budget.
        $html = substr($html, 0, 200_000);
        $html = self::sansBlocs(str_replace([self::CITE, self::RETRAIT, self::FIN, "\r\n", "\r"], ['', '', '', "\n", "\n"], $html));
        // Les motifs ci-dessous s'arrêtent au « < » suivant : temps linéaire, même sans le JIT de PCRE.
        $html = Pcre::remplacer('#<(https?://[^<>\s]+)>#i', ' : $1 ', $html); // adresse entre chevrons (texte d'Outlook) : pas une balise
        // Notre lien de pied garde son adresse : c'est elle qui le distingue d'un « Se désinscrire » écrit par la personne.
        $html = Pcre::remplacerPar('#<a\b([^<>]*)>((?:[^<]|<(?!/?a\b)){0,500}+)</a#i', static function (array $m): string {
            $lien = Pcre::groupes('#\bhref\s*=\s*["\']?\s*(https?://[^"\'\s]+)#i', $m[1]);
            $texte = trim(Citation::normaliser(html_entity_decode(strip_tags($m[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8')));

            return $lien !== null && $texte === 'se desinscrire' ? "<a>{$m[2]} : {$lien[0]}</a" : $m[0];
        }, $html);
        // Un `<blockquote>` nu n'est qu'un retrait : la personne a pu y écrire. Seul celui que la messagerie déclare cité est une citation.
        $html = Pcre::remplacerPar('#<blockquote\b([^<>]*)>#i', static fn (array $m): string => "\n"
            . (Pcre::correspond('#type\s*=\s*["\']?cite|\bcite\s*=|gmail_quote|protonmail_quote#i', $m[1]) ? self::CITE : self::RETRAIT) . "\n", $html);
        $html = Pcre::remplacer('#</blockquote\s*>#i', "\n" . self::FIN . "\n", $html);
        $html = Pcre::remplacer('#<br\s*/?>|</?(p|div|li|tr|h[1-6]|hr)\b[^>]*>#i', "\n", $html);
        $texte = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $texte = Pcre::remplacer('/[ \t\f\x0B\x{00A0}]+/u', ' ', $texte);
        $texte = Pcre::remplacer('/\s*\n\s*/u', "\n", $texte);

        return self::borner(self::marquerCitations(trim($texte)));
    }

    /** Retire `<script>`, `<style>` et `<head>` avec leur contenu. Chaque fermeture n'est cherchée qu'une fois : temps linéaire. */
    private static function sansBlocs(string $html): string
    {
        foreach (['script', 'style', 'head'] as $nom) {
            $sortie = '';
            $ici = 0;
            while (preg_match("#<{$nom}\\b[^<>]*>#i", $html, $debut, PREG_OFFSET_CAPTURE, $ici) === 1
                && preg_match("#</{$nom}\\s*+>#i", $html, $fin, PREG_OFFSET_CAPTURE, $debut[0][1]) === 1) {
                $sortie .= substr($html, $ici, $debut[0][1] - $ici) . ' ';
                $ici = $fin[0][1] + strlen($fin[0][0]);
            }
            if (preg_last_error() !== PREG_NO_ERROR) {
                throw new EchecAnalyse('preg_match : ' . preg_last_error_msg());
            }
            $html = $sortie . substr($html, $ici);
        }

        return $html;
    }

    /** Trop long : les lignes citées (« > ») partent d'abord, pour garder ce que la personne a écrit SOUS la citation. */
    private static function borner(string $texte): string
    {
        if (mb_strlen($texte) > self::LIMITE) {
            $lignes = Pcre::decouper('/\R/u', $texte);
            // Restent la première ligne de chaque citation (elle prouve que la suite n'est plus citée) et tout mot d'arrêt (un doute à garder).
            $texte = implode("\n", array_filter($lignes, static fn (string $l, int $i): bool => ! Citation::marquee($l) || ! Citation::marquee($lignes[$i - 1] ?? '') || Classificateur::motDArret($l), ARRAY_FILTER_USE_BOTH));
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
