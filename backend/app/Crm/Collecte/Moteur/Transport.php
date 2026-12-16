<?php

namespace App\Crm\Collecte\Moteur;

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
 * `LecturePageAccueil::corps`), budget de temps TOTAL, robots.txt lu une fois et jugé par `robotsAutorise`.
 */
final class Transport
{
    public const CORPS_MAX = LecturePageAccueil::CORPS_MAX;

    private const SAUTS_MAX = 3;

    private const TYPES = ['html' => ['html'], 'json' => ['json'], 'xml' => ['xml', 'gzip'], 'texte' => ['']];

    private ?string $robots = null;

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

    /** Le Crawl-delay (secondes) de robots.txt pour notre agent. */
    public function crawlDelay(string $url): float
    {
        return LecturePageAccueil::robotsAutorise($this->robotsTxt($url), LecturePageAccueil::AGENT_ROBOTS, '/')['delai'];
    }

    /**
     * Un GET, robots.txt respecté. `refus` non nul : rien d'utilisable (hors_site, ssrf:…, robots, budget,
     * trop_gros, type, redirections, injoignable). Un code 4xx/5xx est rendu tel quel (le rythme en juge).
     *
     * @param  'html'|'json'|'xml'|'texte'  $type
     * @return array{code: int, corps: string, finale: string, refus: ?string, entetes: array<string, string>}
     */
    public function obtenir(string $url, string $type = 'html'): array
    {
        if (! self::dansLeSite($url, $this->domaine)) {
            return self::refus('hors_site', $url);
        }
        if ($type !== 'texte' && ! LecturePageAccueil::robotsAutorise($this->robotsTxt($url), LecturePageAccueil::AGENT_ROBOTS, LecturePageAccueil::cheminRobots($url))['autorise']) {
            return self::refus('robots', $url);
        }

        return $this->get($url, $type);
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
            $reste = $this->limite - ($this->horloge)();
            if ($reste < 1) {
                return self::refus('budget', $courante);
            }
            [$flux, $id] = FluxBorne::ouvrir(self::CORPS_MAX);
            try {
                $r = Http::timeout((int) min($this->timeout, $reste))->connectTimeout(3)
                    ->withHeaders(['User-Agent' => LecturePageAccueil::USER_AGENT, 'Accept-Encoding' => 'gzip, deflate'])
                    ->withOptions(['allow_redirects' => false, 'decode_content' => false, 'sink' => $flux] + SsrfGuard::optionsEpinglage($courante, $v['ip']))
                    ->get($courante);
                $depasse = FluxBorne::depasse($id);
            } catch (\Throwable) {
                return self::refus(FluxBorne::depasse($id) ? 'trop_gros' : 'injoignable', $courante);
            } finally {
                FluxBorne::liberer($id);
            }
            if ($r->status() >= 300 && $r->status() < 400 && $r->header('Location') !== '') {
                $courante = LecturePageAccueil::resoudre($courante, $r->header('Location')) ?? '';

                continue;
            }
            $psr = $r->toPsrResponse();
            $gros = $depasse || LecturePageAccueil::tropGros($psr, self::CORPS_MAX);
            $corps = $gros ? null : LecturePageAccueil::corps($psr, self::CORPS_MAX, $gros);
            if ($corps === null) {
                return self::refus($gros ? 'trop_gros' : 'illisible', $courante);
            }
            $entetes = ['content-type' => strtolower($r->header('Content-Type')), 'cf-mitigated' => strtolower($r->header('cf-mitigated'))];
            $typeOk = $r->status() >= 400 || $entetes['content-type'] === '';
            foreach (self::TYPES[$type] as $attendu) {
                $typeOk = $typeOk || str_contains($entetes['content-type'], $attendu);
            }

            return ['code' => $r->status(), 'corps' => $typeOk ? $corps : '', 'finale' => $courante, 'refus' => $typeOk ? null : 'type', 'entetes' => $entetes];
        }

        return self::refus('redirections', $courante);
    }

    /** robots.txt du site (une lecture) ; 4xx = tout permis, illisible ou 5xx = tout interdit. */
    private function robotsTxt(string $url): string
    {
        if ($this->robots === null) {
            $r = $this->get(LecturePageAccueil::origine($url) . '/robots.txt', 'texte');
            if ($r['refus'] === null && $r['code'] >= 400 && $r['code'] < 500) {
                $this->robots = '';
            } elseif ($r['refus'] === null && $r['code'] >= 200 && $r['code'] < 300) {
                $this->robots = $r['corps'];
            } else {
                $this->robots = "User-agent: *\nDisallow: /";
            }
        }

        return $this->robots;
    }

    /** @return array{code: int, corps: string, finale: string, refus: string, entetes: array<string, string>} */
    private static function refus(string $motif, string $url): array
    {
        return ['code' => 0, 'corps' => '', 'finale' => $url, 'refus' => $motif, 'entetes' => []];
    }
}
