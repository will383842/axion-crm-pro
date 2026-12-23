<?php

declare(strict_types=1);

namespace Passerelle\Abus;

use Masterminds\HTML5;

/**
 * Contrôle du contenu (ENV-L1B) : domaine expéditeur et liens. UNE seule forme est admise, celle que produit
 * `ComposeurMessage` : `multipart/alternative`, `text/plain` puis `text/html`, UTF-8 déclaré, quoted-printable.
 * Aucune pièce jointe, aucun CSS. Le HTML est borné puis lu par un analyseur HTML5 ; tout le reste est refusé.
 */
final class ControleAbus
{
    /** Bornes de temps : l'analyse est plus que linéaire. Cumulées sur le HTML d'un message, commentaires compris. */
    private const OCTETS_MAX = 200_000;

    private const BALISES_MAX = 5_000;

    private const ATTRIBUTS_MAX = 2_000;

    private const PROFONDEUR_MAX = 100;

    private const COMMENTAIRES_IMBRIQUES_MAX = 6;

    private const VIDES = ['area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'source', 'track', 'wbr'];

    /** Attributs qui portent UNE adresse ; `srcset`, `imagesrcset` et `ping` en portent plusieurs. */
    private const ADRESSES = ['href', 'src', 'action', 'formaction', 'background', 'poster', 'data', 'xlink:href', 'lowsrc', 'dynsrc', 'codebase', 'manifest', 'longdesc', 'icon'];

    /** Éléments que les lecteurs de courriel et l'analyseur ne lisent pas forcément pareil : refusés d'office. */
    private const AMBIGU = '/<\\?|<!\\[CDATA\\[|<(?:style|script|svg|math|noscript|template|plaintext|xmp|noembed|noframes|iframe)(?![a-z0-9-])/i';

    /** Les seules formes de « < » admises : tous les analyseurs les lisent pareil. */
    private const BALISE = '~\G<([a-z][a-z0-9:-]*+)(?:(?:[\s/]++|(?<=["\']))[^\s"\'<>/=`]++(?:\s*+=\s*+(?:"[^"]*+"|\'[^\']*+\'|[^\s"\'<>`]++))?+)*+[\s/]*+>~i';

    private const AUTRES_FORMES = '~\G(?:</[a-z][a-z0-9:-]*+\s*+>|<!\[(?:if[^<>"\'\[\]]*+|endif)\]>|<!doctype(?:[^<>"\']|"[^"<>]*+"|\'[^\'<>]*+\')*+>|<(?![a-z!/?]))~is';

    private int $balises = 0;

    private int $attributs = 0;

    /** @param array{domaines_from:list<string>,hotes_liens:list<string>,domaines_interdits:list<string>,domaines_suspendus:list<string>} $limites */
    public function __construct(private readonly array $limites) {}

    /** `$domaine` = domaine du From (le Validateur a déjà imposé From et Return-Path alignés). */
    public function domaineAutorise(string $domaine): bool
    {
        return in_array($domaine, $this->limites['domaines_from'], true)
            && ! in_array($domaine, $this->limites['domaines_suspendus'], true)
            && ! $this->interdit($domaine);
    }

    public function liensAutorises(string $message): bool
    {
        $this->balises = $this->attributs = 0;
        // ESC change de jeu de caractères chez certains lecteurs ; un CR ou un LF nu, de découpage.
        if (strpbrk($message, "\x1b\0") !== false || preg_match('/\r(?!\n)|(?<!\r)\n/', $message) !== 0) {
            return false;
        }
        [$tete, $corps] = array_pad(explode("\r\n\r\n", $message, 2), 2, '');
        $mime = [];
        foreach (explode("\r\n", preg_replace('/\r\n(?=[ \t])/', '', $tete) ?? '') as $ligne) {
            if (preg_match('/^([A-Za-z0-9-]++):(.*)$/D', $ligne, $m) !== 1) {
                return false;
            }
            if (str_starts_with(strtolower($m[1]), 'content-')) {
                $mime[] = [strtolower($m[1]), trim($m[2])];
            }
            $lisible = iconv_mime_decode($ligne, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');
            if ($lisible === false || ! $this->texte($lisible, false, false)) {
                return false;
            }
        }
        if (count($mime) !== 1 || $mime[0][0] !== 'content-type'
            || preg_match('~^multipart/alternative; boundary="([A-Za-z0-9=_.-]{1,70})"$~D', $mime[0][1], $m) !== 1) {
            return false;
        }
        $debut = "--{$m[1]}\r\n";
        $fin = "\r\n--{$m[1]}--\r\n";
        if (! str_starts_with($corps, $debut) || ! str_ends_with($corps, $fin)) {
            return false;
        }
        $parties = explode("\r\n".$debut, substr($corps, strlen($debut), -strlen($fin)));
        if (count($parties) !== 2) {
            return false;
        }
        foreach (['plain', 'html'] as $i => $type) {
            $entete = "Content-Type: text/{$type}; charset=UTF-8\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\n";
            $code = substr($parties[$i], strlen($entete));
            // Aucun délimiteur dans une partie (même suivi de blancs) ; quoted-printable strict.
            if (! str_starts_with($parties[$i], $entete) || str_contains("\r\n".$code, "\r\n--{$m[1]}")
                || preg_match('~\A(?:[\x21-\x3c\x3e-\x7e]++|[ \t]++(?!\r\n|\z)|=[0-9A-F]{2}|=\r\n|\r\n)*+\z~', $code) !== 1) {
                return false;
            }
            $clair = quoted_printable_decode($code);
            if (strpbrk($clair, "\x1b\0") !== false || preg_match('//u', $clair) !== 1 || ! $this->texte($clair, $type === 'html')) {
                return false;
            }
        }

        return true;
    }

    /**
     * Les navigateurs lisent « &#58 » même sans point-virgule. Le retour chariot codé, qu'`html_entity_decode` laisse
     * tel quel, devient une tabulation : dans une adresse, le navigateur retire les deux.
     */
    private static function normaliser(string $t): string
    {
        $t = preg_replace('/&#(?:0*13(?![0-9])|x0*d(?![0-9a-f]));?/i', '&#9;', $t) ?? '';

        return preg_replace('/&#(x[0-9a-f]+|\d+);?/i', '&#$1;', $t) ?? '';
    }

    /**
     * Texte courant seulement, jamais un attribut : l'hôte s'arrête à la première espace Unicode (l'insécable française),
     * puis perd sa ponctuation typographique FINALE. Avec une arobase, rien n'est retiré : l'hôte réel serait après elle.
     */
    private static function sansPonctuation(string $autorite): string
    {
        if (str_contains($autorite, '@')) {
            return $autorite;
        }

        return preg_replace(['/\p{Z}.*$/su', '/[»«›‹”“„’‘‚…‐‑‒–—―*.,;:!]+$/Du'], '', $autorite) ?? $autorite;
    }

    private function texte(string $brut, bool $html, bool $corps = true): bool
    {
        if ($html && ! $this->html($brut, 0)) {
            return false;
        }
        $t = html_entity_decode(self::normaliser($brut), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        // Dans le corps, « https: » suivi d'un blanc puis d'autre chose que « / » est un mot, pas un lien. Pas dans un en-tête :
        // un lecteur peut y retirer les blancs entre « < » et « > ».
        $mot = $corps ? '(?!(?:[ \t\r\n]|\xC2\xA0|\xE2\x80\xAF)++(?![/\\\\]))' : '';
        preg_match_all('#(?:https?|ftp):'.$mot.'[/\\\\]*([^\s"\'<>()\[\]/\\\\?\#]*)#i', $t, $u);
        preg_match_all('#(?<![a-z0-9.@/-])www\.[^\s"\'<>()\[\]/\\\\?\#:,;!]+#i', $t, $w);
        foreach ([...$u[1], ...$w[0]] as $autorite) {
            if (! $this->hote(self::sansPonctuation($autorite))) {
                return false;
            }
        }

        return true;
    }

    /**
     * Liens lus par un analyseur HTML5, jamais par motif. Les commentaires (conditionnels d'Outlook) et le texte de
     * `title`, `textarea` sont relus comme du HTML. Toute erreur d'analyse = refus.
     */
    private function html(string $brut, int $profondeur): bool
    {
        if ($profondeur >= self::COMMENTAIRES_IMBRIQUES_MAX || strlen($brut) > self::OCTETS_MAX
            || preg_match('//u', $brut) !== 1 || preg_match(self::AMBIGU, $brut) !== 0) {
            return false;
        }
        if (! str_contains($brut, '<')) {
            return true;
        }
        if (! $this->bienForme($brut)) {
            return false;
        }
        try {
            $document = (new HTML5(['disable_html_ns' => true]))->loadHTML(self::normaliser($brut));
            $noeuds = (new \DOMXPath($document))->query('//*|//comment()');
            if ($noeuds === false) {
                return false;
            }
            foreach ($noeuds as $noeud) {
                if ($noeud instanceof \DOMElement) {
                    if (! $this->element($noeud, $profondeur)) {
                        return false;
                    }
                } elseif ($noeud instanceof \DOMComment && ! $this->html((string) preg_replace('#^<[!/]+|<!(?:\\[endif\\])?$#i', '', $noeud->data), $profondeur + 1)) {
                    // L'analyseur garde parfois les délimiteurs (« <![endif] ») : retirés avant relecture.
                    return false;
                }
            }
        } catch (\Throwable) {
            return false;
        }

        return true;
    }

    /**
     * Un balisage bancal (« <a</p <a href=…> ») n'est pas lu pareil par l'analyseur et par un navigateur : refusé.
     * Dans `title` et `textarea`, seul « < » admis : la balise fermante. Les bornes sont comptées ici, AVANT l'analyse.
     */
    private function bienForme(string $html): bool
    {
        $pile = [];
        for ($i = strpos($html, '<'); $i !== false; $i = strpos($html, '<', $i)) {
            if (++$this->balises > self::BALISES_MAX) {
                return false;
            }
            if (substr_compare($html, '<!--', $i, 4) === 0) {
                // Sans motif : un grand commentaire dépasserait les limites de PCRE.
                $fin = strpos($html, '-->', $i + 4);
                if ($fin === false || preg_match('/^-?>|--!>|<!--(?!>)/', substr($html, $i + 4, $fin - $i - 4)) !== 0) {
                    return false;
                }
                $i = $fin + 3;
            } elseif (preg_match(self::BALISE, $html, $m, 0, $i) === 1) {
                $i += strlen($m[0]);
                $nom = strtolower($m[1]);
                $this->attributs += (int) preg_match_all('~[^\s"\'<>/=`]++(?:\s*+=\s*+(?:"[^"]*+"|\'[^\']*+\'|[^\s"\'<>`]++))?+~', substr($m[0], strlen($nom) + 1, -1));
                if (! in_array($nom, self::VIDES, true)) {
                    $pile[] = $nom;
                }
                if ($this->attributs > self::ATTRIBUTS_MAX || count($pile) > self::PROFONDEUR_MAX) {
                    return false;
                }
                if (in_array($nom, ['title', 'textarea'], true)) {
                    $fin = strpos($html, '<', $i);
                    if ($fin === false || preg_match('~\G</'.$nom.'\s*+>~i', $html, $f, 0, $fin) !== 1) {
                        return false;
                    }
                    $i = $fin;
                }
            } elseif (preg_match(self::AUTRES_FORMES, $html, $m, 0, $i) === 1) {
                // Une fermeture sans ouverture ne dépile rien : la profondeur reste comptée.
                if (str_starts_with($m[0], '</')) {
                    $ouvertes = array_keys($pile, strtolower(rtrim(substr($m[0], 2, -1))), true);
                    if ($ouvertes !== []) {
                        $pile = array_slice($pile, 0, end($ouvertes));
                    }
                }
                $i += strlen($m[0]);
            } else {
                return false;
            }
        }

        return true;
    }

    private function element(\DOMElement $element, int $profondeur): bool
    {
        $nom = strtolower($element->nodeName);
        if ($nom === 'meta') {
            // La seule balise meta produite : toute autre (autre jeu, http-equiv, refresh) est refusée.
            return $element->attributes->length === 1 && strtolower($element->getAttribute('charset')) === 'utf-8';
        }
        if (in_array($nom, ['title', 'textarea'], true) && ! $this->html($element->textContent, $profondeur + 1)) {
            return false;
        }
        foreach ($element->attributes as $attribut) {
            $cle = strtolower($attribut->nodeName);
            $valeur = (string) $attribut->nodeValue;
            $ok = match (true) {
                in_array($cle, self::ADRESSES, true) => $this->adresse($valeur),
                $cle === 'srcset', $cle === 'imagesrcset' => $this->srcset($valeur),
                $cle === 'ping' => $this->toutes(preg_split('/[\t\n\f\r ]+/', $valeur, -1, PREG_SPLIT_NO_EMPTY) ?: []),
                $cle === 'style' => false,
                default => true,
            };
            if (! $ok) {
                return false;
            }
        }

        return true;
    }

    /** Chaque adresse d'un `srcset`, découpé comme le fait le navigateur (une virgule peut appartenir à l'adresse). */
    private function srcset(string $v): bool
    {
        while (($v = ltrim($v, "\t\n\f\r ,")) !== '') {
            $longueur = strcspn($v, "\t\n\f\r ");
            $adresse = substr($v, 0, $longueur);
            $v = substr($v, $longueur);
            if (str_ends_with($adresse, ',')) {
                $adresse = rtrim($adresse, ',');
            } else {
                preg_match('/^(?:\([^)]*\)|[^,(])*/', $v, $m);
                $v = substr($v, strlen($m[0] ?? ''));
                if ($v !== '' && $v[0] !== ',') {
                    return false; // parenthèse jamais fermée
                }
            }
            if (! $this->adresse($adresse)) {
                return false;
            }
        }

        return true;
    }

    /** @param list<string> $adresses */
    private function toutes(array $adresses): bool
    {
        foreach ($adresses as $adresse) {
            if (! $this->adresse($adresse)) {
                return false;
            }
        }

        return true;
    }

    /** Une référence « &# » restée après décodage rend la valeur illisible : refus. */
    private function adresse(string $valeur): bool
    {
        return ! str_contains($valeur, '&#') && $this->cible(preg_replace('/[\x00-\x20]+/', '', $valeur) ?? '');
    }

    /** Valeur d'un attribut : relative, ancre, pièce intégrée, ou destination de la liste. */
    private function cible(string $v): bool
    {
        $v = str_replace('\\', '/', $v);
        if (str_starts_with($v, '//')) {
            $v = 'https:'.$v; // même découpage que la branche http(s) : « / », « ? » et « # »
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
