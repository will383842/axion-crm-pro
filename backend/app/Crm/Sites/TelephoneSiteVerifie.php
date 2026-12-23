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
 *   - prestataire (agence web, y compris sous un titre seul sur sa ligne :
 *     « Conception et réalisation »), délégué à la protection des données, autorité
 *     (CNIL, médiateur) ; fax ;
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

    /** Marques d'hébergement et de constructeurs de sites (texte sans accent, en minuscules). */
    private const MARQUES = '\b(?:ovh(?:cloud)?|ionos|1&1|1and1|gandi|o2switch|hostinger|infomaniak|planethoster|lws|ligne web services|online sas|scaleway'
        . '|amazon web services|aws|wix(?:\.com)?|squarespace|automattic|wordpress\.com|shopify|webflow|jimdo|cloudflare|netlify|vercel|godaddy|e-monsite'
        . '|solocal|ikoula|alwaysdata|nuxit|hetzner|google cloud)\b';

    private const HEBERGEUR = 'hebergeurs?\b|heberge(?:e|s|es)? (?:par|chez|sur|aupres)|hebergement (?:du|de ce|de notre|web|internet)|hebergement ?:|\bhosting\b|\bhosted\b';

    private const TIERS = '\b(?:conception|realisation|creation|developpement|design)(?: (?:et|&) \w+)? (?:du|de ce|de) ?(?:site|web)|\bsite (?:realise|cree|concu|developpe) par'
        . '|(?<!date de )\b(?:conception|realisation|creation|developpement|(?:web)?design|integration)(?: ?(?:et|&|,|\/) ?\w+)? ?:'
        . '|\bwebmaster|\bwebmestre|\bagence (?:web|digitale|de communication)|\bprestataire (?:technique|web|informatique)|\binfogerance|\bediteur du (?:logiciel|cms|theme|module)'
        . '|\bdelegue(?:e)? a la protection|\bdpo\b|\bdpd\b|\bdata protection officer'
        . '|\bcnil\b|commission nationale de l.informatique|\bmediat(?:eur|rice|ion)s?\b|\bconciliateur|\bdgccrf\b|\bbloctel\b';

    /** Un métier du web, seul mot d'un titre avec sa précision. « Réalisations », au pluriel, est la rubrique d'un artisan. */
    private const METIER_WEB = '(?:(?:conception|realisation|creation|developpement|(?:web ?)?design|integration|graphisme|referencement)(?: (?:web|graphique|technique|informatique|numerique|digitale?))?|credits(?: du site)?)';

    /** Un titre d'agence web SEUL sur sa ligne : « Conception et réalisation », jamais « Conception et réalisation de cuisines ». */
    private const TITRE_TIERS = '(?:^|\n)[^a-z\n]{0,6}' . self::METIER_WEB . '(?: ?(?:et|&|,|\/|\+|-|\|) ?' . self::METIER_WEB . ')*[^a-z0-9\n]{0,3}(?=\n)';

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
        $texte = self::texte($html);
        // Même séparateur entre les paires (`\1`) ; le premier groupe peut être de quatre chiffres (« 0692 00 00 01 »).
        $motif = '/(?<!\d)(?:(?:\+|00) ?(?:33|262|590|594|596|508) ?(?:\( ?0 ?\))? ?0?|0)[1-9] ?[.\-]? ?\d{2}( ?[.\-]? ?)\d{2}(?:\1\d{2}){2}(?!\d)/';
        if (preg_match_all($motif, $texte, $trouves, PREG_OFFSET_CAPTURE) < 1) {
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
            "SELECT c.id, c.website, c.phone, c.email_generic, c.legal_form, c.metadata,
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
        if (preg_match('/^ ?\([^)\n]{0,40}(?:' . self::TIERS . '|' . self::DIRECTEUR . ')/', $apres) === 1) {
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

        return self::derniere(self::TIERS . '|' . self::TITRE_TIERS, $proche) > $editeur ? self::MOTIF_TIERS : null;
    }

    /** Position de la dernière occurrence, -1 si aucune. */
    private static function derniere(string $motif, string $texte): int
    {
        $n = (int) preg_match_all("/{$motif}/", $texte, $m, PREG_OFFSET_CAPTURE);

        return $n > 0 ? (int) $m[0][$n - 1][1] : -1;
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
