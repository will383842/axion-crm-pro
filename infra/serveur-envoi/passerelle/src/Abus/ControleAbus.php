<?php

declare(strict_types=1);

namespace Passerelle\Abus;

/**
 * Contrôle du contenu (ENV-L1B) : domaine expéditeur et liens. Le message est DÉCODÉ (MIME imbriqué, quoted-printable,
 * base64, entités HTML) ; tout ce qui ne peut pas être lu avec certitude est refusé.
 */
final class ControleAbus
{
    private const PROFONDEUR_MAX = 6;

    private const JEUX = ['', 'utf-8', 'us-ascii', 'iso-8859-1', 'iso-8859-15', 'windows-1252'];

    /** @param array{domaines_from:list<string>,hotes_liens:list<string>,domaines_interdits:list<string>,domaines_suspendus:list<string>} $limites */
    public function __construct(private readonly array $limites) {}

    /** `$domaine` = domaine du From (le Validateur a déjà imposé From et Return-Path alignés). */
    public function domaineAutorise(string $domaine): bool
    {
        return in_array($domaine, $this->limites['domaines_from'], true)
            && ! in_array($domaine, $this->limites['domaines_suspendus'], true)
            && ! $this->interdit($domaine);
    }

    public function liensAutorises(string $partie, int $profondeur = 0): bool
    {
        [$tete, $corps] = str_starts_with($partie, "\r\n") ? ['', substr($partie, 2)] : array_pad(explode("\r\n\r\n", $partie, 2), 2, '');
        $entetes = [];
        foreach (explode("\r\n", preg_replace('/\r\n(?=[ \t])/', '', $tete) ?? '') as $ligne) {
            [$nom, $valeur] = array_pad(explode(':', $ligne, 2), 2, '');
            $entetes[strtolower(trim($nom))][] = trim($valeur);
            $lisible = iconv_mime_decode($ligne, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');
            if ($lisible === false || ! $this->texte($lisible, false)) {
                return false;
            }
        }
        if (count($entetes['content-type'] ?? []) > 1 || count($entetes['content-transfer-encoding'] ?? []) > 1) {
            return false;
        }
        $contentType = $entetes['content-type'][0] ?? 'text/plain';
        $type = strtolower(trim(explode(';', $contentType)[0]));
        if (str_starts_with($type, 'multipart/')) {
            if ($profondeur >= self::PROFONDEUR_MAX || preg_match_all('/boundary\s*=\s*(?:"([^"]+)"|([^\s;"]+))/i', $contentType, $m, PREG_SET_ORDER) !== 1) {
                return false;
            }
            $frontiere = preg_quote(($m[0][2] ?? '') !== '' ? $m[0][2] : $m[0][1], '/');
            $morceaux = preg_split('/(?:^|\r\n)--'.$frontiere.'(?:--)?[ \t]*(?=\r\n|$)/D', $corps) ?: [];
            foreach ($morceaux as $i => $morceau) {
                $ok = $i === 0 ? $this->texte($morceau, true) : $this->liensAutorises((string) preg_replace('/^\r\n/', '', $morceau), $profondeur + 1);
                if (! $ok) {
                    return false;
                }
            }

            return count($morceaux) > 1;
        }
        if (str_starts_with($type, 'image/') && $type !== 'image/svg+xml') {
            return true;
        }
        $jeu = preg_match('/charset\s*=\s*"?([^\s;"]*)/i', $contentType, $m) === 1 ? strtolower($m[1]) : '';
        if (! str_starts_with($type, 'text/') || ! in_array($jeu, self::JEUX, true)) {
            return false;
        }
        $clair = match (strtolower($entetes['content-transfer-encoding'][0] ?? '')) {
            '', '7bit', '8bit', 'binary' => $corps,
            'quoted-printable' => quoted_printable_decode($corps),
            'base64' => (string) base64_decode($corps),
            default => null,
        };

        return $clair !== null && ! str_contains($clair, "\0") && $this->texte($clair, $type !== 'text/plain');
    }

    /** Les navigateurs lisent « &#58 » même sans point-virgule. */
    private static function decoder(string $t): string
    {
        return html_entity_decode(preg_replace('/&#(x[0-9a-f]+|\d+);?/i', '&#$1;', $t) ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private function texte(string $brut, bool $html): bool
    {
        $t = self::decoder($brut);
        if ($html) {
            // Attributs découpés AVANT le décodage : un « &quot; » fait partie de l'adresse, il ne la termine pas.
            preg_match_all('/(?<![\w-])(?:href|src|srcset|action|formaction|background|poster|data)\s*=\s*(?|"([^"]*)"|\'([^\']*)\'|([^\s>]+))/i', $brut, $a);
            preg_match_all('/(?:url\s*[(=]\s*|@import\s+)(?|"([^"]*)"|\'([^\']*)\'|([^\s"\'();>]+))/i', $t, $c);
            foreach ($c[1] as $css) {
                if (str_contains($css, '\\')) {
                    return false; // échappement CSS : adresse illisible
                }
            }
            foreach ([...array_map(self::decoder(...), $a[1]), ...$c[1]] as $valeur) {
                if (! $this->cible(preg_replace('/[\x00-\x20]+/', '', $valeur) ?? '')) {
                    return false;
                }
            }
        }
        preg_match_all('#(?:https?|ftp):[/\\\\]*([^\s"\'<>()\[\]/\\\\?\#]*)#i', $t, $u);
        preg_match_all('#(?<![a-z0-9.@/-])www\.[^\s"\'<>()\[\]/\\\\?\#:,;!]+#i', $t, $w);
        foreach ([...$u[1], ...$w[0]] as $autorite) {
            if (! $this->hote($autorite)) {
                return false;
            }
        }

        return true;
    }

    /** Valeur d'un attribut ou d'un url() : relative, ancre, pièce intégrée, ou destination de la liste. */
    private function cible(string $v): bool
    {
        $v = str_replace('\\', '/', $v);
        if (str_starts_with($v, '//')) {
            return $this->hote(explode('/', explode('?', ltrim($v, '/'))[0])[0]);
        }
        if (preg_match('/^([a-z][a-z0-9+.-]*):(.*)$/is', $v, $m) !== 1) {
            return true;
        }

        return match (strtolower($m[1])) {
            'http', 'https' => $this->hote(preg_split('#[/?\#]#', ltrim($m[2], '/'))[0] ?? ''),
            'cid', 'tel' => true,
            'data' => preg_match('#^image/(png|jpe?g|gif);base64,#i', $m[2]) === 1,
            'mailto' => preg_match_all('/@([^@?&,>\s]+)/', rawurldecode($m[2]), $d) > 0
                && array_filter($d[1], fn (string $h): bool => ! $this->hote($h) && ! $this->domaineAutorise(strtolower($h))) === [],
            default => false,
        };
    }

    private function hote(string $autorite): bool
    {
        $p = strrpos($autorite, '@');
        $h = $p === false ? $autorite : substr($autorite, $p + 1);
        $h = strtolower(rtrim(preg_replace('/:\d*$/', '', rtrim($h, '.,;:!')) ?? '', '.'));

        return in_array($h, $this->limites['hotes_liens'], true) && ! $this->interdit($h);
    }

    private function interdit(string $hote): bool
    {
        foreach ($this->limites['domaines_interdits'] as $d) {
            if ($hote === $d || str_ends_with($hote, '.'.$d)) {
                return true;
            }
        }

        return false;
    }
}
