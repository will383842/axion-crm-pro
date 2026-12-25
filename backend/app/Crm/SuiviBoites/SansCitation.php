<?php

namespace App\Crm\SuiviBoites;

use App\Envoi\Imap\EchecAnalyse;
use App\Envoi\Imap\ExtraitTexte;
use App\Envoi\Imap\Pcre;

/**
 * Ce que l'auteur a écrit, sans le message auquel il répond ni celui qu'il transfère : ces mots-là sont d'une autre personne. Tout est coupé à la
 * PREMIÈRE marque de citation. Dans le doute (analyse impossible), aucun texte n'est gardé. Fonction pure.
 */
final class SansCitation
{
    private const HTML = '#<blockquote\b|<[^>]+(?:gmail_quote|zmail_extra|yahoo_quoted|divRplyFwdMsg|moz-cite-prefix)#i';

    private const MARQUES = '~^(?:'
        . '[ \t]*>'
        . '|[ \t]*(?:Le|On)\b[^\n]{0,300}(?:\n[^\n]{0,300}){0,2}?(?:a[ \t\x{00A0}]+écrit|a[ \t]*\n[ \t]*écrit|wrote)[ \t\x{00A0}]*:'
        . '|[ \t]*-{2,}[^\n]{0,20}(?:Message d.origine|Original Message|Forwarded message|Message transféré|On .{0,200} wrote)'
        . '|[ \t]*_{20,}[ \t]*$'
        . '|[ \t*]*(?:De|From)[ \t\x{00A0}*]*:[^\n]*\n(?:[^\n]*\n){0,3}?[ \t*]*(?:À|A|To|Objet|Subject|Envoyé|Sent|Date)[ \t\x{00A0}*]*:'
        . ')~imu';

    public static function garder(string $texteBrut, string $html): string
    {
        try {
            if (trim($texteBrut) === '' && preg_match(self::HTML, $html, $m, PREG_OFFSET_CAPTURE) === 1) {
                $html = substr($html, 0, $m[0][1]);
            }
            $texte = Pcre::remplacer('/\r\n?/', "\n", ExtraitTexte::choisir($texteBrut, $html));
            $trouve = preg_match(self::MARQUES, $texte, $m, PREG_OFFSET_CAPTURE);
            if ($trouve === false) {
                return '';
            }

            return trim($trouve === 1 ? substr($texte, 0, $m[0][1]) : $texte);
        } catch (EchecAnalyse) {
            return '';
        }
    }
}
