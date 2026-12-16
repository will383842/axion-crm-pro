<?php

namespace App\Crm\Collecte;

use App\Crm\Presse\LecturePageAccueil;
use App\Services\Http\SsrfGuard;

/**
 * LE LECTEUR COMMUN HONNÊTE (V1-18) : une seule porte pour lire une page ou un
 * sitemap d'un site tiers.
 *
 *   - robots.txt d'abord (une requête par origine), délai entre deux requêtes ;
 *   - garde anti-SSRF : IP privées, link-local, loopback, IPv6 équivalents,
 *     adresses résolues vérifiées ET épinglées, chaque redirection revérifiée ;
 *   - ports 80 et 443 seulement, taille bornée, décompression bornée ;
 *   - sitemaps XML (`urlset` et `sitemapindex`, aussi en .xml.gz) lus sans entité
 *     externe ; une redirection vers un AUTRE site repasse par robots.txt ;
 *   - statuts clairs : `trop-gros` (au-delà de CORPS_MAX, reçu ou décompressé).
 *
 * Tout le travail réseau est fait par `LecturePageAccueil` (déjà durci) : cette
 * classe n'ajoute que la porte commune et l'analyse du sitemap.
 */
final class LecteurHonnete
{
    /** Adresses gardées d'un sitemap, au plus (limite du protocole sitemaps.org). */
    public const URLS_MAX = 50_000;

    private const ESPACE_SITEMAP = 'http://www.sitemaps.org/schemas/sitemap/0.9';

    /** Changements d'hôte suivis (chacun relu par robots.txt) au plus. */
    private const SAUTS_AUTRE_SITE_MAX = 3;

    public function __construct(private readonly LecturePageAccueil $lecteur = new LecturePageAccueil) {}

    /** Motif de refus anti-SSRF d'une URL (null : lisible). */
    public static function refus(string $url): ?string
    {
        $v = SsrfGuard::verifier($url, LecturePageAccueil::PORTS);

        return $v['ok'] ? null : (string) $v['reason'];
    }

    /**
     * Une page, robots.txt respecté.
     *
     * @return array{statut: string, corps: string, code: int, finale: string}
     */
    public function lirePage(string $url): array
    {
        $r = $this->lireSuivi($url, false);

        return ['statut' => (string) ($r['statut'] ?? LecturePageAccueil::STATUT_ILLISIBLE), 'corps' => (string) ($r['corps'] ?? ''), 'code' => (int) ($r['code'] ?? 0), 'finale' => (string) ($r['finale'] ?? $url)];
    }

    /**
     * Lit `$url` ; si elle mène à un AUTRE hôte, relit cet hôte par `lire()`
     * (donc son robots.txt d'abord), trois changements d'hôte au plus.
     *
     * @return array<string, mixed>
     */
    private function lireSuivi(string $url, bool $xml): array
    {
        $courante = $url;
        for ($saut = 0; $saut <= self::SAUTS_AUTRE_SITE_MAX; $saut++) {
            $r = $this->lecteur->lire([$courante], true, $xml, true)[$courante] ?? [];
            if (($r['statut'] ?? null) !== LecturePageAccueil::STATUT_AUTRE_SITE) {
                return $r;
            }
            $courante = (string) ($r['redirection'] ?? '');
        }

        return ['statut' => LecturePageAccueil::STATUT_ILLISIBLE];
    }

    /**
     * Un sitemap XML. `urls` : les `<loc>` http(s) du MÊME site seulement (une
     * adresse d'un autre hôte n'est jamais suivie d'office ; « même site » se mesure
     * sur l'adresse d'ARRIVÉE, après redirections). `index` : vrai si
     * c'est un `sitemapindex` (ses `urls` sont d'autres sitemaps).
     *
     * @return array{statut: string, index: bool, urls: list<string>}
     */
    public function lireSitemap(string $url): array
    {
        $r = $this->lireSuivi($url, true);
        $statut = (string) ($r['statut'] ?? LecturePageAccueil::STATUT_ILLISIBLE);
        if ($statut !== LecturePageAccueil::STATUT_LU) {
            return ['statut' => $statut, 'index' => false, 'urls' => []];
        }
        $corps = (string) ($r['corps'] ?? '');
        // .xml.gz servi tel quel (application/gzip, sans Content-Encoding) : octets 1f 8b.
        if (str_starts_with($corps, "\x1f\x8b")) {
            $corps = LecturePageAccueil::decompresser($corps, ZLIB_ENCODING_GZIP, LecturePageAccueil::CORPS_MAX);
            if ($corps === null) {
                return ['statut' => LecturePageAccueil::STATUT_TROP_GROS, 'index' => false, 'urls' => []];
            }
        }
        $analyse = self::analyserSitemap($corps, (string) ($r['finale'] ?? $url));

        return $analyse === null
            ? ['statut' => LecturePageAccueil::STATUT_ILLISIBLE, 'index' => false, 'urls' => []]
            : ['statut' => LecturePageAccueil::STATUT_LU] + $analyse;
    }

    /**
     * @return array{index: bool, urls: list<string>}|null null : pas un sitemap
     */
    public static function analyserSitemap(string $xml, string $urlDuSitemap, ?string $domaine = null): ?array
    {
        // Un BOM UTF-8 est toléré ; tout corps qui ne commence pas par « < » (UTF-16,
        // texte, HTML déguisé) est refusé : le filtre DOCTYPE ci-dessous ne lit que de l'ASCII.
        if (str_starts_with($xml, "\xEF\xBB\xBF")) {
            $xml = substr($xml, 3);
        }
        $xml = ltrim($xml);
        // Pas de DOCTYPE : aucune entité (XXE, « milliard de rires »).
        if ($xml === '' || $xml[0] !== '<' || stripos($xml, '<!DOCTYPE') !== false || stripos($xml, '<!ENTITY') !== false) {
            return null;
        }
        $avant = libxml_use_internal_errors(true);
        $dom = new \DOMDocument;
        $ok = $dom->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($avant);
        // Ceinture et bretelles : un DOCTYPE qui aurait passé le filtre est refusé.
        if (! $ok || $dom->doctype !== null) {
            return null;
        }
        $racine = $dom->documentElement?->localName;
        if (($racine !== 'urlset' && $racine !== 'sitemapindex') || $dom->documentElement->namespaceURI !== self::ESPACE_SITEMAP) {
            return null;
        }

        $hote = strtolower((string) parse_url($urlDuSitemap, PHP_URL_HOST));
        $urls = [];
        $parent = $racine === 'urlset' ? 'url' : 'sitemap';
        // Seuls les `loc` enfants directs de `url` / `sitemap` (pas image:loc, video:loc).
        foreach ($dom->getElementsByTagNameNS(self::ESPACE_SITEMAP, 'loc') as $loc) {
            if ($loc->parentNode?->localName !== $parent || $loc->parentNode->namespaceURI !== self::ESPACE_SITEMAP) {
                continue;
            }
            $u = trim($loc->textContent);
            $h = strtolower((string) parse_url($u, PHP_URL_HOST));
            // `$domaine` (le site) : ses sous-domaines sont aussi acceptés ; sans lui, le seul hôte du sitemap.
            $memeSite = $domaine === null ? $h === $hote : ($h === strtolower($domaine) || str_ends_with($h, '.' . strtolower($domaine)));
            if (! LecturePageAccueil::urlValide($u) || ! $memeSite) {
                continue;
            }
            $urls[$u] = true;
            if (count($urls) >= self::URLS_MAX) {
                break;
            }
        }

        return ['index' => $racine === 'sitemapindex', 'urls' => array_keys($urls)];
    }
}
