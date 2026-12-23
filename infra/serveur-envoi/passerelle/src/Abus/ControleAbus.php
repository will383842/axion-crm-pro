<?php

declare(strict_types=1);

namespace Passerelle\Abus;

use Masterminds\HTML5;

/**
 * Contrôle du contenu (ENV-L1B) : domaine expéditeur et liens. Le message est DÉCODÉ (MIME imbriqué, quoted-printable,
 * base64) et le HTML lu par un analyseur HTML5 ;
 * tout ce qui ne peut pas être lu avec certitude est refusé.
 */
final class ControleAbus
{
    private const PROFONDEUR_MAX = 6;

    private const JEUX = ['', 'utf-8', 'us-ascii', 'iso-8859-1', 'iso-8859-15', 'windows-1252'];

    /** Attributs qui portent UNE adresse ; `srcset`, `imagesrcset` et `ping` en portent plusieurs. */
    private const ADRESSES = ['href', 'src', 'action', 'formaction', 'background', 'poster', 'data', 'xlink:href', 'lowsrc', 'dynsrc', 'codebase', 'manifest', 'longdesc', 'icon'];

    /** Éléments que les lecteurs de courriel et l'analyseur ne lisent pas forcément pareil : refusés d'office. */
    private const AMBIGU = '/<\\?|<!\\[CDATA\\[|<(?:script|svg|math|noscript|template|plaintext|xmp|noembed|noframes|iframe)(?![a-z0-9-])/i';

    /** Les seules formes de « < » admises : tous les analyseurs les lisent pareil. */
    private const BALISE = '~\G<([a-z][a-z0-9:-]*+)(?:(?:[\s/]++|(?<=["\']))[^\s"\'<>/=`]++(?:\s*+=\s*+(?:"[^"]*+"|\'[^\']*+\'|[^\s"\'<>`]++))?+)*+[\s/]*+>~i';

    private const AUTRES_FORMES = '~\G(?:</[a-z][a-z0-9:-]*+\s*+>|<!\[(?:if[^<>"\'\[\]]*+|endif)\]>|<!doctype(?:[^<>"\']|"[^"<>]*+"|\'[^\'<>]*+\')*+>|<(?![a-z!/?]))~is';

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
        $params = self::parametres($contentType);
        if ($params === null) {
            return false;
        }
        if (str_starts_with($type, 'multipart/')) {
            $frontiere = $params['boundary'] ?? '';
            if ($profondeur >= self::PROFONDEUR_MAX || $frontiere === '') {
                return false;
            }
            $morceaux = preg_split('/(?:^|\r\n)--'.preg_quote($frontiere, '/').'(?:--)?[ \t]*(?=\r\n|$)/D', $corps) ?: [];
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
        $jeu = strtolower($params['charset'] ?? '');
        if (! str_starts_with($type, 'text/') || ! in_array($jeu, self::JEUX, true)) {
            return false;
        }
        $clair = match (strtolower($entetes['content-transfer-encoding'][0] ?? '')) {
            '', '7bit', '8bit', 'binary' => $corps,
            'quoted-printable' => quoted_printable_decode($corps),
            'base64' => (string) base64_decode($corps),
            default => null,
        };

        if ($clair !== null && ! in_array($jeu, ['', 'utf-8', 'us-ascii'], true)) {
            $converti = @iconv($jeu === 'iso-8859-15' ? 'ISO-8859-15' : 'WINDOWS-1252', 'UTF-8', $clair);
            $clair = $converti === false ? null : $converti;
        }

        return $clair !== null && ! str_contains($clair, "\0") && $this->texte($clair, $type !== 'text/plain');
    }

    /**
     * Paramètres d'un Content-Type, lus en entier. null si un morceau est illisible, si un nom est répété ou si
     * `boundary` ou `charset` porte une variante (`boundary*`, `boundary*0`) : un autre lecteur pourrait la préférer.
     *
     * @return array<string,string>|null
     */
    private static function parametres(string $contentType): ?array
    {
        $reste = (string) strstr($contentType, ';');
        $params = [];
        while (preg_match('/^;[ \t]*([^\s=;"()]+)[ \t]*=[ \t]*(?:"([^"\\\\]*)"|([^\s;"()]*))[ \t]*/', $reste, $m) === 1) {
            $nom = strtolower($m[1]);
            if (isset($params[$nom]) || preg_match('/^(boundary|charset)\*/', $nom) === 1) {
                return null;
            }
            $params[$nom] = ($m[3] ?? '') !== '' ? $m[3] : ($m[2] ?? '');
            $reste = substr($reste, strlen($m[0]));
        }

        return trim($reste, "; \t") === '' ? $params : null;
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

    private function texte(string $brut, bool $html): bool
    {
        $t = html_entity_decode(self::normaliser($brut), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if ($html) {
            if (! $this->html($brut, 0)) {
                return false;
            }
            preg_match_all('/(?:url\s*[(=]\s*|@import\s+)(?|"([^"]*)"|\'([^\']*)\'|([^\s"\'();>]+))/i', $t, $c);
            foreach ($c[1] as $css) {
                if (str_contains($css, '\\') || ! $this->adresse($css)) {
                    return false; // échappement CSS : adresse illisible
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

    /**
     * Liens lus par un analyseur HTML5, jamais par motif. Les commentaires (conditionnels d'Outlook) et le texte de
     * `style`, `title`, `textarea` sont relus comme du HTML. Toute erreur d'analyse = refus.
     */
    private function html(string $brut, int $profondeur): bool
    {
        if ($profondeur >= self::PROFONDEUR_MAX || preg_match('//u', $brut) !== 1 || preg_match(self::AMBIGU, $brut) !== 0) {
            return false;
        }
        if (! str_contains($brut, '<')) {
            return true;
        }
        if (! self::bienForme($brut)) {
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
     * Dans `style`, `title` et `textarea`, seul « < » admis : la balise fermante.
     */
    private static function bienForme(string $html): bool
    {
        for ($i = strpos($html, '<'); $i !== false; $i = strpos($html, '<', $i)) {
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
                if (in_array($nom, ['style', 'title', 'textarea'], true)) {
                    $fin = strpos($html, '<', $i);
                    if ($fin === false || preg_match('~\G</'.$nom.'\s*+>~i', $html, $f, 0, $fin) !== 1) {
                        return false;
                    }
                    $i = $fin;
                }
            } elseif (preg_match(self::AUTRES_FORMES, $html, $m, 0, $i) === 1) {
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
        if (in_array($nom, ['style', 'title', 'textarea'], true)) {
            $texte = $element->textContent;
            if (($nom === 'style' && ! self::cssLisible($texte)) || ! $this->html($texte, $profondeur + 1)) {
                return false;
            }
        }
        $refresh = false;
        $contenu = '';
        foreach ($element->attributes as $attribut) {
            $cle = strtolower($attribut->nodeName);
            $valeur = (string) $attribut->nodeValue;
            $ok = match (true) {
                in_array($cle, self::ADRESSES, true) => $this->adresse($valeur),
                $cle === 'srcset', $cle === 'imagesrcset' => $this->srcset($valeur),
                $cle === 'ping' => $this->toutes(preg_split('/[\t\n\f\r ]+/', $valeur, -1, PREG_SPLIT_NO_EMPTY) ?: []),
                $cle === 'style' => self::cssLisible($valeur),
                default => true,
            };
            if (! $ok) {
                return false;
            }
            $refresh = $refresh || ($cle === 'http-equiv' && strtolower(trim($valeur)) === 'refresh');
            $contenu = $cle === 'content' ? $valeur : $contenu;
        }

        return ! ($nom === 'meta' && $refresh) || $this->rafraichissement($contenu);
    }

    private static function cssLisible(string $css): bool
    {
        return ! str_contains($css, '\\') && ! str_contains($css, '&#') && stripos($css, 'image-set') === false;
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

    /** `content` d'un meta refresh : délai seul, ou délai puis adresse, avec ou sans « url= ». */
    private function rafraichissement(string $v): bool
    {
        if (preg_match('/^\s*[\d.]+(?:\s*$|[\s;,]+(?:url\s*=\s*)?(.*)$)/is', $v, $m) !== 1) {
            return false;
        }
        $adresse = $m[1] ?? '';
        if ($adresse !== '' && ($adresse[0] === '"' || $adresse[0] === "'")) {
            $adresse = explode($adresse[0], substr($adresse, 1))[0];
        }

        return $this->adresse($adresse);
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
