<?php

namespace App\Crm\Collecte\Recette;

use App\Crm\Collecte\AgentCollecte;
use App\Crm\Collecte\LecteurHonnete;
use App\Crm\Collecte\Moteur\Rythme;
use App\Crm\Collecte\Moteur\Transport;
use App\Crm\Presse\LecturePageAccueil;
use App\Jobs\PassageRecetteJob;
use Closure;

/**
 * V1-43b — DÉTECTION AUTOMATIQUE d'un site : ce qu'il déclare (robots.txt, sitemaps), ce qu'il publie en clair
 * (JSON-LD Person / RealEstateAgent / LocalBusiness, liens `tel:` et `mailto:`), puis un BROUILLON de recette
 * `recette.v2` vérifié par `ValidateurRecette`.
 *
 *   - Toute requête passe par le moteur : `Transport` (domaine du site, anti-SSRF, IP épinglée, taille et temps
 *     bornés, robots.txt par origine) et `Rythme` (délai, plafond, arrêt sur 403/429/défi).
 *   - Au plus 1 robots.txt, 1 page d'accueil, 2 sitemaps et 3 pages d'exemple.
 *   - Le rapport ne contient que des NOMBRES, des types et des adresses de sitemap du site : jamais un téléphone
 *     ni une adresse e-mail lus sur une page. Rien n'est écrit en base.
 */
final class DetectionAuto
{
    public const TYPES = ['Person', 'RealEstateAgent', 'LocalBusiness'];

    private const PAGES_EXEMPLE = 3;

    private const SITEMAPS_MAX = 2;

    /**
     * Pourquoi ce site ne s'analyse pas maintenant, en clair, ou null. Un geste humain, borné, qui respecte robots.txt et les heures du
     * site : aucun interrupteur. Les droits, le verrou de lecture et le plafond du jour se jugent à l'appel.
     */
    public static function refus(\stdClass $site): ?string
    {
        return $site->statut === 'archive' ? 'site archivé' : PassageRecetteJob::refusHoraire($site);
    }

    /**
     * @param  array<string, mixed>  $reglages  réglages du rythme du site
     * @param  (Closure(int): void)|null  $dormir
     * @param  (Closure(string, list<int>): array{ok: bool, reason: ?string, ip: ?string})|null  $garde
     * @param  int  $faitsAujourdhui  requêtes déjà faites aujourd'hui sur ce site (plafond_jour)
     * @param  int|null  $requetes  rempli à la sortie : requêtes faites par cette analyse
     * @return array<string, mixed> `robots`, `sitemaps`, `jsonld`, `liens`, `arret`, `brouillon` (ou null), `erreurs` du validateur
     */
    public function analyser(string $domaine, array $reglages = [], ?Closure $dormir = null, ?Closure $garde = null, int $faitsAujourdhui = 0, ?int &$requetes = null): array
    {
        $transport = new Transport($domaine, 120, 10, null, $garde);
        $rythme = new Rythme(['plafond_passage' => 12] + $reglages, $faitsAujourdhui, $dormir);
        try {
            return $this->lire($domaine, $transport, $rythme);
        } finally {
            $requetes = $rythme->etat()['passage'];
        }
    }

    /** @return array<string, mixed> */
    private function lire(string $domaine, Transport $transport, Rythme $rythme): array
    {
        $origine = 'https://' . $domaine;
        $rapport = [
            'robots' => ['statut' => 'illisible', 'sitemaps_declares' => 0, 'crawl_delay' => null, 'interdit_racine' => false],
            'sitemaps' => [], 'jsonld' => array_fill_keys(self::TYPES, 0), 'liens' => ['tel' => 0, 'mailto' => 0, 'pages' => 0],
            'arret' => null, 'brouillon' => null, 'erreurs' => [],
        ];

        $declares = $this->robots($transport, $rythme, $origine, $domaine, $rapport);
        if ($rapport['robots']['interdit_racine'] === true || $rapport['arret'] !== null) {
            return $rapport;
        }
        $urlsExemple = $this->sitemaps($transport, $rythme, $declares ?: [$origine . '/sitemap.xml'], $domaine, $rapport);
        $pages = [$origine . '/'];
        foreach (self::exemples($urlsExemple) as $u) {
            $pages[] = $u;
        }
        foreach ($pages as $page) {
            $r = $rythme->lire($transport, $page, 'html');
            $rapport['arret'] ??= $rythme->etat()['arret'];
            if ($r['refus'] === null && $r['code'] >= 200 && $r['code'] < 300) {
                $this->page($r['corps'], $rapport);
            } elseif (str_starts_with((string) $r['refus'], 'ssrf:')) {
                break;
            }
            if ($rapport['arret'] !== null) {
                break;
            }
        }
        $rapport['brouillon'] = $this->brouillon($domaine, $rapport, $urlsExemple);
        if ($rapport['brouillon'] !== null) {
            $rapport['erreurs'] = (new ValidateurRecette)->valider($rapport['brouillon'], $domaine, false);
        }

        return $rapport;
    }

    /**
     * @param  array<string, mixed>  $rapport
     * @return list<string> adresses de sitemap déclarées (du site seulement)
     */
    private function robots(Transport $t, Rythme $rythme, string $origine, string $domaine, array &$rapport): array
    {
        $r = $rythme->lire($t, $origine . '/robots.txt', 'texte');
        $rapport['arret'] = $rythme->etat()['arret'];
        if ($r['refus'] !== null || $r['code'] >= 500 || in_array($r['code'], [401, 403, 429], true)) {
            return [];
        }
        if ($r['code'] >= 400) {
            $rapport['robots']['statut'] = 'absent';

            return [];
        }
        $txt = $r['corps'];
        $regles = LecturePageAccueil::robotsAutorise($txt, AgentCollecte::jetonRobots(), '/');
        $declares = [];
        if (preg_match_all('/^\s*sitemap\s*:\s*(\S+)/im', substr($txt, 0, 100_000), $m) > 0) {
            foreach ($m[1] as $u) {
                Transport::dansLeSite($u, $domaine) && $declares[$u] = true;
            }
        }
        $rapport['robots'] = [
            'statut' => 'lu', 'sitemaps_declares' => count($declares), 'crawl_delay' => $regles['delai'] > 0 ? $regles['delai'] : null,
            'interdit_racine' => ! $regles['autorise'],
        ];

        return array_slice(array_keys($declares), 0, self::SITEMAPS_MAX);
    }

    /**
     * @param  list<string>  $adresses
     * @param  array<string, mixed>  $rapport
     * @return list<string> adresses du premier sitemap d'URLs lu
     */
    private function sitemaps(Transport $t, Rythme $rythme, array $adresses, string $domaine, array &$rapport): array
    {
        $exemple = [];
        $file = $adresses;
        for ($i = 0; $i < count($file) && $i < self::SITEMAPS_MAX && $rapport['arret'] === null; $i++) {
            $r = $rythme->lire($t, $file[$i], 'xml');
            $rapport['arret'] = $rythme->etat()['arret'];
            $corps = $r['refus'] === null && $r['code'] >= 200 && $r['code'] < 300 ? $r['corps'] : '';
            if (str_starts_with($corps, "\x1f\x8b")) {
                $corps = (string) LecturePageAccueil::decompresser($corps, ZLIB_ENCODING_GZIP, Transport::CORPS_MAX);
            }
            $s = $corps === '' ? null : LecteurHonnete::analyserSitemap($corps, $file[$i], $domaine);
            if ($s === null) {
                continue;
            }
            $rapport['sitemaps'][] = ['url' => $file[$i], 'index' => $s['index'], 'urls' => count($s['urls'])];
            if ($s['index']) {
                foreach (array_slice($s['urls'], 0, 1) as $enfant) {
                    count($file) < self::SITEMAPS_MAX && Transport::dansLeSite($enfant, $domaine) && $file[] = $enfant;
                }
            } elseif ($exemple === []) {
                $exemple = $s['urls'];
            }
        }

        return $exemple;
    }

    /**
     * Les trois pages d'exemple : de préférence celles du chemin dominant (« /agence/… »).
     *
     * @param  list<string>  $urls
     * @return list<string>
     */
    private static function exemples(array $urls): array
    {
        $motif = self::motifDominant($urls);
        $choisies = $motif === null ? $urls : array_values(array_filter($urls, static fn (string $u): bool => preg_match('~' . str_replace('~', '\~', $motif) . '~D', (string) parse_url($u, PHP_URL_PATH)) === 1));

        return array_slice($choisies, 0, self::PAGES_EXEMPLE);
    }

    /**
     * Motif de `filtre_url` quand au moins la moitié des adresses partagent le même premier segment sous la forme
     * « /segment/quelque-chose » ; sinon null.
     *
     * @param  list<string>  $urls
     */
    private static function motifDominant(array $urls): ?string
    {
        $segments = [];
        foreach ($urls as $u) {
            if (preg_match('~^/([a-z0-9_-]{1,40})/[^/]+/?$~i', (string) parse_url($u, PHP_URL_PATH), $m) === 1) {
                $segments[strtolower($m[1])] = ($segments[strtolower($m[1])] ?? 0) + 1;
            }
        }
        arsort($segments);
        $segment = (string) array_key_first($segments);

        return $segments !== [] && count($urls) <= $segments[$segment] * 2 ? '/' . preg_quote($segment, '/') . '/[^/]+$' : null;
    }

    /** @param array<string, mixed> $rapport */
    private function page(string $html, array &$rapport): void
    {
        $dom = new \DOMDocument;
        $avant = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($avant);
        $xp = new \DOMXPath($dom);
        $rapport['liens']['pages']++;
        foreach (['tel', 'mailto'] as $schema) {
            $rapport['liens'][$schema] += min(50, $xp->query('//a[starts-with(translate(@href, "TELMAIO", "telmaio"), "' . $schema . ':")]')->length ?? 0);
        }
        foreach ($xp->query('//script[@type="application/ld+json"]') ?: [] as $script) {
            $donnees = json_decode(substr((string) $script->nodeValue, 0, 200_000), true, 32);
            foreach (is_array($donnees) ? (array_is_list($donnees) ? $donnees : [$donnees]) : [] as $objet) {
                foreach (is_array($objet) && is_array($objet['@graph'] ?? null) ? $objet['@graph'] : [$objet] as $o) {
                    foreach (is_array($o) ? (array) ($o['@type'] ?? []) : [] as $type) {
                        is_string($type) && in_array($type, self::TYPES, true) && $rapport['jsonld'][$type]++;
                    }
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $rapport
     * @param  list<string>  $urls
     * @return array<string, mixed>|null
     */
    private function brouillon(string $domaine, array $rapport, array $urls): ?array
    {
        if ($rapport['sitemaps'] === [] || $urls === [] && ! $rapport['sitemaps'][0]['index']) {
            return null;
        }
        $ld = array_sum($rapport['jsonld']) > 0;
        $champs = [
            'nom' => array_values(array_filter([$ld ? ['jsonld' => 'name'] : null, ['css' => 'h1']])),
            'telephone' => array_values(array_filter([$ld ? ['jsonld' => 'telephone'] : null, $rapport['liens']['tel'] > 0 ? ['attr' => 'a[href^="tel:"]@href'] : null, ['regex' => '0[1-9](?:[ .]?\d{2}){4}']])),
        ];
        if ($ld || $rapport['liens']['mailto'] > 0) {
            $champs['email'] = array_values(array_filter([$ld ? ['jsonld' => 'email'] : null, $rapport['liens']['mailto'] > 0 ? ['attr' => 'a[href^="mailto:"]@href'] : null]));
        }
        $decouverte = ['mode' => 'sitemap', 'depart' => $rapport['sitemaps'][0]['url']];
        if (($motif = self::motifDominant($urls)) !== null) {
            $decouverte['filtre_url'] = $motif;
        }

        return [
            'format' => 'recette.v2', 'site' => $domaine, 'moteur' => 'http', 'decouverte' => $decouverte,
            'fiche' => ['champs' => $champs], 'controle' => ['champs_attendus' => ['nom', 'telephone'], 'seuil_casse_pct' => 50],
        ];
    }
}
