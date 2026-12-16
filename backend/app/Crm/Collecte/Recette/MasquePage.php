<?php

namespace App\Crm\Collecte\Recette;

/**
 * V1-43c — page RÉDUITE et MASQUÉE avant de l'envoyer à Claude.
 *
 * Seule la structure part : balises, `class`, `id`, `itemprop`, `itemtype`, `itemscope`, `rel`, chemins des liens.
 * Sont retirés : scripts (sauf JSON-LD, masqué), styles, commentaires, iframes, images, attributs d'événement,
 * `style`, `data-*`, paramètres des liens. Tout téléphone devient `[TEL]` et toute adresse e-mail `[EMAIL]`
 * (texte, `tel:`, `mailto:`, JSON-LD, adresses protégées, « x [at] y [dot] z »). `propre()` vérifie le résultat :
 * l'appelant refuse d'envoyer un texte qui ne l'est pas.
 */
final class MasquePage
{
    public const TAILLE_MAX = 12_000;

    private const ATTRIBUTS = ['class', 'id', 'itemprop', 'itemtype', 'itemscope', 'rel', 'href'];

    private const RETIRES = ['script', 'style', 'noscript', 'iframe', 'svg', 'img', 'picture', 'video', 'audio', 'canvas', 'object', 'embed', 'form', 'input', 'select', 'textarea', 'link', 'meta', 'head'];

    private const EMAIL = '/[^\s@<>"\'()\[\]{}\\\\,;:]+(?:\s*[\[\(\{<]\s*(?:at|arobase|@)\s*[\]\)\}>]\s*|\s+(?:at|arobase)\s+|@)[^\s@<>"\'()\[\]{}\\\\,;]+(?:(?:\s*[\[\(\{<]\s*(?:dot|point|\.)\s*[\]\)\}>]\s*|\s+(?:dot|point)\s+|\.)[a-z0-9-]+)+/iu';

    private const TEL = '/(?:\+|00)?\d(?:[\s.\-\/()]*\d){6,}/u';

    public static function reduire(string $html): string
    {
        return self::analyser($html)['page'];
    }

    /**
     * Comme `reduire`, mais dit POURQUOI la page est vide : `incomplet` = un contact réparti sur plusieurs balises
     * (ou une coupe) subsiste : rien ne doit partir.
     *
     * @return array{page: string, incomplet: bool}
     */
    public static function analyser(string $html): array
    {
        if (trim($html) === '') {
            return ['page' => '', 'incomplet' => false];
        }
        $dom = new \DOMDocument;
        $avant = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8">' . substr($html, 0, 2_000_000), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($avant);
        $xp = new \DOMXPath($dom);

        $ld = [];
        foreach ($xp->query('//script[@type="application/ld+json"]') ?: [] as $script) {
            $donnees = json_decode(substr((string) $script->nodeValue, 0, 100_000), true, 32);
            $donnees === null || $ld[] = (string) json_encode(self::masquerValeurs($donnees), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        foreach ($xp->query('//comment()') ?: [] as $c) {
            $c instanceof \DOMComment && $c->parentNode?->removeChild($c);
        }
        foreach (self::RETIRES as $balise) {
            foreach (iterator_to_array($dom->getElementsByTagName($balise)) as $n) {
                $n->parentNode?->removeChild($n);
            }
        }
        foreach ($xp->query('//*') ?: [] as $e) {
            if (! $e instanceof \DOMElement) {
                continue;
            }
            foreach (iterator_to_array($e->attributes) as $a) {
                $nom = strtolower($a->nodeName);
                if (! in_array($nom, self::ATTRIBUTS, true)) {
                    $e->removeAttribute($a->nodeName);
                } elseif ($nom === 'href') {
                    $e->setAttribute('href', self::lien($a->nodeValue ?? ''));
                } else {
                    $e->setAttribute($a->nodeName, self::masquerTexte((string) $a->nodeValue));
                }
            }
        }
        foreach ($xp->query('//text()') ?: [] as $t) {
            $t->nodeValue = htmlspecialchars(self::masquerTexte(trim((string) preg_replace('/\s+/u', ' ', (string) $t->nodeValue))), ENT_NOQUOTES);
        }
        $corps = $dom->getElementsByTagName('body')->item(0);
        $sortie = '';
        foreach ($corps === null ? [] : $corps->childNodes as $n) {
            $sortie .= $dom->saveHTML($n);
        }
        $sortie = self::masquerTexte((string) preg_replace('/>\s+</', '><', $sortie));
        $sortie = implode('', array_map(static fn (string $j): string => '<script type="application/ld+json">' . $j . '</script>', $ld)) . $sortie;

        $sortie = mb_strcut($sortie, 0, self::TAILLE_MAX, 'UTF-8');
        $propre = self::propre($sortie);

        return ['page' => $propre ? $sortie : '', 'incomplet' => ! $propre && trim(strip_tags($sortie)) !== ''];
    }

    /**
     * Vrai si le texte ne contient ni adresse e-mail ni numéro de téléphone (ni « @ »), tel quel ET sans balises :
     * mots recollés (`<span>a</span>@<span>b.fr</span>`) et séparés (`06 12 34</span> <span>56 78`).
     */
    public static function propre(string $texte): bool
    {
        if (! self::propreTel($texte)) {
            return false;
        }
        $sansScripts = (string) preg_replace('#<script\b.*?</script>#is', '', $texte);
        foreach (['', ' '] as $liant) {
            $vue = html_entity_decode((string) preg_replace('/<[^>]*>/', $liant, $sansScripts), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $vue = (string) preg_replace('/\x{00A0}/u', ' ', $vue);
            if (! self::propreTel($vue) || preg_match('/\w\s*\[AT\]\s*\w/iu', $vue) === 1) {
                return false;
            }
        }

        return true;
    }

    private static function propreTel(string $texte): bool
    {
        // Les mots-clés JSON-LD (`@type`, `@context`, `@graph`, `@id`) sont la seule arobase permise.
        $sansMots = (string) preg_replace('/"@(?:type|context|graph|id)"/', '""', $texte);

        return ! str_contains($sansMots, '@') && preg_match(self::EMAIL, $texte) !== 1 && preg_match(self::TEL, $texte) !== 1;
    }

    /** Les valeurs du JSON-LD sont masquées, jamais ses clés (`@type`, `telephone`…). */
    private static function masquerValeurs(mixed $v): mixed
    {
        if (is_array($v)) {
            return array_map(static fn (mixed $x): mixed => self::masquerValeurs($x), $v);
        }

        return is_string($v) ? self::masquerTexte($v) : (is_int($v) || is_float($v) || is_bool($v) ? $v : null);
    }

    private static function masquerTexte(string $t): string
    {
        $t = (string) preg_replace(self::EMAIL, '[EMAIL]', $t);
        $t = (string) preg_replace(self::TEL, '[TEL]', $t);

        return str_replace('@', '[AT]', $t);
    }

    /** Chemin seul (sans paramètres) ; `tel:` et `mailto:` deviennent des marques. */
    private static function lien(string $href): string
    {
        $h = trim($href);
        if (preg_match('/^\s*tel:/i', $h) === 1) {
            return 'tel:';
        }
        if (preg_match('/^\s*mailto:/i', $h) === 1 || stripos($h, 'email-protection') !== false) {
            return 'mailto:';
        }
        if (preg_match('/^\s*(?:javascript|data):/i', $h) === 1) {
            return '#';
        }

        return self::masquerTexte((string) preg_replace('/[?#].*$/s', '', $h));
    }
}
