<?php

namespace App\Crm\Sites;

use App\Crm\FichesProtegees;
use App\Crm\Pharmacies\SelectionEnrichissement;
use App\Crm\Telephone\NormaliseurTelephone;
use Illuminate\Support\Str;

/**
 * LE TÉLÉPHONE AFFICHÉ SUR UN SITE VÉRIFIÉ (V3-16) — les règles de
 * `crm:entreprises:telephone-site-verifie`, sans réseau ni base. Les pages
 * lues et leurs bornes sont celles d'`EmailSiteVerifie`.
 *
 * ── L'EXTRACTION ─────────────────────────────────────────────────────────
 *
 * Liens `tel:` et numéros en clair, français (métropole et outre-mer)
 * seulement, ramenés à la forme nationale « 0XXXXXXXXX »
 * (`NormaliseurTelephone`). Le séparateur doit être le même entre toutes les
 * paires : une date suivie d'une heure n'est pas un numéro.
 *
 * ── LES REJETS ───────────────────────────────────────────────────────────
 *
 *   - surtaxé : tout 08 sauf 080 (gratuit ou au prix d'un appel) ;
 *   - exemple de gabarit (« 01 23 45 67 89 »…) ;
 *   - hébergeur du site : le numéro suit la mention de l'hébergeur (ou une
 *     marque d'hébergement connue), sans que l'éditeur ait été ANNONCÉ depuis
 *     (« éditeur : », « site édité par »…). « Service client », « nous
 *     contacter » ou « éditeur de solutions web » n'annoncent personne : ce
 *     peut être l'hébergeur. Sur les mentions légales, tout mot « héberg… »
 *     compte ; ailleurs, non (« hébergement en gîte » est un métier) ;
 *   - prestataire (agence web, y compris sous un simple titre : « Conception et
 *     réalisation », « Crédits photos », seul sur sa ligne ou suivi d'un nom),
 *     délégué à la protection des données, autorité (CNIL, médiateur) ; fax ;
 *   - directeur de la publication, une personne : tout numéro de sa ligne, et
 *     un mobile sur les suivantes.
 *
 * Au doute, le numéro est rejeté : un numéro manqué ne nuit à personne. Un
 * numéro rejeté pour son contexte à UN endroit l'est partout. Un hébergeur
 * que la page ne désigne pas comme tel ne peut pas être reconnu.
 *
 * ── DONNÉE PERSONNELLE ───────────────────────────────────────────────────
 *
 * Le numéro d'une entreprise individuelle est celui d'une personne. Comme une
 * adresse NOMINATIVE (`EmailSiteVerifie`), il n'est ni écrit ni proposé ; ses
 * pages ne sont pas lues. Forme juridique inconnue : même prudence
 * (`SelectionEnrichissement::estPersonnePhysique`).
 */
final class TelephoneSiteVerifie
{
    /** Trace dans `companies.signals` : {url, le, preuve_site, v} — jamais le numéro. */
    public const CLE_SIGNAL = 'telephone_site_verifie';

    public const VERSION = 1;

    /** Clé du curseur persistant (`curseurs_traitements.traitement`). */
    public const TRAITEMENT = 'entreprises:telephone-site-verifie';

    public const NUMEROS_MAX_PAR_PAGE = 50;

    public const MOTIF_SURTAXE = 'surtaxe';

    public const MOTIF_EXEMPLE = 'exemple';

    public const MOTIF_HEBERGEUR = 'hebergeur';

    public const MOTIF_TIERS = 'tiers';

    public const MOTIF_FAX = 'fax';

    /** Caractères regardés avant le numéro. */
    private const AVANT_HEBERGEUR = 400;

    private const AVANT_TIERS = 150;

    /** Sur les mentions légales, l'adresse d'un tiers peut être longue. */
    private const AVANT_MENTIONS = 800;

    /** Même séparateur entre les paires (`\1`) ; le premier groupe peut être de quatre chiffres (« 0692 00 00 01 »). */
    private const NUMERO = '/(?<!\d)(?:(?:\+|00) ?(?:33|262|590|594|596|508) ?(?:\( ?0 ?\))? ?0?|0)[1-9] ?[.\-]? ?\d{2}( ?[.\-]? ?)\d{2}(?:\1\d{2}){2}(?!\d)/';

    /** Marques d'hébergement et de constructeurs de sites (texte sans accent, en minuscules). */
    private const MARQUES = '\b(?:ovh(?:cloud)?|ionos|1&1|1and1|gandi|o2switch|hostinger|infomaniak|planethoster|lws|ligne web services|online sas|scaleway'
        . '|amazon web services|aws|wix(?:\.com)?|squarespace|automattic|wordpress\.com|shopify|webflow|jimdo|cloudflare|netlify|vercel|godaddy|e-monsite'
        . '|solocal|ikoula|alwaysdata|nuxit|hetzner|google cloud)\b';

    private const HEBERGEUR = 'hebergeurs?\b|heberge(?:e|s|es)? (?:par|chez|sur|aupres)|hebergement (?:du|de ce|de notre|web|internet)|hebergement ?:|\bhosting\b|\bhosted\b';

    /** « Sites industriels » : le métier d'un constructeur, pas une page web. */
    private const SITE_PROPRE = ' (?:industriel|commercia|logistique|agricole|naturel|touristique|sportif|historique|archeologique|pollue|classe|de production)';

    private const TIERS = '\b(?:conception|realisation|creation|developpement|design)(?: (?:et|&) \w+)? (?:du|de ce|de) ?(?:sites?\b(?!' . self::SITE_PROPRE . ')|web)'
        . '|\b(?:conception|realisation|creation|design) (?:du|de|de la|de l.|d.une?) ?(?:charte|logo|identite visuelle|page|application)|\b(?:conception|realisation|creation|developpement)\b[^\n]{0,80}\b(?:agence|studio)\b(?! d)'
        . '|\bsite (?:(?:web|internet|vitrine|a ete|est|\w{3,20}ment) ){0,4}(?:realise|cree|concu|developpe)\b[^\n]{0,40}? par\b|(?<![a-z\'])(?<![a-z\'] )(?:realise|cree|concu|developpe)(?: (?:et|&|avec) \w+)? par\b'
        . '|(?<!date de )\b(?:conception|realisation|creation|developpement|(?:web)?design|integration)(?: ?(?:et|&|,|\/) ?\w+)? ?:'
        . '|(?<![a-z\'])(?<![a-z\'] )site(?: (?:web|internet))? par\b|\bpropulse par\b|(?<![a-z\'])(?<![a-z\'] )site ?:(?!\s*(?:https?:|www\.|[a-z0-9-]+\.[a-z]{2}))'
        . '|\bwebmaster|\bwebmestre|\bagence (?:web|digitale|de communication)|\bprestataire (?:technique|web|informatique)|\binfogerance|\bediteur du (?:logiciel|cms|theme|module)'
        . '|\bdelegue(?:e)? a la protection|\bdpo\b|\bdpd\b|\bdata protection officer'
        . '|\bcnil\b|commission nationale de l.informatique|\bmediat(?:eur|rice|ion)s?\b|\bconciliateur|\bdgccrf\b|\bbloctel\b';

    /** Un titre d'agence web. Le singulier compte : « Réalisations », au pluriel, est la rubrique d'un artisan. */
    private const TITRE = '(?:(?:conception|realisation|creation|developpement|(?<!web)(?<!web[ -])design|integration)\b(?: (?:web|graphique|technique|informatique|numerique|digitale?)\b(?: ?(?:et|&|,|\/) ?(?:web|graphique|technique|informatique|numerique|digitale?)\b)*)?'
        . '(?: (?:du |de |de ce |d.un )?(?:sites?\b(?!' . self::SITE_PROPRE . ')(?: (?:internet|web|vitrine)\b)?|web\b))?'
        . '|web[ -]?design(?:er)?\b|(?:graphisme|infographie|referencement|maquette|charte graphique|developpeur)\b|photo(?:s|graphies?)?(?= ?:)|sites? (?:internet|web)\b(?! ?:?\s*(?:https?:|www\.|[a-z0-9-]+\.[a-z]{2}))'
        . '|credits?\b(?! (?:immobilier|auto|conso|agricole|mutuel|foncier|cooperatif|municipal|renouvelable|bail|travaux|pro|gratuit|possible|en |sans |d.impot|a la ))(?: (?:du|de ce) site)?'
        . '(?: ?(?:photo|image|visuel|illustration|graphique|technique|video)\w*(?: ?(?:et|&|,|\/) ?(?:photo|image|visuel|illustration|graphique|technique|video)\w*)*)?)';

    /** Des métiers d'artisan : après « Conception et », ils disent que l'entreprise parle d'elle. */
    private const METIER = '(?:entretien|pose|fabrication|installation|amenagements?|renovation|depannage|maintenance|reparation|montage|livraison|vente|location|elagage|plantations?|jardins?|cuisines?|menuiseries?)\b';

    /**
     * Le titre en début de ligne ou après une ponctuation, quoi qui suive (rien, un nom, le numéro) : l'agence. Sauf un métier : « Conception et
     * réalisation de cuisines », « Conception, fabrication et pose » ; et une raison sociale annoncée : « Éditeur : Création ZZ ».
     */
    private const TITRE_TIERS = '(?<![a-z0-9\'])(?<![a-z\'] )(?<!editeur : )(?<!editeur du site : )(?>' . self::TITRE . '(?: ?(?:et|&|,|\/|\+|-|\|)? ?' . self::TITRE . ')*)'
        . '(?!(?<=conception|realisation|creation|developpement|integration|[^b ] design|^design|\ndesign)(?: (?:de|des|du|en|pour|sur)\b| d\'| (?:durable|personnel|commercial|floral|paysag|artisanal)|(?:,| et| &)? ' . self::METIER . '))';

    /**
     * Un MENU juste avant le numéro : au moins deux rubriques connues, puis « Contactez-nous : ». Aucun nom entre le titre et le numéro :
     * hors des mentions légales, « Conception / Création / Entretien » est ce que l'entreprise propose.
     */
    private const MENU = '(?:^|\n)[^a-z\n]{0,6}(?:' . self::RUBRIQUE . '(?:[\s|\/,\-]{1,5}| et | & )){2,}(?:(?:contactez|appelez)[ -]nous|nous (?:contacter|appeler))(?: au| par telephone)?[^a-z0-9]{0,6}$';

    private const RUBRIQUE = '(?:' . self::TITRE . '|' . self::METIER . '|(?:accueil|realisations|creations|prestations|(?:nos )?services|produits|galerie|photos|actualites|blog|tarifs|devis|boutique|equipe|a propos|qui sommes[ -]nous|plan du site|mentions legales|contact)\b)';

    private const DIRECTEUR = '\b(?:directeur|directrice|responsable) de (?:la )?(?:publication|redaction)|\b(?:directeur|directrice)s? (?:editorial|des publications)';

    /**
     * L'éditeur ANNONCÉ, et lui seul : « éditeur : », « éditeur du site : », « (site) édité par », « édition du site » et « propriétaire du
     * site » en titre SEUL sur sa ligne ou suivis de « : » (« Le propriétaire du site s'engage… » n'annonce personne). Jamais « hébergeur et éditeur : », ni un logiciel édité par un tiers.
     */
    private const EDITEUR = '(?<!hebergeur et )(?<!hebergeur & )(?<!hebergeur, )(?<!hebergeur\/)(?<!hebergeur \/ )\bediteur(?: (?:du|de ce|de notre) (?:present )?site(?: (?:web|internet))?)? ?:'
        . '|(?:^|\n) ?edite(?:e)? par\b|\bsite\b(?:(?!heberg|logiciel|solution|outil|cms|theme)[^\n]){0,120}?\bedite(?:e)? par\b'
        . '|(?:^|\n)[^a-z\n]{0,6}(?:l.|le )?(?:edition|proprietaire) du (?:present )?site(?: (?:web|internet))?[^a-z0-9\n]{0,3}(?=\n)|\b(?:edition|proprietaire) du (?:present )?site(?: (?:web|internet))? ?:';

    /**
     * Les numéros de la page, forme nationale => motif de rejet (null : gardé),
     * dans l'ordre d'apparition.
     *
     * @param  bool  $mentions  la page est celle des mentions légales
     * @return array<string, string|null>
     */
    public static function numeros(string $html, bool $mentions = false): array
    {
        $texte = self::texte($mentions ? $html : self::sansTitresDeMenu($html));
        if (preg_match_all(self::NUMERO, $texte, $trouves, PREG_OFFSET_CAPTURE) < 1) {
            return [];
        }
        $numeros = [];
        foreach ($trouves[0] as [$brut, $position]) {
            $longueur = $mentions ? self::AVANT_MENTIONS : self::AVANT_HEBERGEUR;
            $avant = substr($texte, max(0, $position - $longueur), min($position, $longueur));
            // « +41 022 … », « (+41) 022 … », « 00 41 022 … » : la fin d'un numéro étranger.
            $etranger = preg_match('/(?:\+|(?<!\d)(?<!\d[ .\-])00 ?)(?!(?:33|262|590|594|596|508)\b)\d{1,3} ?\)? ?\(?$/', $avant) === 1;
            $numero = $etranger ? null : NormaliseurTelephone::normaliser($brut);
            if ($numero === null || (! array_key_exists($numero, $numeros) && count($numeros) >= self::NUMEROS_MAX_PAR_PAGE)) {
                continue;
            }
            $numeros[$numero] = $numeros[$numero] ?? self::motifNumero($numero)
                ?? self::motifContexte($numero, $avant, substr($texte, $position + strlen($brut), 80), $mentions);
        }

        return $numeros;
    }

    /** Le rejet qui tient au numéro lui-même (forme nationale), ou null. */
    public static function motifNumero(string $numero): ?string
    {
        return match (true) {
            preg_match('/^08(?!0)/', $numero) === 1 => self::MOTIF_SURTAXE,
            in_array($numero, ['0123456789', '0612345678', '0102030405', '0601020304'], true),
            preg_match('/^0\d(\d)\1{7}$/', $numero) === 1 => self::MOTIF_EXEMPLE,
            default => null,
        };
    }

    /**
     * Fixes et 09 d'abord, puis mobiles, puis numéros gratuits (080) ; l'ordre
     * d'apparition départage.
     *
     * @param  list<string>  $numeros
     * @return list<string>
     */
    public static function parPreference(array $numeros): array
    {
        $rang = static fn (string $n): int => match (true) {
            preg_match('/^0[67]/', $n) === 1 => 1,
            str_starts_with($n, '08') => 2,
            default => 0,
        };
        usort($numeros, static fn (string $a, string $b): int => $rang($a) <=> $rang($b)); // tri stable

        return $numeros;
    }

    /**
     * La requête d'un paquet : fiches vivantes, ouvertes et diffusibles de
     * l'espace, au site FIABLE (`SiteFiable::fiableSql`), après le curseur. Les
     * fiches qui ont déjà un téléphone en font partie : un autre numéro devient
     * une proposition.
     *
     * @return array{0: string, 1: list<int|string>}
     */
    public static function selectionSql(string $workspaceId, int $curseur, int $limite, ?string $metier = null): array
    {
        [$filtre, $codes] = FiltreMetier::sql('c', $metier);

        return [
            "SELECT c.id, c.siren, c.website, c.phone, c.email_generic, c.legal_form, c.metadata,
                    c.field_origins ->> 'phone' AS origine_phone
               FROM companies c
              WHERE c.workspace_id = ?
                AND c.deleted_at IS NULL
                AND c.insee_ferme_le IS NULL AND c.insee_non_diffusible_le IS NULL
                AND c.id > ?
                AND c.website IS NOT NULL AND btrim(c.website) <> ''
                AND " . SiteFiable::fiableSql('c') . $filtre . '
              ORDER BY c.id
              LIMIT ?',
            [$workspaceId, $curseur, ...$codes, $limite],
        ];
    }

    /**
     * Le WHERE de l'écriture (liaisons : fiche, espace, site lu) : la fiche est
     * restée telle que lue, son téléphone est vide et non déclaré.
     */
    public static function gardeEcritureSql(): string
    {
        return "id = ? AND workspace_id = ? AND deleted_at IS NULL AND website = ?
            AND insee_ferme_le IS NULL AND insee_non_diffusible_le IS NULL
            AND (phone IS NULL OR btrim(phone) = '')
            AND COALESCE(field_origins ->> 'phone', '') NOT IN ('declared', 'manual')
            AND NOT " . SelectionEnrichissement::PHYSIQUE_SQL . '
            AND ' . FichesProtegees::conditionSql('companies.id', null, 'companies.workspace_id') . '
            AND ' . SiteFiable::fiableSql('companies');
    }

    private static function motifContexte(string $numero, string $avant, string $apres, bool $mentions): ?string
    {
        if (preg_match('/(?<!tel\/)(?<!tel\.\/)\b(?:fax|telecopie|telecopieur)\b[ .:\-]{0,4}$/', $avant) === 1) {
            return self::MOTIF_FAX;
        }
        $hebergeur = self::MARQUES . '|' . ($mentions ? 'heberg' : self::HEBERGEUR);
        $editeur = self::derniere(self::EDITEUR, $avant);
        // « … (hébergeur du site) » juste après ; « Hébergeur : » annonce le numéro SUIVANT.
        if (self::derniere($hebergeur, $avant) > $editeur
            || preg_match('/^[^\n:.]{0,40}heberge(?:ur|ment|e)\b(?![^\n]{0,15}:)/', $apres) === 1) {
            return self::MOTIF_HEBERGEUR;
        }
        // « … (agence web) », « … (directeur de la publication) » juste après.
        if (preg_match('/^ ?\([^)\n]{0,40}(?:' . self::TIERS . '|' . self::DIRECTEUR . '|' . self::TITRE_TIERS . ')/', $apres) === 1) {
            return self::MOTIF_TIERS;
        }
        $proche = $mentions ? $avant : substr($avant, -self::AVANT_TIERS);
        $editeur = self::derniere(self::EDITEUR, $proche);
        // Une personne : son numéro est sur sa ligne ; plus bas, un fixe est celui de la société, un mobile laisse un doute.
        $ligne = substr($proche, (int) strrpos("\n" . $proche, "\n"));
        $personne = self::derniere(self::DIRECTEUR, $proche);
        if (self::derniere(self::DIRECTEUR, $ligne) > self::derniere(self::EDITEUR, $ligne)
            || (preg_match('/^0[67]/', $numero) === 1 && $personne > $editeur)) {
            return self::MOTIF_TIERS;
        }

        if (! $mentions) {
            $proche = preg_replace('/' . self::MENU . '/', '', $proche) ?? $proche;
        }

        return self::derniere(self::TIERS . '|' . self::TITRE_TIERS, $proche) > $editeur ? self::MOTIF_TIERS : null;
    }

    /** Position de la dernière occurrence, -1 si aucune. */
    private static function derniere(string $motif, string $texte): int
    {
        $n = (int) preg_match_all("/{$motif}/", $texte, $m, PREG_OFFSET_CAPTURE);

        return $n > 0 ? (int) $m[0][$n - 1][1] : -1;
    }

    /**
     * Le lien « Création » d'un menu (barre ou liste d'au moins trois liens) mène à une page de l'entreprise : ce n'est pas un titre d'agence.
     * Seul le texte de ces liens-là est ôté, et seulement si le lien est SEUL dans son élément : « <a>Webdesign</a> : ZZ Pixel » nomme l'agence.
     * Une liste où une agence est nommée, ou qui porte elle-même un numéro (celui de qui ?), reste entière.
     */
    private static function sansTitresDeMenu(string $html): string
    {
        $morceaux = preg_split('#(</?(?:nav|ul|ol)\b[^>]*>)#i', $html, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$html];
        $sortie = $menu = '';
        $profondeur = 0;
        foreach ($morceaux as $i => $morceau) {
            $profondeur = $i % 2 === 0 ? $profondeur : max(0, $profondeur + (str_starts_with($morceau, '</') ? -1 : 1));
            $menu .= $morceau;
            if ($profondeur > 0 && $i < count($morceaux) - 1) {
                continue;
            }
            if (preg_match('#^<(?:nav|ul|ol)\b#i', $menu) === 1 && preg_match_all('#<a\b#i', $menu) >= 3 && preg_match('/\b(?:agence|studio)\b/i', $menu) !== 1
                && preg_match(self::NUMERO, self::texte($menu)) !== 1) {
                // Dans une liste, l'élément est le `<li>` : un second lien y est un nom. Sans `<li>`, les liens d'une barre se suivent.
                $suite = preg_match('#<li\b#i', $menu) === 1 ? 'li|ul|ol|nav' : 'li|ul|ol|nav|a';
                // Sans retour arrière : un lien s'arrête au suivant, une balise au prochain « < » (page hostile).
                $lien = '#(<a\b[^<>]*+>)([^<]*+(?:<(?!/?a\b)[^<]*+)*+)</a\s*+>(?=(?:\s|&nbsp;|\||<(?!/?(?:li|ul|ol|nav|a)\b)[^<>]*+>)*+(?:</?(?:' . $suite . ')\b|$))#i';
                $menu = preg_replace_callback($lien, static function (array $m): string {
                    $texte = trim((string) preg_replace('/\s+/', ' ', self::texte($m[2])));

                    return preg_match('/^' . self::TITRE . '(?: ?(?:et|&|,|\/) ?' . self::TITRE . ')*$/', $texte) === 1 ? $m[1] . '</a>' : $m[0];
                }, $menu) ?? $menu;
            }
            $sortie .= $menu;
            $menu = '';
        }

        return $sortie;
    }

    /** Le texte de la page : sans scripts, liens `tel:` dépliés, un saut de ligne par bloc, sans accents, en minuscules. */
    private static function texte(string $html): string
    {
        if (! mb_check_encoding($html, 'UTF-8')) {
            $html = (string) mb_convert_encoding($html, 'UTF-8', 'Windows-1252');
        }
        $html = (string) preg_replace('#<(script|style|noscript|template)\b[^>]*>.*?</\1\s*>|<!--.*?-->#is', ' ', $html);
        // Un saut de ligne du code n'en est pas un à l'écran : il ferait d'un bout de phrase un titre.
        $html = (string) preg_replace('/[\r\n]+/', ' ', $html);
        // Deux liens qui se suivent sont deux libellés : « Contact » puis « Webdesign » n'est pas une phrase. Un numéro reste collé à son « Fax ».
        $html = (string) preg_replace('#</a\s*+>(?=(?:\s|</?(?:span|b|i|em|strong|small)\b[^<>]*+>)*+<a\b[^<>]*+>(?:\s|<(?:span|b|i|em|strong|small)\b[^<>]*+>)*+[a-z\x80-\xff])#i', '</a> | ', $html);
        $html = (string) preg_replace_callback(
            '#<a\b[^>]*?\bhref\s*=\s*["\']?\s*tel:([^"\'<>]{3,40})[^>]*>#i',
            static fn (array $m): string => ' ' . rawurldecode($m[1]) . ' ',
            $html,
        );
        $html = (string) preg_replace('#<(?:/?(?:p|div|li|ul|ol|h[1-6]|tr|td|th|table|section|article|footer|header|address|dt|dd|main|nav|aside)|br|hr)\b[^>]*>#i', "\n", $html);
        $texte = html_entity_decode((string) preg_replace('/<[^>]*>/', ' ', $html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $texte = (string) preg_replace(['/\p{Cf}+/u', '/[·•]/u', '/[\p{Z}\t]+/u', '/\p{Pd}/u'], ['', ' | ', ' ', '-'], $texte);

        // Ligne par ligne : `Str::ascii` remplacerait les sauts de ligne par des espaces.
        return Str::lower(implode("\n", array_map(Str::ascii(...), explode("\n", $texte))));
    }
}
