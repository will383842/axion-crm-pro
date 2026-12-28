<?php

namespace App\Crm\Collecte\Moteur;

use App\Crm\Collecte\AgentCollecte;
use App\Crm\Presse\FluxBorne;
use App\Crm\Presse\LecturePageAccueil;
use App\Services\Http\SsrfGuard;
use Closure;
use Illuminate\Support\Facades\Http;

/**
 * V1-37 — la seule porte réseau du moteur de recettes, pour UN site.
 *
 * À chaque connexion ET à chaque redirection : URL lisible (`LecturePageAccueil::urlValide`), hôte = le domaine
 * du site ou un sous-domaine, DNS résolu par `SsrfGuard::verifier` (privées, bouclage, lien local, métadonnées,
 * IPv4 et IPv6 refusées) puis IP ÉPINGLÉE sur la connexion (pas de second DNS). Corps borné (`FluxBorne` +
 * `LecturePageAccueil::corps`), budget de temps TOTAL, robots.txt lu une fois PAR ORIGINE (schéma, hôte, port) et jugé
 * par `robotsAutorise`, à chaque connexion et à chaque redirection. robots.txt en 401/403/429 : arrêt `robots_acces` ;
 * Crawl-delay au-delà de `CRAWL_DELAY_MAX` : arrêt `robots_delai`.
 */
final class Transport
{
    public const CORPS_MAX = LecturePageAccueil::CORPS_MAX;

    private const SAUTS_MAX = 3;

    private const TYPES = ['html' => ['html'], 'json' => ['json'], 'xml' => ['xml', 'gzip'], 'texte' => ['']];

    /** @var array<string, array{txt: string, motif: ?string, delai: float}> robots.txt par origine */
    private array $robots = [];

    private bool $robotsIllisible = false;

    /** @var (Closure(string): ?string)|null appelé avant CHAQUE connexion (robots.txt, redirections comprises) ; rend un motif d'arrêt */
    private ?Closure $avant = null;

    private float $limite;

    /** @var Closure(): float */
    private Closure $horloge;

    /** @var Closure(string, list<int>): array{ok: bool, reason: ?string, ip: ?string} */
    private Closure $garde;

    /**
     * @param  (Closure(): float)|null  $horloge  secondes (remplaçable en test)
     * @param  (Closure(string, list<int>): array{ok: bool, reason: ?string, ip: ?string})|null  $garde  défaut : `SsrfGuard::verifier`
     */
    public function __construct(
        private readonly string $domaine,
        int $budgetSecondes = 900,
        private readonly int $timeout = 10,
        ?Closure $horloge = null,
        ?Closure $garde = null,
    ) {
        $this->horloge = $horloge ?? static fn (): float => microtime(true);
        $this->garde = $garde ?? static fn (string $u, array $p): array => SsrfGuard::verifier($u, array_values(array_map('intval', $p)));
        $this->limite = ($this->horloge)() + max(1, $budgetSecondes);
    }

    /** L'hôte de l'URL est-il le site ou l'un de ses sous-domaines ? */
    public static function dansLeSite(string $url, string $domaine): bool
    {
        if (! LecturePageAccueil::urlValide($url)) {
            return false;
        }
        $hote = strtolower((string) parse_url($url, PHP_URL_HOST));
        $domaine = strtolower($domaine);

        return $domaine !== '' && ($hote === $domaine || str_ends_with($hote, '.' . $domaine));
    }

    /** Le Crawl-delay (secondes) déjà connu pour l'origine de l'URL ; null tant que son robots.txt n'est pas lu. */
    public function crawlDelayConnu(string $url): ?float
    {
        return ($this->robots[LecturePageAccueil::origine($url)] ?? null)['delai'] ?? null;
    }

    /** Secondes de budget restantes. */
    public function reste(): float
    {
        return max(0.0, $this->limite - ($this->horloge)());
    }

    /**
     * Un GET, robots.txt respecté. `refus` non nul : rien d'utilisable (hors_site, ssrf:…, robots, budget,
     * trop_gros, type, redirections, injoignable, robots_acces, robots_delai, arret:…). Un code 4xx/5xx est rendu tel
     * quel (le rythme en juge). `$avant` est appelé avant chaque connexion réelle : un motif non nul l'interdit.
     *
     * @param  'html'|'json'|'xml'|'texte'  $type
     * @param  (Closure(string): ?string)|null  $avant
     * @return array{code: int, corps: string, finale: string, refus: ?string, entetes: array<string, string>}
     */
    public function obtenir(string $url, string $type = 'html', ?Closure $avant = null): array
    {
        $this->avant = $avant;
        try {
            if (! self::dansLeSite($url, $this->domaine)) {
                return self::refus('hors_site', $url);
            }
            $motif = $type === 'texte' ? null : $this->refusRobots($url);

            return $motif !== null ? self::refus($motif, $url) : $this->get($url, $type);
        } finally {
            $this->avant = null;
        }
    }

    /** @return array{code: int, corps: string, finale: string, refus: ?string, entetes: array<string, string>} */
    private function get(string $url, string $type): array
    {
        $courante = $url;
        for ($saut = 0; $saut <= self::SAUTS_MAX; $saut++) {
            if (! self::dansLeSite($courante, $this->domaine)) {
                return self::refus('hors_site', $courante);
            }
            $v = ($this->garde)($courante, LecturePageAccueil::PORTS);
            if (! $v['ok']) {
                return self::refus('ssrf:' . $v['reason'], $courante);
            }
            if ($saut > 0 && $type !== 'texte' && ($motif = $this->refusRobots($courante)) !== null) {
                return self::refus($motif, $courante);
            }
            $reste = $this->limite - ($this->horloge)();
            if ($reste < 1) {
                return self::refus('budget', $courante);
            }
            if ($this->avant !== null && ($motif = ($this->avant)($courante)) !== null) {
                return self::refus('arret:' . $motif, $courante);
            }
            // Le rythme vient peut-être d'attendre : le budget est relu. Jamais 0, qui voudrait dire « sans limite ».
            $reste = max(1.0, $this->limite - ($this->horloge)());
            [$flux, $id] = FluxBorne::ouvrir(self::CORPS_MAX);
            try {
                try {
                    $r = Http::timeout((int) min($this->timeout, $reste))->connectTimeout(3)
                        ->withHeaders(['User-Agent' => AgentCollecte::userAgent(), 'Accept-Encoding' => 'gzip, deflate'])
                        ->withOptions(['allow_redirects' => false, 'decode_content' => false, 'sink' => $flux] + SsrfGuard::optionsEpinglage($courante, $v['ip']))
                        ->get($courante);
                } catch (\Throwable) {
                    return self::refus(FluxBorne::depasse($id) ? 'trop_gros' : 'injoignable', $courante);
                }
                if ($r->status() >= 300 && $r->status() < 400 && $r->header('Location') !== '') {
                    $courante = LecturePageAccueil::resoudre($courante, $r->header('Location')) ?? '';

                    continue;
                }
                $psr = $r->toPsrResponse();
                $gros = FluxBorne::depasse($id) || LecturePageAccueil::tropGros($psr, self::CORPS_MAX);
                $corps = $gros ? null : LecturePageAccueil::corps($psr, self::CORPS_MAX, $gros);
                if ($corps === null || LecturePageAccueil::coupee($psr) || ($type === 'texte' && ($r->status() === 206 || LecturePageAccueil::videSansRaison($psr)))) {
                    return self::refus($gros ? 'trop_gros' : 'illisible', $courante);
                }
            } finally {
                // B1 (25/12/2026) : le corps EST ce tampon. Le libérer avant de l'avoir lu rendait toutes les pages vides, robots.txt compris.
                FluxBorne::liberer($id);
            }
            $entetes = ['content-type' => strtolower($r->header('Content-Type')), 'cf-mitigated' => strtolower($r->header('cf-mitigated'))];
            $typeOk = $r->status() >= 400 || $entetes['content-type'] === '';
            $attendus = self::TYPES[$type];
            if ($type === 'xml' && str_ends_with(strtolower((string) parse_url($courante, PHP_URL_PATH)), '.gz')) {
                $attendus[] = 'octet-stream'; // un sitemap .gz est souvent servi ainsi
            }
            foreach ($attendus as $attendu) {
                $typeOk = $typeOk || str_contains($entetes['content-type'], $attendu);
            }

            return ['code' => $r->status(), 'corps' => $typeOk ? $corps : '', 'finale' => $courante, 'refus' => $typeOk ? null : 'type', 'entetes' => $entetes];
        }

        return self::refus('redirections', $courante);
    }

    /** Un robots.txt n'a pas pu être lu : le refus « robots » vient alors d'une panne du site, pas d'une interdiction. */
    public function robotsIllisible(): bool
    {
        return $this->robotsIllisible;
    }

    /** Motif de refus de l'URL d'après le robots.txt de SON origine (null : permis). */
    private function refusRobots(string $url): ?string
    {
        $i = $this->robotsTxt($url);

        return $i['motif'] ?? (LecturePageAccueil::robotsAutorise($i['txt'], AgentCollecte::jetonRobots(), LecturePageAccueil::cheminRobots($url))['autorise'] ? null : 'robots');
    }

    /**
     * robots.txt de l'origine de l'URL (une lecture par origine) : 404 et autres 4xx = tout permis ; 401, 403, 429 =
     * arrêt `robots_acces` ; illisible, coupé, vide sans raison ou 5xx = tout interdit ; Crawl-delay trop long = arrêt `robots_delai`.
     *
     * @return array{txt: string, motif: ?string, delai: float}
     */
    private function robotsTxt(string $url): array
    {
        $origine = LecturePageAccueil::origine($url);
        if (isset($this->robots[$origine])) {
            return $this->robots[$origine];
        }
        $r = $this->get($origine . '/robots.txt', 'texte');
        if ($r['refus'] === 'budget' || str_starts_with((string) $r['refus'], 'arret:')) {
            return ['txt' => '', 'motif' => $r['refus'], 'delai' => 0.0]; // pas de mise en cache : l'arrêt est celui du rythme
        }
        $motif = null;
        $txt = "User-agent: *\nDisallow: /";
        $this->robotsIllisible = $this->robotsIllisible || $r['refus'] !== null || $r['code'] >= 500;
        if ($r['refus'] === null && in_array($r['code'], [401, 403, 429], true)) {
            $motif = 'robots_acces';
        } elseif ($r['refus'] === null && $r['code'] >= 400 && $r['code'] < 500) {
            $txt = '';
        } elseif ($r['refus'] === null && $r['code'] >= 200 && $r['code'] < 300) {
            $txt = $r['corps'];
        }
        $delai = LecturePageAccueil::robotsAutorise($txt, AgentCollecte::jetonRobots(), '/')['delai'];
        if ($motif === null && $delai > LecturePageAccueil::CRAWL_DELAY_MAX) {
            $motif = 'robots_delai';
        }

        return $this->robots[$origine] = ['txt' => $txt, 'motif' => $motif, 'delai' => $delai];
    }

    /** @return array{code: int, corps: string, finale: string, refus: string, entetes: array<string, string>} */
    private static function refus(string $motif, string $url): array
    {
        return ['code' => 0, 'corps' => '', 'finale' => $url, 'refus' => $motif, 'entetes' => []];
    }
}
