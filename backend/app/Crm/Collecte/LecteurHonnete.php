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
 *   - sitemaps XML (`urlset` et `sitemapindex`) lus sans entité externe.
 *
 * Tout le travail réseau est fait par `LecturePageAccueil` (déjà durci) : cette
 * classe n'ajoute que la porte commune et l'analyse du sitemap.
 */
final class LecteurHonnete
{
    /** Adresses gardées d'un sitemap, au plus (limite du protocole sitemaps.org). */
    public const URLS_MAX = 50_000;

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
     * @return array{statut: string, corps: string, code: int}
     */
    public function lirePage(string $url): array
    {
        $r = $this->lecteur->lire([$url], true)[$url] ?? [];

        return ['statut' => (string) ($r['statut'] ?? LecturePageAccueil::STATUT_ILLISIBLE), 'corps' => (string) ($r['corps'] ?? ''), 'code' => (int) ($r['code'] ?? 0)];
    }

    /**
     * Un sitemap XML. `urls` : les `<loc>` http(s) du MÊME site seulement (une
     * adresse d'un autre hôte n'est jamais suivie d'office). `index` : vrai si
     * c'est un `sitemapindex` (ses `urls` sont d'autres sitemaps).
     *
     * @return array{statut: string, index: bool, urls: list<string>}
     */
    public function lireSitemap(string $url): array
    {
        $r = $this->lecteur->lire([$url], true, true)[$url] ?? [];
        $statut = (string) ($r['statut'] ?? LecturePageAccueil::STATUT_ILLISIBLE);
        if ($statut !== LecturePageAccueil::STATUT_LU) {
            return ['statut' => $statut, 'index' => false, 'urls' => []];
        }
        $analyse = self::analyserSitemap((string) ($r['corps'] ?? ''), $url);

        return $analyse === null
            ? ['statut' => LecturePageAccueil::STATUT_ILLISIBLE, 'index' => false, 'urls' => []]
            : ['statut' => LecturePageAccueil::STATUT_LU] + $analyse;
    }

    /**
     * @return array{index: bool, urls: list<string>}|null null : pas un sitemap
     */
    public static function analyserSitemap(string $xml, string $urlDuSitemap): ?array
    {
        // Pas de DOCTYPE : aucune entité (XXE, « milliard de rires »).
        if ($xml === '' || stripos($xml, '<!DOCTYPE') !== false || stripos($xml, '<!ENTITY') !== false) {
            return null;
        }
        $avant = libxml_use_internal_errors(true);
        $dom = new \DOMDocument;
        $ok = $dom->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($avant);
        $racine = $ok ? $dom->documentElement?->localName : null;
        if ($racine !== 'urlset' && $racine !== 'sitemapindex') {
            return null;
        }

        $hote = strtolower((string) parse_url($urlDuSitemap, PHP_URL_HOST));
        $urls = [];
        foreach ($dom->getElementsByTagNameNS('*', 'loc') as $loc) {
            $u = trim($loc->textContent);
            if (! LecturePageAccueil::urlValide($u) || strtolower((string) parse_url($u, PHP_URL_HOST)) !== $hote) {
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
