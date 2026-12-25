<?php

namespace App\Envoi\Message;

use App\Envoi\Liens\ControleurLiens;
use App\Envoi\Liens\MotifLien;
use App\Envoi\Liens\RefusContenu;

/**
 * Garde-fou du contenu : renvoie les MOTIFS (lisibles) pour lesquels un message
 * ne doit pas partir. Aucun envoi, aucun effet de bord.
 */
final class ControleurContenu
{
    /**
     * Traqueurs de liens : sous-domaines typiques (préfixe de hôte, finissant par « . ») ou domaines
     * entiers. « open. » et « links. » seuls sont trop larges (open.spotify.com) : retirés ; les
     * pixels d'ouverture sont de toute façon couverts par le refus de toute image.
     *
     * @var list<string>
     */
    private const TRACEURS = [
        'click.', 'clicks.', 'track.', 'tracking.', 'trk.', 'redirect.', 'email-tracking.',
        'mandrillapp.com', 'sendgrid.net', 'list-manage.com', 'mailchi.mp', 'hubspotlinks.com',
        'mailtrack.io', 'mixmax.com', 'yesware.com', 'bit.ly', 'tinyurl.com', 'ct.sendgrid.net',
    ];

    /**
     * @param  list<string>  $contenus  textes à contrôler (sujet, texte, pied, adresses, liens)
     * @param  list<string>  $piecesJointes
     * @param  list<string>  $html  fragments HTML : contrôlés par LISTE BLANCHE stricte, refusés (jamais nettoyés)
     * @return list<string> motifs de refus ; vide = accepté
     */
    public function analyser(array $contenus, array $piecesJointes = [], array $html = []): array
    {
        $brut = implode("\n", [...$contenus, ...$html]);
        // Anti-contournement : entités (même sans « ; »), %xx, caractères invisibles, point idéographique.
        // En cas de doute (regex en échec, Normalizer absent), on BLOQUE : jamais de contrôle aveugle.
        try {
            $tout = self::normaliser($brut);
            $nu = preg_replace('/<[^>]*>/', '', $tout);
            if ($nu === null) {
                throw self::doute();
            }
            $sansBalises = self::normaliser($nu);
        } catch (MessageRefuse $e) {
            return $e->motifs;
        }
        $motifs = [];

        try {
            return $this->controler($tout, $sansBalises, $brut, [...$contenus, ...$html], $piecesJointes, $html, $motifs);
        } catch (MessageRefuse $e) {
            return $e->motifs;
        }
    }

    /**
     * @param  list<string>  $parties  textes et fragments HTML, un par un
     * @param  list<string>  $piecesJointes
     * @param  list<string>  $html
     * @param  list<string>  $motifs
     * @return list<string>
     */
    private function controler(string $tout, string $sansBalises, string $brut, array $parties, array $piecesJointes, array $html, array $motifs): array
    {
        if ($piecesJointes !== [] || self::trouve('/content-disposition\s*:\s*attachment/i', $tout)) {
            $motifs[] = 'Pièce jointe interdite : le message ne doit contenir aucune pièce jointe.';
        }

        if (($nbVariables = preg_match_all('/\{\{(.*?)\}\}/s', $brut, $m)) === false) {
            throw self::doute();
        } elseif ($nbVariables > 0) {
            foreach ($m[1] as $interieur) {
                $morceaux = explode('|', $interieur, 2);
                $nom = trim($morceaux[0]);
                if (! isset($morceaux[1]) || trim($morceaux[1]) === '') {
                    $motifs[] = "Variable « {{{$nom}}} » sans valeur de repli : écrire {{{$nom}|valeur}}.";
                }
            }
        }

        foreach ($parties as $partie) {
            if (($cause = self::viseLeSite($partie)) !== null) {
                $motifs[] = MotifLien::CONTENU_SITE_PRINCIPAL . ' (domaine principal) interdit : utiliser le domaine d\'envoi. Le nom du site, écrit sans lien, est permis.' . $cause;
                break;
            }
        }

        if (self::trouve('/grenoble/iu', $tout) || self::trouve('/grenoble/iu', $sansBalises)) {
            $motifs[] = 'Le mot « Grenoble » est interdit dans le message.';
        }

        foreach ($html as $fragment) {
            foreach (HtmlListeBlanche::refus($fragment) as $motif) {
                $motifs[] = $motif;
            }
        }

        if ($this->aLienTraque($tout)) {
            $motifs[] = MotifLien::CONTENU_TRAQUEUR . ' interdit : les liens doivent pointer directement vers leur destination.';
        }

        return array_values(array_unique($motifs));
    }

    /**
     * @param  list<string>  $contenus
     * @param  list<string>  $piecesJointes
     * @param  list<string>  $html
     */
    public function exiger(array $contenus, array $piecesJointes = [], array $html = []): void
    {
        $motifs = $this->analyser($contenus, $piecesJointes, $html);
        if ($motifs !== []) {
            throw new RefusContenu($motifs);
        }
    }

    private static function doute(): MessageRefuse
    {
        return new MessageRefuse(['Contenu refusé : analyse impossible (doute = blocage).']);
    }

    /**
     * Le NOM du site principal, en toutes lettres dans une phrase, est permis dès le premier message (plan d'envoi, lot 5 bis). Tout le reste est
     * refusé : lien, adresse, sous-domaine, chemin, texte d'un lien, repli d'une variable, écriture masquée, espacée ou coupée par une balise.
     * Chaque texte est lu tel qu'écrit, puis avec les replis de ses variables. Au doute, refus.
     *
     * @return ?string null : permis ; sinon la suite du motif, qui nomme le signe en cause (vide s'il n'y en a pas un seul)
     */
    private static function viseLeSite(string $texte): ?string
    {
        $n = self::nomsNus($texte);
        if (is_string($n)) {
            return $n;
        }
        $rendu = ControleurLiens::avecReplis($texte);
        if ($rendu !== $texte && ($r = self::nomsNus($rendu)) !== $n) {
            return is_string($r) ? $r : ''; // un repli qui écrit, finit ou prolonge le nom
        }

        return self::trouve('/\{\{(?:(?!\}\}).)*axion-ia\.com/is', self::normaliser($texte)) ? '' : null;
    }

    /** Nombre de noms du site, tous nus et écrits tels quels ; un texte (la cause, parfois vide) si l'un au moins est ou peut être autre chose. */
    private static function nomsNus(string $brut): int|string
    {
        $tout = self::barres(self::normaliser($brut));
        // Balises retirées de deux façons. Collées : un nom coupé par une balise se reforme. Séparées : un bloc ou un `<br>` finit la ligne,
        // comme à l'écran, et le nom qui termine un paragraphe ne se colle pas au suivant.
        $colle = self::sansBalises($tout);
        $lu = self::sansBalises((string) preg_replace('~</?(?:p|div|br|hr|ul|ol|li)\b[^>]*>~i', "\n", $tout));
        $partout = '/(?<![a-z0-9-])axion-ia\.com/i';
        $n = self::compter($partout, $tout);
        if (self::compter('/axion-ia\.com/i', $colle) !== self::compter('/axion-ia\.com/i', $tout) || self::compter($partout, $lu) !== $n) {
            return '';
        }
        $vide = '[\s\p{Z}\p{C}]*+';   // espaces, retours à la ligne et caractères de contrôle ne séparent rien : on regarde au travers
        // « contact-at-… » : le tiret en ferait sinon un autre domaine. « axion-ia[.]com » : le nom, point déguisé.
        if (self::trouve("/(?<![a-z0-9])(?:at|arr?oba[sz]e?|www\\d*)-axion-ia\\.com|axion-ia{$vide}[(\\[{]{$vide}(?:\\.|dot|point){$vide}[)\\]}]{$vide}com(?![\\p{L}\\p{N}])/iu", $lu)) {
            return '';
        }
        if ($n === 0) {
            return 0;
        }
        // Décodage douteux, ou nom écrit autrement que tel quel (entité, %xx, caractère invisible ou de contrôle…).
        if (! mb_check_encoding(rawurldecode($brut), 'UTF-8') || self::trouve('/[^\P{Cc}\t\r\n]/u', $lu) || self::compter($partout, $brut) !== $n
            || self::trouve('/%[0-9a-f]{2}axion-ia\.com|axion-ia\.com%/i', $brut) || self::trouve('/<a\b[^>]*>(?:(?!<\/a\b).)*axion-ia\.com/is', $tout)) {
            return '';
        }
        // Deux signatures courantes, et elles seules : « Prénom Nom / site » en début de ligne, « site / téléphone » en fin de ligne. La barre, entre deux
        // espaces, n'y fait pas un lien : elle est lue comme « | », et tout le reste de la règle s'applique.
        // Une ligne « …/… » (suite de page) n'est pas un chemin : elle est vidée, ce qui la suit reste lu.
        $lu = preg_replace([
            "~^(\\h*+\\p{Lu}[\\p{L}\\p{M}'’-]++(?:\\h++\\p{Lu}[\\p{L}\\p{M}'’-]++){1,3}\\h++)/(?=\\h++(?i:axion-ia\\.com))~mu",
            '~((?i:axion-ia\.com)\h++)/(?=\h++(?:\+33\h?[1-9]|0[1-9])(?:[\h.-]?\d{2}){4}\h*+(?:[|\r\n]|\z))~u',
            '~^\h*+\.{3}\h*+/\h*+\.{3}\h*+(?=\r?$)~mu',
        ], ['$1|', '$1|', ''], $lu) ?? throw self::doute();
        $symbole = '(?![|+<>\x{2190}-\x{21FF}])\p{Sm}';   // barre mathématique ressemblante ; ni « | » d'une signature, ni flèche
        $avant = "(?:[/\\\\@]|{$symbole}){$vide}|[(\\[{]{$vide}(?:[@.]{$vide}[)\\]}]|a{$vide}[)\\]}](?!\\h*+:\\h))[^\\p{L}\\p{N}]*+"   // « Option (a) : » est une phrase
            . "|(?<![\\p{L}\\p{N}])(?:https?|h\\p{L}{2}ps?|ftp|mailto|w{$vide}w{$vide}w\\d*+(?:[^\\p{L}\\p{N}]*+(?:dot|point))?|at|arr?oba[sz]e?|dot)[^\\p{L}\\p{N}]*+";
        // Un chemin se cherche aussi derrière une ponctuation : « (site)/offre », « site, /offre ».
        $apres = "{$vide}(?:@|{$symbole}|[?#](?=[^\\s\"'<>()»])|:(?=\\p{N})|\\.(?=[\\p{L}\\p{N}/\\\\?#]))|[^\\p{L}\\p{N}/\\\\]*+[/\\\\]|{$vide}[(\\[{]{$vide}[@.]{$vide}[)\\]}]";
        if (($cause = self::cause("~({$avant})axion-ia\\.com~iu", $lu, 'juste avant') ?? self::cause("~axion-ia\\.com({$apres})~iu", $lu, 'juste après')) !== null) {
            return $cause;
        }
        // Collé à autre chose qu'une ponctuation de phrase : un mot plus long, un hôte, une variable.
        $nu = '~(?<![\p{L}\p{N}\p{M}_.:%=&{}-])axion-ia\.com(?![\p{L}\p{N}\p{M}_%=&{}-])~iu';

        return self::compter($nu, $lu) === $n ? $n
            : self::cause('~([_.:%=&-])axion-ia\.com~iu', $lu, 'collé avant') ?? self::cause('~axion-ia\.com([_%=&-])~iu', $lu, 'collé après') ?? '';
    }

    /** Le signe capturé (ponctuation ou mot-clé du motif, jamais un mot du message), dit en clair, sans « » (`LectureLiens` y lit un hôte) ni « ; » (entre deux motifs) ; null si le motif n'est pas trouvé. */
    private static function cause(string $motif, string $lu, string $ou): ?string
    {
        $r = preg_match($motif, $lu, $m);
        if ($r === false) {
            throw self::doute();
        }

        return $r === 0 ? null : ' En cause : “' . mb_substr(trim((string) preg_replace('/[\s\p{Z}\p{C}{};]+/u', ' ', $m[1])), 0, 20) . "” {$ou} le nom.";
    }

    private static function sansBalises(string $v): string
    {
        $nu = preg_replace('/<[^>]*>/', '', $v);
        if ($nu === null) {
            throw self::doute();
        }

        return self::barres(self::normaliser($nu));
    }

    /** Barres et deux-points ressemblants ramenés à « / », « \ » et « : ». */
    private static function barres(string $v): string
    {
        return strtr($v, ["\u{2044}" => '/', "\u{2215}" => '/', "\u{29F8}" => '/', "\u{2571}" => '/', "\u{27CB}" => '/', "\u{2AFD}" => '//',
            "\u{2216}" => '\\', "\u{29F5}" => '\\', "\u{29F9}" => '\\', "\u{2572}" => '\\', "\u{2236}" => ':', "\u{A789}" => ':', "\u{02D0}" => ':']);
    }

    private static function compter(string $motif, string $sujet): int
    {
        $n = preg_match_all($motif, $sujet);
        if ($n === false) {
            throw self::doute();
        }

        return $n;
    }

    /** preg_match booléen ; un échec de regex (false) refuse le message au lieu de passer. */
    private static function trouve(string $motif, string $sujet): bool
    {
        $r = preg_match($motif, $sujet);
        if ($r === false) {
            throw self::doute();
        }

        return $r === 1;
    }

    /** Forme canonique pour la recherche de motifs interdits (jamais utilisée pour envoyer). */
    private static function normaliser(string $v): string
    {
        for ($i = 0; $i < 3; $i++) {
            // Entités numériques décodées même sans « ; » final (les clients mail le font), puis nommées.
            $r = preg_replace_callback('/&#(x[0-9a-f]{1,6}|[0-9]{1,7});?/i', static function (array $m): string {
                $cp = strtolower($m[1][0]) === 'x' ? (int) hexdec(substr($m[1], 1)) : (int) $m[1];

                return $cp > 0 && $cp <= 0x10FFFF && ($cp < 0xD800 || $cp > 0xDFFF)
                    ? mb_scrub((string) mb_chr($cp, 'UTF-8'), 'UTF-8') : '';
            }, $v);
            if ($r === null) {
                throw self::doute();
            }
            $v = mb_scrub(html_entity_decode($r, ENT_QUOTES | ENT_HTML5, 'UTF-8'), 'UTF-8');
            $v = mb_scrub(rawurldecode($v), 'UTF-8');
        }
        // NFKC d'abord (compatibilité), puis retrait de tous les invisibles : format (Cf : bidi, joiners,
        // soft-hyphen, tags…), sélecteurs de variante, remplisseurs hangul, CGJ, sélecteurs mongols.
        if (! class_exists(\Normalizer::class)) {
            throw new MessageRefuse(['Contenu refusé : extension intl absente, normalisation NFKC impossible.']);
        }
        $n = \Normalizer::normalize($v, \Normalizer::FORM_KC);
        if ($n === false) {
            throw new MessageRefuse(['Contenu refusé : normalisation NFKC impossible (doute = blocage).']);
        }
        $v = preg_replace('/[\p{Cf}\x{FE00}-\x{FE0F}\x{E0100}-\x{E01EF}\x{115F}\x{1160}\x{3164}\x{FFA0}\x{034F}\x{180B}-\x{180F}]/u', '', $n);
        if ($v === null) {
            throw self::doute();
        }

        // Points typographiques ou idéographiques équivalents à « . ».
        return strtr($v, ["\u{3002}" => '.', "\u{FF0E}" => '.', "\u{FF61}" => '.', "\u{FE52}" => '.', "\u{2024}" => '.']);
    }

    /** Hôte normalisé : minuscules, point final retiré, punycode (IDN). */
    private static function normaliserHote(string $hote): string
    {
        $hote = rtrim(strtolower(trim($hote)), '.');
        if ($hote !== '' && function_exists('idn_to_ascii')) {
            $ascii = idn_to_ascii($hote, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
            if (is_string($ascii) && $ascii !== '') {
                $hote = rtrim($ascii, '.');
            }
        }

        return $hote;
    }

    private function aLienTraque(string $contenu): bool
    {
        // https://x, http://x, //x, https:\\x, \\x : tout ce qui désigne un hôte.
        $nb = preg_match_all('#(?:https?:)?[/\\\\]{2}[^\s"\'<>)]+#i', $contenu, $urls);
        if ($nb === false) {
            throw self::doute();
        }
        if ($nb === 0) {
            return false;
        }
        foreach ($urls[0] as $brut) {
            $nu = preg_replace('#^(?:https?:)?[/\\\\]+#i', '', str_replace('\\', '/', $brut));
            if ($nu === null) {
                throw self::doute();
            }
            $url = 'https://' . ltrim($nu, '/');
            $hote = self::normaliserHote((string) parse_url($url, PHP_URL_HOST));
            foreach (self::TRACEURS as $t) {
                $prefixe = str_ends_with($t, '.');
                if ($hote !== '' && ($prefixe
                    ? (str_starts_with($hote, $t) || str_contains($hote, '.' . $t))
                    : ($hote === $t || str_ends_with($hote, '.' . $t)))) {
                    return true;
                }
            }
            $requete = (string) parse_url($url, PHP_URL_QUERY);
            // Tout paramètre dont la valeur est une autre URL : signature d'une redirection.
            if (self::trouve('/(^|&)[^=&]*=(https?(%3a|:)|%2f%2f|\/\/)/i', $requete)) {
                return true;
            }
        }

        return false;
    }
}
