<?php

namespace App\Crm\Collecte\Moteur;

use App\Crm\Collecte\Recette\RegexSure;
use Closure;
use Symfony\Component\CssSelector\CssSelectorConverter;

/**
 * V1-38 — applique `fiche.champs` d'une recette `recette.v2` à une page (ou à un élément d'API JSON).
 * Par champ, les extracteurs sont essayés DANS L'ORDRE ; le premier qui rend une valeur non vide gagne.
 * jsonld, microdata, css, attr, regex (RegexSure, texte par texte), api_json ; décodeurs at_texte, entites,
 * inverse, cfemail. Les espaces sont normalisés : une page statique et la même page rendue par un navigateur
 * (tbody ajouté, attributs réordonnés, retours à la ligne) donnent le même résultat.
 */
final class Extraction
{
    private const NOEUDS_MAX = 2000;

    private const VALEUR_MAX = 500;

    /** Temps de regex par page, en nanosecondes : borne le TOTAL (nœuds × regex × champs). */
    private const BUDGET_PAGE_NS = 2_000_000_000;

    private ?\DOMXPath $xp = null;

    /** @var list<array<array-key, mixed>>|null */
    private ?array $jsonld = null;

    private int $fin = PHP_INT_MAX;

    /** @var Closure(): int */
    private Closure $horloge;

    /**
     * @param  array<array-key, mixed>|null  $element  élément d'API JSON (mode api_json)
     * @param  (Closure(): int)|null  $horloge  nanosecondes (remplaçable en test)
     */
    public function __construct(private readonly string $html, private readonly ?array $element = null, ?Closure $horloge = null)
    {
        $this->horloge = $horloge ?? static fn (): int => hrtime(true);
    }

    /**
     * @param  array<string, mixed>  $champs  `fiche.champs` d'une recette validée
     * @return array<string, string> champ → valeur (absent si rien trouvé)
     */
    public function extraire(array $champs): array
    {
        $sortie = [];
        $this->fin = ($this->horloge)() + self::BUDGET_PAGE_NS;
        foreach ($champs as $nom => $extracteurs) {
            foreach (is_array($extracteurs) ? $extracteurs : [] as $e) {
                $v = is_array($e) ? $this->un($e) : null;
                if ($v !== null && $v !== '') {
                    $sortie[(string) $nom] = $v;
                    break;
                }
            }
        }

        return $sortie;
    }

    /** @param array<array-key, mixed> $e */
    private function un(array $e): ?string
    {
        $type = (string) array_key_first(array_diff_key($e, ['decodeur' => 1]));
        $arg = (string) (is_string($e[$type] ?? null) ? $e[$type] : '');
        $brut = match ($type) {
            'api_json' => self::scalaire(self::chemin($this->element, $arg)),
            'jsonld' => $this->jsonld($arg),
            'microdata' => $this->microdata($arg),
            'css' => $this->css($arg, null),
            'attr' => preg_match('/^(.+)@([a-z-]{1,30})$/D', $arg, $m) ? $this->css($m[1], $m[2]) : null,
            'regex' => $this->regex($arg),
            default => null,
        };
        if ($brut === null) {
            return null;
        }
        $v = self::decoder($brut, is_string($e['decodeur'] ?? null) ? $e['decodeur'] : null);

        return mb_substr(trim((string) preg_replace('/\s+/u', ' ', $v)), 0, self::VALEUR_MAX);
    }

    public static function decoder(string $v, ?string $decodeur): string
    {
        return match ($decodeur) {
            'entites' => html_entity_decode($v, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            'inverse' => implode('', array_reverse(mb_str_split($v))),
            'cfemail' => self::cfemail($v),
            'at_texte' => (string) preg_replace(
                ['/\s*[\[\(\{<]\s*(?:at|arobase|@)\s*[\]\)\}>]\s*/iu', '/\s+(?:at|arobase)\s+/iu', '/\s*[\[\(\{<]\s*(?:dot|point|\.)\s*[\]\)\}>]\s*/iu', '/\s+(?:dot|point)\s+/iu'],
                ['@', '@', '.', '.'],
                $v,
            ),
            default => $v,
        };
    }

    /** Adresse protégée par l'hébergeur : octet 0 = clé, chaque octet suivant XOR clé (`data-cfemail` ou `#…`). */
    private static function cfemail(string $v): string
    {
        $hex = strtolower((string) preg_replace('~^.*#~', '', trim($v)));
        if (preg_match('/^(?:[0-9a-f]{2}){2,200}$/D', $hex) !== 1) {
            return '';
        }
        $cle = hexdec(substr($hex, 0, 2));
        $sortie = '';
        for ($i = 2; $i < strlen($hex); $i += 2) {
            $sortie .= chr(hexdec(substr($hex, $i, 2)) ^ $cle);
        }

        return mb_check_encoding($sortie, 'UTF-8') ? $sortie : '';
    }

    /** Valeur au chemin `a.b.0.c` ; dans une liste, un segment non numérique lit le premier élément. */
    public static function chemin(mixed $noeud, string $chemin): mixed
    {
        foreach ($chemin === '' ? [] : explode('.', $chemin) as $seg) {
            if (is_array($noeud) && array_is_list($noeud) && ! ctype_digit($seg)) {
                $noeud = $noeud[0] ?? null;
            }
            if (! is_array($noeud) || ! array_key_exists(ctype_digit($seg) && array_is_list($noeud) ? (int) $seg : $seg, $noeud)) {
                return null;
            }
            $noeud = $noeud[ctype_digit($seg) && array_is_list($noeud) ? (int) $seg : $seg];
        }

        return $noeud;
    }

    private static function scalaire(mixed $v): ?string
    {
        return is_string($v) || is_int($v) || is_float($v) ? (string) $v : null;
    }

    private function jsonld(string $chemin): ?string
    {
        if ($this->jsonld === null) {
            $this->jsonld = [];
            foreach ($this->xpath()?->query('//script[@type="application/ld+json"]') ?: [] as $script) {
                $donnees = json_decode(substr((string) $script->nodeValue, 0, 200_000), true, 32);
                foreach (is_array($donnees) ? (array_is_list($donnees) ? $donnees : [$donnees]) : [] as $objet) {
                    foreach (is_array($objet) && is_array($objet['@graph'] ?? null) ? $objet['@graph'] : [$objet] as $o) {
                        is_array($o) && $this->jsonld[] = $o;
                    }
                }
            }
        }
        foreach ($this->jsonld as $objet) {
            $v = self::scalaire(self::chemin($objet, $chemin));
            if ($v !== null && trim($v) !== '') {
                return $v;
            }
        }

        return null;
    }

    private function microdata(string $chemin): ?string
    {
        $xp = $this->xpath();
        $noeud = null;
        foreach (explode('.', $chemin) as $i => $prop) {
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_-]{0,60}$/D', $prop) !== 1) {
                return null;
            }
            $q = ($i === 0 ? '//' : './/') . '*[contains(concat(" ", normalize-space(@itemprop), " "), " ' . $prop . ' ")]';
            $trouve = $xp?->query($q, $noeud);
            $noeud = $trouve !== false && $trouve !== null ? $trouve->item(0) : null;
            if (! $noeud instanceof \DOMElement) {
                return null;
            }
        }
        foreach (['content', 'datetime', 'href', 'src'] as $attr) {
            if ($noeud->hasAttribute($attr)) {
                return $noeud->getAttribute($attr);
            }
        }

        return $noeud->textContent;
    }

    private function css(string $selecteur, ?string $attr): ?string
    {
        try {
            $trouve = $this->xpath()?->query((new CssSelectorConverter)->toXPath($selecteur));
        } catch (\Throwable) {
            return null;
        }
        $n = $trouve !== false && $trouve !== null ? $trouve->item(0) : null;
        if (! $n instanceof \DOMElement) {
            return null;
        }

        return $attr === null ? $n->textContent : ($n->hasAttribute($attr) ? $n->getAttribute($attr) : null);
    }

    /** La regex s'applique texte par texte (et aux liens mailto:/tel:), jamais à la page entière. */
    private function regex(string $motif): ?string
    {
        $candidats = $this->xpath()?->query('//text()[not(ancestor::script) and not(ancestor::style)] | //a/@href[starts-with(., "mailto:") or starts-with(., "tel:")]');
        $n = 0;
        foreach ($candidats ?: [] as $c) {
            $texte = trim((string) $c->nodeValue);
            if ($texte === '' || ++$n > self::NOEUDS_MAX) {
                continue;
            }
            if (($this->horloge)() > $this->fin) {
                return null; // budget de la page épuisé
            }
            $v = RegexSure::executer($motif, mb_strcut($texte, 0, RegexSure::TEXTE_MAX, 'UTF-8'))['valeur'];
            if ($v !== null && $v !== '') {
                return $v;
            }
        }
        if ($this->element !== null && ($this->horloge)() <= $this->fin) {
            return RegexSure::executer($motif, mb_strcut((string) json_encode($this->element, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 0, RegexSure::TEXTE_MAX, 'UTF-8'))['valeur'];
        }

        return null;
    }

    private function xpath(): ?\DOMXPath
    {
        if ($this->xp === null && $this->html !== '') {
            $html = mb_check_encoding($this->html, 'UTF-8') ? $this->html : (string) mb_convert_encoding($this->html, 'UTF-8', 'Windows-1252');
            $dom = new \DOMDocument;
            $avant = libxml_use_internal_errors(true);
            $dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_COMPACT);
            libxml_clear_errors();
            libxml_use_internal_errors($avant);
            $this->xp = new \DOMXPath($dom);
        }

        return $this->xp;
    }
}
