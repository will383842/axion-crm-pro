<?php

namespace App\Crm\Presse;

use App\Crm\Collecte\AgentCollecte;
use App\Crm\Collecte\RegleRobots;
use App\Services\Http\SsrfGuard;
use GuzzleHttp\Handler\CurlMultiHandler;
use GuzzleHttp\Promise\Utils;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Http\Client\Promises\LazyPromise;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\ResponseInterface;

/**
 * LIRE LA PAGE D'UN MÉDIA — poliment, et sans se faire déborder (chantier F,
 * 2026-10-01 ; durci après la relecture A09 de #270).
 *
 * La page lue est l'URL du média TELLE QU'ELLE EST STOCKÉE, chemin compris
 * (`france.tv/france-5/c-dans-l-air/`, `actu.fr/lyon`) : l'accueil d'un
 * groupe ne dit rien de l'émission ou de l'édition locale qu'il héberge.
 *
 * Pour un paquet d'URL :
 *
 *   1. `robots.txt` de chaque ORIGINE (schéma + hôte + port), une requête par
 *      origine. Chaque URL n'est lue que si `robots.txt` autorise SON chemin
 *      pour notre agent (`AgentCollecte::jetonRobots`) ou pour `*` — correspondance la plus
 *      longue, `Allow` gagnant à égalité (RFC 9309). robots.txt absent (4xx) :
 *      autorisé ; serveur en erreur (5xx), robots.txt illisible ou trop gros,
 *      ou `Crawl-delay` supérieur à `CRAWL_DELAY_MAX` s : interdit (prudence).
 *   2. les pages autorisées, par TOURS : à chaque tour, au plus UNE page par
 *      origine, et un délai par domaine (`$delaiMs`, 1 s par défaut, ou le
 *      `Crawl-delay` s'il est plus long) avant chaque tour. Un domaine n'est
 *      donc jamais interrogé deux fois à la fois.
 *
 * À tout instant : `$concurrence` requêtes au plus, UNE par site (domaine
 * enregistrable) et `PAR_ADRESSE` par adresse de serveur (hébergeur partagé).
 * Au-delà de `CALME` requêtes à la fois, un délai dépassé ne dit pas si le site
 * est muet ou si c'est nous qui allons trop vite : ces requêtes sont refaites
 * UNE fois, à `CALME` à la fois, et seule cette seconde réponse compte.
 *
 * Chaque requête :
 *   - User-Agent IDENTIFIABLE (`AgentCollecte::userAgent`) ; ports 80 et 443 seulement ;
 *   - garde SSRF (`SsrfGuard::verifier`, IPv4 ET IPv6, toutes les adresses A
 *     et AAAA) et IP vérifiée ÉPINGLÉE sur la connexion (CURLOPT_RESOLVE) —
 *     curl ne résout pas le nom une seconde fois (rebinding) ;
 *   - redirections suivies À LA MAIN (3 au plus), chaque saut revérifié et
 *     épinglé de nouveau ;
 *   - en-têtes jugés DÈS leur arrivée (`on_headers`) : Content-Length au-delà
 *     du plafond, ou type autre que HTML pour une page → transfert coupé ;
 *   - corps écrit dans un `FluxBorne` : le transfert est INTERROMPU au premier
 *     octet au-delà de `CORPS_MAX` / `ROBOTS_MAX` ; rien n'est gardé au-delà ;
 *   - décompression automatique COUPÉE (`decode_content` faux) : gzip et
 *     deflate sont décompressés ici, morceau par morceau, et la lecture est
 *     abandonnée dès que la taille DÉCOMPRESSÉE dépasse le plafond (bombe
 *     gzip) ; tout autre encodage (br…) est refusé.
 *   Une page refusée pour ces raisons est `illisible` : la fiche est classée
 *   par son nom et MARQUÉE, donc sautée à la relance — jamais relue en boucle.
 *
 * Rien n'est gardé : la page est réduite en mémoire à quelques zones de texte
 * (`extraire`) que `ClassementMedia` réduit à son tour à des étiquettes, et
 * `SiteMedia` à un oui / non (le site porte-t-il le nom du média ?). Aucun
 * texte, aucune adresse, aucun nom ne sort de cette classe vers la base.
 */
final class LecturePageAccueil
{
    public const CRAWL_DELAY_MAX = 10.0;

    /** Plafond d'une page, en octets reçus ET en octets décompressés. */
    public const CORPS_MAX = 1_500_000;

    public const ROBOTS_MAX = 500_000;

    /** @var list<int> */
    public const PORTS = [80, 443];

    private const REDIRECTIONS_MAX = 3;

    /** Requêtes à la fois vers UNE même adresse de serveur, tous sites confondus. */
    public const PAR_ADRESSE = 2;

    /** Requêtes à la fois sous lesquelles un délai dépassé est la réponse du site ; au-delà, la requête est refaite à ce rythme. */
    public const CALME = 6;

    /** Une adresse vérifiée (et épinglée) sert aux requêtes du même hôte pendant ce temps. */
    private const VERIFICATION_SECONDES = 60;

    private const VERIFICATIONS_MAX = 2000;

    /** Morceau d'entrée de la décompression : 1 Kio ne peut donner qu'environ 1 Mio. */
    private const MORCEAU_DECOMPRESSION = 1024;

    /** Bornes des zones gardées en mémoire (caractères). */
    /** Mots hors liens au moins pour qu'un <article> compte comme preuve de média. */
    public const MOTS_ARTICLE = 8;

    private const BORNES = ['titre' => 4000, 'menu' => 8000, 'texte' => 20000, 'identite' => 2000, 'corps' => 12000];

    public const STATUT_LU = 'site';

    public const STATUT_ROBOTS = 'robots-interdit';

    public const STATUT_INJOIGNABLE = 'injoignable';

    public const STATUT_ILLISIBLE = 'illisible';

    /** Corps (reçu ou décompressé) au-delà de `CORPS_MAX`, ou `Content-Length` annoncé au-delà. */
    public const STATUT_TROP_GROS = 'trop-gros';

    /** Redirection vers un AUTRE hôte (V1-18, sur demande) : à relire par `lire()`, robots.txt du nouvel hôte compris. */
    public const STATUT_AUTRE_SITE = 'redirige_autre_site';

    /**
     * `cause` d'une adresse PAS LUE pour une raison passagère (rien n'est su de la page) ; absente quand la réponse vaut jugement (404,
     * interdit par robots.txt, adresse refusée par la garde SSRF, certificat invalide).
     */
    public const CAUSE_DNS = 'dns';

    public const CAUSE_RESEAU = 'reseau';

    public const CAUSE_SERVEUR = 'serveur';

    public const CAUSE_ROBOTS = 'robots-illisible';

    /** Origines dont le robots.txt est gardé en mémoire, au plus. */
    private const ROBOTS_CACHE_MAX = 500;

    /** Un robots.txt plus gros n'est pas gardé (relu au besoin) : mémoire bornée à ~16 Mo. */
    private const ROBOTS_CACHE_OCTETS = 32_768;

    /** Durée de vie d'un robots.txt gardé en mémoire (RFC 9309 : 24 h au plus). */
    private const ROBOTS_CACHE_SECONDES = 86_400;

    /** @var callable(int): void */
    private $dormir;

    /** @var array<string, array{statut: ?string, cause: ?string, contenu: string, delai: float, lu_a: int}> origine → robots.txt jugé */
    private array $robots = [];

    /** @var array<string, array{v: array{ok: bool, reason: ?string, ip: ?string}, le: int}> origine → garde SSRF jugée */
    private array $verifications = [];

    /** @var array{requetes: int, delais_depasses: int, relues: int, secondes_noms: float, secondes_reseau: float} */
    private array $mesures = ['requetes' => 0, 'delais_depasses' => 0, 'relues' => 0, 'secondes_noms' => 0.0, 'secondes_reseau' => 0.0];

    /**
     * @param  callable(int): void|null  $dormir  attente en millisecondes (remplaçable en test)
     */
    public function __construct(
        private int $concurrence = 4,
        private readonly int $timeout = 6,
        private readonly int $delaiMs = 1000,
        ?callable $dormir = null,
    ) {
        $this->dormir = $dormir ?? static function (int $ms): void {
            if ($ms > 0) {
                usleep($ms * 1000);
            }
        };
    }

    /** Change le nombre de requêtes à la fois (le frein de la vérification des sites). */
    public function regler(int $concurrence): void
    {
        $this->concurrence = max(1, $concurrence);
    }

    /**
     * Depuis la création du lecteur : requêtes parties (relectures comprises), délais dépassés à la première lecture, relectures, secondes passées à résoudre les noms et à attendre le réseau.
     *
     * @return array{requetes: int, delais_depasses: int, relues: int, secondes_noms: float, secondes_reseau: float}
     */
    public function mesures(): array
    {
        return $this->mesures;
    }

    /**
     * L'URL à lire pour un site tel que la base le stocke (`exemple.fr`,
     * `http://www.exemple.fr/lyon/`…) : schéma, hôte en minuscules, port s'il
     * est explicite, CHEMIN et requête gardés, fragment retiré. Null si elle
     * n'est pas lisible (schéma, hôte, port hors 80/443).
     */
    public static function cible(?string $site): ?string
    {
        $site = trim((string) $site);
        if ($site === '') {
            return null;
        }
        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $site) !== 1) {
            $site = 'https://' . ltrim($site, '/');
        }
        $parts = parse_url($site);
        if ($parts === false) {
            return null;
        }
        $schema = strtolower($parts['scheme'] ?? '');
        $hote = strtolower($parts['host'] ?? '');
        if (! in_array($schema, ['http', 'https'], true) || $hote === '' || ! str_contains($hote, '.')
            || preg_match('/^[a-z0-9.-]+$/', $hote) !== 1) {
            return null;
        }
        $port = $parts['port'] ?? null;
        if ($port !== null && ! in_array($port, self::PORTS, true)) {
            return null;
        }
        $chemin = $parts['path'] ?? '';
        if ($chemin === '' || $chemin[0] !== '/') {
            $chemin = '/' . $chemin;
        }
        if (preg_match('/\s/', $chemin) === 1) {
            return null;
        }
        $requete = isset($parts['query']) && $parts['query'] !== '' ? '?' . $parts['query'] : '';

        return $schema . '://' . $hote . ($port !== null ? ':' . $port : '') . $chemin . $requete;
    }

    /** L'origine `schéma://hôte[:port]` d'une URL rendue par `cible()`. */
    public static function origine(string $url): string
    {
        $schema = (string) parse_url($url, PHP_URL_SCHEME);
        $hote = (string) parse_url($url, PHP_URL_HOST);
        $port = parse_url($url, PHP_URL_PORT);

        return $schema . '://' . $hote . (is_int($port) ? ':' . $port : '');
    }

    /**
     * L'URL est-elle lisible : schéma http(s), hôte NON VIDE fait de lettres,
     * chiffres, points et tirets (au moins un point), port 80 / 443, et
     * acceptée par Guzzle ? Sinon aucune requête n'est faite.
     */
    public static function urlValide(string $url): bool
    {
        $parts = parse_url($url);
        if ($parts === false) {
            return false;
        }
        $hote = strtolower((string) ($parts['host'] ?? ''));
        if (! in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
            || $hote === '' || ! str_contains($hote, '.') || preg_match('/^[a-z0-9.-]+$/', $hote) !== 1
            || (isset($parts['port']) && ! in_array($parts['port'], self::PORTS, true))) {
            return false;
        }
        // IP décimale (2130706433), octale (0177.0.0.1), hexadécimale (0x7f.0.0.1)
        // ou courte (127.1) : un nom de domaine n'a jamais de dernier segment
        // numérique, et les bibliothèques réseau les lisent comme des IPv4. Seule
        // la forme canonique (a.b.c.d) passe ici : la garde SSRF la juge.
        $dernier = substr($hote, (int) strrpos('.' . $hote, '.'));
        if (preg_match('/^(0x[0-9a-f]*|[0-9]+)$/', $dernier) === 1 && filter_var($hote, FILTER_VALIDATE_IP) === false) {
            return false;
        }
        try {
            return (new Uri($url))->getHost() !== '';
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * L'URL d'un saut de redirection (`Location` résolu sur l'URL courante),
     * ou null si elle est invalide (hôte vide, schéma ou port refusé,
     * `Location` illisible) — jamais d'exception.
     */
    public static function resoudre(string $base, string $location): ?string
    {
        try {
            $suivante = (string) UriResolver::resolve(new Uri($base), new Uri(trim($location)));
        } catch (\Throwable) {
            return null;
        }

        return self::urlValide($suivante) ? $suivante : null;
    }

    /** Le chemin (et la requête, même vide : « /liste? ») qu'évalue robots.txt pour une URL. */
    public static function cheminRobots(string $url): string
    {
        $chemin = (string) (parse_url($url, PHP_URL_PATH) ?? '/');
        $requete = parse_url($url, PHP_URL_QUERY);

        return ($chemin === '' ? '/' : $chemin) . (is_string($requete) ? '?' . $requete : '');
    }

    /**
     * Lit les URL données (dédoublonnées), sorties de `cible()`.
     *
     * `$avecCorps` : la page lue n'est PAS réduite en zones (`extraire`) ; son
     * corps décompressé (≤ `CORPS_MAX`) est rendu tel quel sous `corps`, pour
     * un appelant qui n'en tire qu'un oui / non (SIREN présent ?) et ne le
     * garde pas (`crm:entreprises:verifier-sites`).
     *
     * `$xml` (V1-18) : la cible est un sitemap XML (ou un flux texte), pas une
     * page HTML : le type XML est accepté au lieu d'être refusé, et le corps
     * est rendu tel quel (comme `$avecCorps`). robots.txt, garde SSRF, plafonds
     * et délai restent EXACTEMENT les mêmes.
     *
     * `$arretAutreSite` (V1-18) : une redirection vers un AUTRE hôte n'est pas
     * suivie ; la cible rend `redirige_autre_site` et `redirection` (l'adresse),
     * que l'appelant relance par `lire()` pour juger le robots.txt du nouvel hôte.
     * (Ne vaut que pour une page ou un sitemap, pas pour robots.txt lui-même.)
     *
     * `$reduire` (avec `$avecCorps`) : appelée sur chaque page lue dès son
     * arrivée (corps, adresse d'arrivée) ; ce qu'elle rend est sous `reduit`,
     * `corps` est vide. Un grand paquet ne garde alors jamais ses pages ensemble.
     *
     * @param  list<string>  $cibles
     * @param  (\Closure(string, string): array<string, mixed>)|null  $reduire
     * @return array<string, array{reduit?: array<string, mixed>, statut: string, zones: array<string, string>, structure: array{articles: int, dates: int, articles_texte?: int, dates_texte?: int}, code?: int, finale?: string, corps?: string, redirection?: string, cause?: string}>
     */
    public function lire(array $cibles, bool $avecCorps = false, bool $xml = false, bool $arretAutreSite = false, ?\Closure $reduire = null): array
    {
        $parOrigine = [];
        $resultats = [];
        foreach (array_values(array_unique($cibles)) as $cible) {
            // Hôte vide ou invalide : rien n'est demandé, pas même robots.txt.
            if (! self::urlValide($cible)) {
                $resultats[$cible] = self::echec(self::STATUT_ILLISIBLE);

                continue;
            }
            $parOrigine[self::origine($cible)][] = $cible;
        }
        $origines = array_keys($parOrigine);

        // ── 1. robots.txt, une requête par origine ─────────────────────────
        $juges = $this->robotsDe($origines);
        // Le délai court à partir de la FIN de la dernière requête (robots.txt
        // compris), jamais de son début : mesurer au début raccourcirait
        // l'attente de la durée de la requête elle-même.
        $finRobots = hrtime(true);
        $attenteMs = $this->delaiMs;
        $files = [];
        foreach ($origines as $origine) {
            foreach ($parOrigine[$origine] as $cible) {
                if (($refus = self::refusRobots($juges[$origine], $cible)) !== null) {
                    $resultats[$cible] = self::echec($refus, $juges[$origine]['cause']);
                } else {
                    $files[$origine][] = $cible;
                    $attenteMs = max($attenteMs, (int) ceil($juges[$origine]['delai'] * 1000));
                }
            }
        }

        // ── 2. les pages, par tours : une page par origine et par tour ──────
        // Premier tour : on retranche seulement le temps déjà passé depuis la
        // fin de robots.txt. Les tours suivants attendent le délai en entier
        // (avant, la valeur réduite était réutilisée à chaque tour).
        $ecoule = (int) ((hrtime(true) - $finRobots) / 1_000_000);
        $attente = max(0, $attenteMs - $ecoule);
        while ($files !== []) {
            ($this->dormir)($attente);
            $attente = $attenteMs;
            $tour = [];
            foreach (array_keys($files) as $origine) {
                $tour[] = (string) array_shift($files[$origine]);
                if ($files[$origine] === []) {
                    unset($files[$origine]);
                }
            }
            $pages = $this->recuperer($tour, self::CORPS_MAX, true, $xml, $arretAutreSite, $reduire);
            foreach ($tour as $i => $cible) {
                $p = $pages[$i];
                if ($p['statut'] === self::STATUT_AUTRE_SITE) {
                    $resultats[$cible] = self::echec(self::STATUT_AUTRE_SITE) + ['redirection' => $p['url'] ?? ''];
                } elseif ($p['statut'] !== self::STATUT_LU) {
                    // `trop-gros` n'est distingué que pour un sitemap ; une page trop
                    // grosse reste `illisible` (statut déjà compté et testé).
                    $resultats[$cible] = self::echec($p['statut'] === self::STATUT_TROP_GROS && ! $xml ? self::STATUT_ILLISIBLE : $p['statut'], $p['cause'] ?? null);
                } elseif ($p['code'] < 200 || $p['code'] >= 300) {
                    $resultats[$cible] = self::echec(self::STATUT_INJOIGNABLE, $p['code'] >= 500 || in_array($p['code'], [408, 429], true) ? self::CAUSE_SERVEUR : null);
                } else {
                    // `code` (2xx ici) et `finale` (l'URL d'arrivée après les
                    // redirections) : `SiteMedia` exige que l'arrivée soit le
                    // même domaine que l'adresse essayée.
                    $resultats[$cible] = ['statut' => self::STATUT_LU]
                        + ($avecCorps || $xml ? self::echec(self::STATUT_LU) + ['corps' => $p['corps']] : self::extraire($p['corps']))
                        + ['code' => $p['code'], 'finale' => $p['url'] ?? $cible]
                        + (isset($p['reduit']) ? ['reduit' => $p['reduit']] : []);
                }
            }
            $attente = $attenteMs;
        }

        return $resultats;
    }

    /**
     * Le robots.txt jugé de chaque origine, une requête par origine.
     *
     * @param  list<string>  $origines
     * @return array<string, array{statut: ?string, cause: ?string, contenu: string, delai: float, lu_a: int}>
     */
    private function robotsDe(array $origines): array
    {
        // Gardé en mémoire pour la vie du lecteur (`ROBOTS_CACHE_MAX` origines,
        // contenus de `ROBOTS_CACHE_OCTETS` au plus) : un second appel sur la
        // même origine (mentions légales après l'accueil) ne le redemande pas.
        $maintenant = time();
        $juges = array_filter(
            array_intersect_key($this->robots, array_flip($origines)),
            static fn (array $j): bool => $maintenant - $j['lu_a'] < self::ROBOTS_CACHE_SECONDES,
        );
        $aDemander = array_values(array_filter($origines, static fn (string $o): bool => ! isset($juges[$o])));
        $robots = $aDemander === [] ? [] : $this->recuperer(array_map(static fn (string $o): string => $o . '/robots.txt', $aDemander), self::ROBOTS_MAX, false);
        if (count($this->robots) + count($aDemander) > self::ROBOTS_CACHE_MAX) {
            $this->robots = [];
        }
        foreach ($aDemander as $i => $origine) {
            $r = $robots[$i];
            $statutOrigine = null;
            $cause = null;
            $contenu = '';
            if ($r['statut'] === self::STATUT_INJOIGNABLE) {
                $statutOrigine = self::STATUT_INJOIGNABLE;
                $cause = $r['cause'] ?? null;
            } elseif ($r['statut'] === self::STATUT_ILLISIBLE || $r['statut'] === self::STATUT_TROP_GROS || $r['code'] >= 500) {
                $statutOrigine = self::STATUT_ROBOTS;
                $cause = self::CAUSE_ROBOTS;
            } elseif ($r['code'] >= 200 && $r['code'] < 300) {
                $contenu = $r['corps'];
            }
            $delai = $statutOrigine === null ? self::robotsAutorise($contenu, AgentCollecte::jetonRobots(), '/')['delai'] : 0.0;
            if ($delai > self::CRAWL_DELAY_MAX) {
                $statutOrigine = self::STATUT_ROBOTS;
            }
            $juges[$origine] = ['statut' => $statutOrigine, 'cause' => $cause, 'contenu' => $contenu, 'delai' => $delai, 'lu_a' => $maintenant];
            if (strlen($contenu) <= self::ROBOTS_CACHE_OCTETS) {
                $this->robots[$origine] = $juges[$origine];
            }
        }

        return $juges;
    }

    /**
     * Pourquoi robots.txt (jugé) interdit cette adresse, ou null.
     *
     * @param  array{statut: ?string, cause: ?string, contenu: string, delai: float, lu_a: int}  $juge
     */
    private static function refusRobots(array $juge, string $url): ?string
    {
        return $juge['statut'] ?? (self::robotsAutorise($juge['contenu'], AgentCollecte::jetonRobots(), self::cheminRobots($url))['autorise'] ? null : self::STATUT_ROBOTS);
    }

    /**
     * GET concurrents (au plus `$concurrence` à la fois), redirections suivies
     * à la main, chaque saut vérifié et épinglé. Rend, dans l'ordre donné :
     * `site` (lu : code et corps décompressé, plafonné), `illisible` (trop
     * gros, type refusé, encodage inconnu) ou `injoignable`.
     *
     * @param  list<string>  $urls
     * @param  (\Closure(string, string): array<string, mixed>)|null  $reduire
     * @return array<int, array{statut: string, code: int, corps: string, url?: string, cause?: string, reduit?: array<string, mixed>}>
     */
    private function recuperer(array $urls, int $max, bool $html, bool $xml = false, bool $arretAutreSite = false, ?\Closure $reduire = null): array
    {
        $sorties = [];
        $courantes = $urls;
        $sauts = array_fill_keys(array_keys($urls), 0);
        while ($courantes !== []) {
            $lot = [];
            foreach ($courantes as $i => $url) {
                $v = $this->verifier($url);
                if (! $v['ok']) {
                    $sorties[$i] = ['statut' => self::STATUT_INJOIGNABLE, 'code' => 0, 'corps' => '']
                        + ($v['reason'] === 'dns_no_records' ? ['cause' => self::CAUSE_DNS] : []);

                    continue;
                }
                $lot[$i] = ['url' => $url, 'ip' => $v['ip']];
            }
            if ($lot === []) {
                break;
            }

            $suivantes = [];
            foreach ($this->envoyer($lot, $max, $html, $xml) as [$i, $r, $depasse, $refus]) {
                $l = $lot[$i];
                if ($depasse || $refus !== null) {
                    $sorties[$i] = ['statut' => $depasse ? self::STATUT_TROP_GROS : $refus, 'code' => 0, 'corps' => ''];
                } elseif (! $r instanceof Response) {
                    // Certificat refusé (curl 51, 60) : c'est la réponse du site, pas une panne.
                    $certificat = $r instanceof \Throwable && preg_match('/cURL error (?:51|60)\b/', $r->getMessage()) === 1;
                    $sorties[$i] = ['statut' => self::STATUT_INJOIGNABLE, 'code' => 0, 'corps' => ''] + ($certificat ? [] : ['cause' => self::CAUSE_RESEAU]);
                } elseif ($r->status() >= 300 && $r->status() < 400 && $r->header('Location') !== '') {
                    if ($sauts[$i] >= self::REDIRECTIONS_MAX) {
                        $sorties[$i] = ['statut' => self::STATUT_INJOIGNABLE, 'code' => 0, 'corps' => ''];
                    } else {
                        // Un serveur peut renvoyer un `Location` INVALIDE
                        // (« http:///robots.txt », hôte vide) : `new Uri()`
                        // lève alors une exception qui arrêtait tout le lot
                        // (production, 2026-10-01). Saut refusé = illisible.
                        $suivante = self::resoudre($l['url'], $r->header('Location'));
                        if ($suivante === null) {
                            $sorties[$i] = ['statut' => self::STATUT_ILLISIBLE, 'code' => 0, 'corps' => ''];
                        } elseif ($arretAutreSite && $html && strtolower((string) parse_url($suivante, PHP_URL_HOST)) !== strtolower((string) parse_url($l['url'], PHP_URL_HOST))) {
                            // Autre hôte : son robots.txt n'est pas lu ici, l'appelant relance.
                            $sorties[$i] = ['statut' => self::STATUT_AUTRE_SITE, 'code' => 0, 'corps' => '', 'url' => $suivante];
                        } else {
                            $sauts[$i]++;
                            $suivantes[$i] = $suivante;
                        }
                    }
                } elseif (! self::entetesAcceptables($r->toPsrResponse(), $max, $html, $xml)) {
                    $sorties[$i] = ['statut' => self::STATUT_ILLISIBLE, 'code' => 0, 'corps' => ''];
                } else {
                    $gros = false;
                    $corps = self::corps($r->toPsrResponse(), $max, $gros);
                    // robots.txt coupé ou vide sans raison : jamais une autorisation. Un transfert interrompu rend ici une réponse
                    // ordinaire (Laravel, requêtes groupées) : seule l'erreur de curl le dit.
                    $interrompu = (int) ($r->transferStats?->getHandlerErrorData() ?? 0) !== 0;
                    $douteux = ! $html && ! $xml && ($interrompu || $r->status() === 206 || self::coupee($r->toPsrResponse()) || self::videSansRaison($r->toPsrResponse()));
                    $sorties[$i] = $corps === null || $douteux
                        ? ['statut' => $gros ? self::STATUT_TROP_GROS : self::STATUT_ILLISIBLE, 'code' => 0, 'corps' => '']
                        : ['statut' => self::STATUT_LU, 'code' => $r->status(), 'corps' => $corps, 'url' => $l['url']];
                    if ($sorties[$i]['statut'] === self::STATUT_LU && ! $r->successful()) {
                        $sorties[$i]['corps'] = ''; // page d'erreur : son code suffit
                    } elseif ($sorties[$i]['statut'] === self::STATUT_LU && $reduire !== null) {
                        $sorties[$i] = ['corps' => '', 'reduit' => $reduire((string) $corps, $l['url'])] + $sorties[$i];
                    }
                }
            }
            // Page ou sitemap : le robots.txt de l'ARRIVÉE est jugé avant chaque saut (robots.txt lui-même se suit librement).
            $juges = $suivantes === [] || (! $html && ! $xml) ? [] : $this->robotsDe(array_values(array_unique(array_map(self::origine(...), $suivantes))));
            foreach ($juges === [] ? [] : $suivantes as $i => $url) {
                $juge = $juges[self::origine($url)];
                if (($refusSaut = self::refusRobots($juge, $url)) !== null) {
                    $sorties[$i] = ['statut' => $refusSaut, 'code' => 0, 'corps' => ''] + ($juge['cause'] === null ? [] : ['cause' => $juge['cause']]);
                    unset($suivantes[$i]);
                }
            }
            $courantes = $suivantes;
        }
        ksort($sorties);

        return $sorties;
    }

    /**
     * Envoie les requêtes du lot : `$concurrence` à la fois, une par site et `PAR_ADRESSE` par adresse. Celle dont le site ou l'adresse est
     * pris attend son tour sans retenir les autres. Rend chaque réponse dès son arrivée (une réponse à la fois en mémoire). Au-delà de
     * `CALME`, les délais dépassés sont gardés pour la fin, puis refaits une fois à ce rythme, après le délai par domaine.
     *
     * @param  array<int, array{url: string, ip: ?string}>  $lot
     * @return \Generator<int, array{int, mixed, bool, ?string}> [rang, réponse ou exception, trop gros, refus aux en-têtes]
     */
    private function envoyer(array $lot, int $max, bool $html, bool $xml): \Generator
    {
        $transport = new CurlMultiHandler(['select_timeout' => 0.05]);
        $attente = $lot;
        $encours = [];
        $sites = [];
        $adresses = [];
        $arrivees = [];
        $refus = [];
        $timeout = max(1, $this->timeout);
        $aRelire = [];
        $limite = max(1, $this->concurrence);
        $relecture = $limite <= self::CALME;

        while ($attente !== [] || $encours !== [] || $aRelire !== []) {
            if ($attente === [] && $encours === []) {
                $relecture = true;
                $limite = self::CALME;
                $attente = $aRelire;
                $aRelire = [];
                $this->mesures['relues'] += count($attente);
                $pause = $this->delaiMs;
                foreach ($attente as $l) {
                    $pause = max($pause, (int) ceil(($this->robots[self::origine($l['url'])]['delai'] ?? 0.0) * 1000));
                }
                ($this->dormir)($pause);
            }
            foreach ($attente as $i => $l) {
                if (count($encours) >= $limite) {
                    break;
                }
                $hote = (string) parse_url($l['url'], PHP_URL_HOST);
                $site = SiteMedia::domaineEnregistrable($hote);
                $adresse = $l['ip'] ?? $hote;
                if (isset($sites[$site]) || ($adresses[$adresse] ?? 0) >= self::PAR_ADRESSE) {
                    continue;
                }
                unset($attente[$i]);
                $sites[$site] = true;
                $adresses[$adresse] = ($adresses[$adresse] ?? 0) + 1;
                [$ressource, $id] = FluxBorne::ouvrir($max);
                $encours[$i] = ['site' => $site, 'adresse' => $adresse, 'flux' => $id, 'promesse' => null];
                $this->mesures['requetes']++;
                $arrivee = static function (mixed $r) use ($i, &$arrivees): void {
                    $arrivees[$i] = $r;
                };
                try {
                    /** @var LazyPromise $promesse */
                    $promesse = Http::setHandler($transport)->async()
                        ->timeout($timeout)
                        ->connectTimeout(min(3, $timeout))
                        ->withOptions([
                            'allow_redirects' => false,
                            'decode_content' => false,
                            'sink' => $ressource,
                            'on_headers' => static function (ResponseInterface $r) use ($i, $max, $html, $xml, &$refus): void {
                                if (! self::entetesAcceptables($r, $max, $html, $xml)) {
                                    $refus[$i] = self::tropGros($r, $max) ? self::STATUT_TROP_GROS : self::STATUT_ILLISIBLE;

                                    throw new \RuntimeException('Réponse refusée dès les en-têtes.');
                                }
                            },
                        ] + SsrfGuard::optionsEpinglage($l['url'], $l['ip']))
                        ->withHeaders([
                            'User-Agent' => AgentCollecte::userAgent(),
                            'Accept' => $xml ? 'application/xml,text/xml;q=0.9,application/gzip;q=0.8' : ($html ? 'text/html,application/xhtml+xml;q=0.9' : 'text/plain,*/*;q=0.1'),
                            'Accept-Encoding' => 'gzip, deflate',
                        ])
                        ->get($l['url']);
                    $encours[$i]['promesse'] = $promesse->buildPromise()->then($arrivee, $arrivee);
                } catch (\Throwable $e) {
                    $arrivees[$i] = $e;
                }
            }

            $debut = hrtime(true);
            Utils::queue()->run();
            if ($arrivees === []) {
                $transport->tick();
                Utils::queue()->run();
            }
            $this->mesures['secondes_reseau'] += (hrtime(true) - $debut) / 1e9;

            foreach ($arrivees as $i => $r) {
                unset($arrivees[$i]);
                $e = $encours[$i];
                unset($encours[$i], $sites[$e['site']]);
                $adresses[$e['adresse']]--;
                // cURL 28 : délai dépassé (connexion ou lecture).
                if ($r instanceof \Throwable && str_contains($r->getMessage(), 'cURL error 28')) {
                    if (! $relecture) {
                        $this->mesures['delais_depasses']++;
                        $aRelire[$i] = $lot[$i];
                        FluxBorne::liberer($e['flux']);

                        continue;
                    }
                    $this->mesures['delais_depasses'] += $this->concurrence <= self::CALME ? 1 : 0;
                }
                try {
                    yield [$i, $r, FluxBorne::depasse($e['flux']), $refus[$i] ?? null];
                } finally {
                    FluxBorne::liberer($e['flux']);
                }
            }
        }
    }

    /**
     * La garde SSRF, jugée une fois par origine pour quelques secondes : la page suit son robots.txt sur la même adresse vérifiée, sans
     * redemander les noms.
     *
     * @return array{ok: bool, reason: ?string, ip: ?string}
     */
    private function verifier(string $url): array
    {
        $origine = self::origine($url);
        $connu = $this->verifications[$origine] ?? null;
        if ($connu !== null && time() - $connu['le'] < self::VERIFICATION_SECONDES) {
            return $connu['v'];
        }
        $debut = hrtime(true);
        $v = SsrfGuard::verifier($url, self::PORTS);
        $this->mesures['secondes_noms'] += (hrtime(true) - $debut) / 1e9;
        if (count($this->verifications) >= self::VERIFICATIONS_MAX) {
            $this->verifications = [];
        }
        $this->verifications[$origine] = ['v' => $v, 'le' => time()];

        return $v;
    }

    /**
     * Les en-têtes suffisent-ils à refuser ? Content-Length au-delà du plafond ;
     * pour une page, un type déclaré qui n'est pas du HTML. (Les redirections
     * passent : elles n'ont pas de corps utile.)
     */
    public static function entetesAcceptables(ResponseInterface $r, int $max, bool $html, bool $xml = false): bool
    {
        $code = $r->getStatusCode();
        if ($code >= 300 && $code < 400) {
            return true;
        }
        $longueur = $r->getHeaderLine('Content-Length');
        if ($longueur !== '' && ctype_digit($longueur) && (int) $longueur > $max) {
            return false;
        }
        $type = strtolower($r->getHeaderLine('Content-Type'));

        if ($xml) {
            // Sitemap : XML ou archive gzip (.xml.gz) ; ni HTML ni texte brut.
            return $code >= 400 || $type === '' || str_contains($type, 'xml') || str_contains($type, 'gzip');
        }

        return ! $html || $code >= 400 || $type === '' || str_contains($type, 'html');
    }

    /** Le `Content-Length` annoncé dépasse-t-il le plafond ? */
    public static function tropGros(ResponseInterface $r, int $max): bool
    {
        $longueur = $r->getHeaderLine('Content-Length');

        return $longueur !== '' && ctype_digit($longueur) && (int) $longueur > $max;
    }

    /**
     * Le corps reçu, lu au plus `$max` octets, puis décompressé au plus `$max`
     * octets (gzip, deflate). Null : trop gros (`$tropGros` passe à vrai), ou
     * encodage refusé.
     */
    public static function corps(ResponseInterface $r, int $max, ?bool &$tropGros = null): ?string
    {
        $flux = $r->getBody();
        if ($flux->isSeekable()) {
            $flux->rewind();
        }
        $brut = '';
        while (! $flux->eof()) {
            $morceau = $flux->read(65536);
            if ($morceau === '') {
                break;
            }
            $brut .= $morceau;
            if (strlen($brut) > $max) {
                $tropGros = true;

                return null;
            }
        }

        $encodage = strtolower(trim($r->getHeaderLine('Content-Encoding')));
        if ($encodage === '' || $encodage === 'identity') {
            return $brut;
        }
        $mode = match ($encodage) {
            'gzip', 'x-gzip' => ZLIB_ENCODING_GZIP,
            'deflate' => ZLIB_ENCODING_DEFLATE,
            default => null,
        };
        if ($mode === null) {
            return null;
        }

        $sortie = self::decompresser($brut, $mode, $max);
        $tropGros = $sortie === null && self::decompresserTropGros($brut, $mode, $max);

        return $sortie;
    }

    /**
     * La réponse (2xx) est-elle arrivée incomplète ? Moins d'octets que la taille annoncée, ou un flux compressé sans sa fin ou en plusieurs membres.
     * Une réponse simple, sans taille annoncée et fermée par le serveur, ne permet pas de le savoir.
     */
    public static function coupee(ResponseInterface $r): bool
    {
        if ($r->getStatusCode() < 200 || $r->getStatusCode() >= 300) {
            return false;
        }
        $recu = (string) $r->getBody();
        $annonce = $r->getHeaderLine('Content-Length');
        if (ctype_digit($annonce) && strlen($recu) < (int) $annonce) {
            return true;
        }
        $mode = match (strtolower(trim($r->getHeaderLine('Content-Encoding')))) {
            'gzip', 'x-gzip' => ZLIB_ENCODING_GZIP,
            'deflate' => ZLIB_ENCODING_DEFLATE,
            default => null,
        };
        $contexte = $mode === null || $recu === '' ? false : @inflate_init($mode);
        if ($contexte === false) {
            return false;
        }
        $lus = 0;
        foreach (str_split($recu, self::MORCEAU_DECOMPRESSION) as $morceau) {
            if (@inflate_add($contexte, $morceau) === false) {
                return true;
            }
            $lus += strlen($morceau);
            if (inflate_get_status($contexte) === ZLIB_STREAM_END) {
                break;
            }
        }

        // Flux sans fin, ou suivi d'autre chose (plusieurs membres : seul le premier est lu).
        return inflate_get_status($contexte) !== ZLIB_STREAM_END || $lus < strlen($recu) || inflate_get_read_len($contexte) < $lus;
    }

    /** Un corps vide que rien n'annonce vide (ni taille 0, ni découpage, ni 204, ni HTTP/2) : peut-être coupé avant le premier octet. */
    public static function videSansRaison(ResponseInterface $r): bool
    {
        return $r->getStatusCode() === 200 && (string) $r->getBody() === '' && str_starts_with($r->getProtocolVersion(), '1')
            && $r->getHeaderLine('Content-Length') !== '0' && ! $r->hasHeader('Transfer-Encoding');
    }

    /** Une décompression refusée l'est-elle pour la taille (et non un flux corrompu) ? */
    private static function decompresserTropGros(string $brut, int $mode, int $max): bool
    {
        $contexte = @inflate_init($mode);
        if ($contexte === false) {
            return false;
        }
        $total = 0;
        for ($i = 0, $n = strlen($brut); $i < $n; $i += self::MORCEAU_DECOMPRESSION) {
            $m = @inflate_add($contexte, substr($brut, $i, self::MORCEAU_DECOMPRESSION), ZLIB_SYNC_FLUSH);
            if ($m === false) {
                return false;
            }
            $total += strlen($m);
            if ($total > $max) {
                return true;
            }
        }

        return false;
    }

    /** Décompression morceau par morceau, abandonnée au-delà de `$max` octets. */
    public static function decompresser(string $brut, int $mode, int $max): ?string
    {
        $contexte = @inflate_init($mode);
        if ($contexte === false) {
            return null;
        }
        $sortie = '';
        $longueur = strlen($brut);
        for ($i = 0; $i < $longueur; $i += self::MORCEAU_DECOMPRESSION) {
            $morceau = @inflate_add($contexte, substr($brut, $i, self::MORCEAU_DECOMPRESSION), ZLIB_SYNC_FLUSH);
            if ($morceau === false) {
                return null;
            }
            $sortie .= $morceau;
            if (strlen($sortie) > $max) {
                return null;
            }
        }

        return $sortie;
    }

    /** @return array{statut: string, zones: array<string, string>, structure: array{articles: int, dates: int, articles_texte?: int, dates_texte?: int}, cause?: string} */
    private static function echec(string $statut, ?string $cause = null): array
    {
        return ['statut' => $statut, 'zones' => [], 'structure' => ['articles' => 0, 'dates' => 0]] + ($cause === null ? [] : ['cause' => $cause]);
    }

    /**
     * robots.txt autorise-t-il `$chemin` pour l'agent ? Voir `RegleRobots`.
     *
     * @return array{autorise: bool, delai: float}
     */
    public static function robotsAutorise(string $contenu, string $agent, string $chemin): array
    {
        return RegleRobots::juger($contenu, $agent, $chemin);
    }

    /**
     * Réduit une page HTML aux zones lues par `ClassementMedia` (titre, menu,
     * texte), à la zone `identite` lue par `SiteMedia` et à deux compteurs de
     * structure. Rien d'autre n'est gardé.
     *
     * @return array{zones: array<string, string>, structure: array{articles: int, dates: int, articles_texte?: int, dates_texte?: int}}
     */
    public static function extraire(string $html): array
    {
        if (! mb_check_encoding($html, 'UTF-8')) {
            $html = (string) mb_convert_encoding($html, 'UTF-8', 'Windows-1252');
        }
        $dom = new \DOMDocument;
        $avant = libxml_use_internal_errors(true);
        $ok = $html !== '' && $dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($avant);
        if (! $ok) {
            return ['zones' => [], 'structure' => ['articles' => 0, 'dates' => 0]];
        }
        $xp = new \DOMXPath($dom);

        $minuscule = "translate(@%s, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz')";
        $titre = array_merge(
            self::textes($xp, '//title', 2),
            self::textes($xp, '//meta[' . sprintf($minuscule, 'name') . "='description' or "
                . sprintf($minuscule, 'property') . " = 'og:description' or "
                . sprintf($minuscule, 'property') . " = 'og:title' or "
                . sprintf($minuscule, 'property') . " = 'og:site_name']/@content", 6),
            self::textes($xp, '//h1', 5),
        );
        // L'IDENTITÉ de la page (`SiteMedia::correspond`) : ce que le site dit
        // de lui-même — titre, og:site_name, og:title, h1 ; jamais la méta
        // description, qui peut citer n'importe quoi.
        $identite = array_merge(
            self::textes($xp, '//title', 2),
            self::textes($xp, '//meta[' . sprintf($minuscule, 'property') . " = 'og:site_name' or "
                . sprintf($minuscule, 'property') . " = 'og:title']/@content", 4),
            self::textes($xp, '//h1', 5),
        );
        $menu = array_merge(
            self::textes($xp, "//nav//a | //header//a | //*[@role='navigation']//a", 80),
            self::textes($xp, '//h2', 30),
        );
        $texte = array_merge(
            self::textes($xp, '//p', 40, 400),
            self::textes($xp, '//h3', 30),
        );

        // Le CORPS HORS LIENS (`SiteMedia::preuveMedia`) : le texte des
        // paragraphes sans celui de leurs liens — une page de parking peut
        // aligner cent liens sponsorisés « Actualités », elle n'écrit rien.
        $corps = [];
        $paragraphes = $xp->query('//p');
        foreach ($paragraphes === false ? [] : $paragraphes as $p) {
            if (count($corps) >= 40) {
                break;
            }
            if (! $p instanceof \DOMNode) {
                continue;
            }
            $morceaux = $xp->query('.//text()[not(ancestor::a)]', $p);
            $t = '';
            foreach ($morceaux === false ? [] : $morceaux as $n) {
                $t .= ' ' . $n->nodeValue;
            }
            $t = trim((string) preg_replace('/\s+/u', ' ', $t));
            if ($t !== '') {
                $corps[] = mb_substr($t, 0, 400);
            }
        }

        $motifDate = '/\b\d{1,2}(?:er)?\s+(?:janvier|f[ée]vrier|mars|avril|mai|juin|juillet|ao[uû]t|septembre|octobre|novembre|d[ée]cembre)\s+\d{4}\b|\b\d{1,2}\/\d{1,2}\/\d{4}\b|\b\d{4}-\d{2}-\d{2}\b/iu';
        $dates = (int) preg_match_all($motifDate, implode(' ', $texte));
        $time = $xp->query('//time');
        $articles = $xp->query('//article');

        // Structure HORS LIENS (`SiteMedia::preuveMedia`) : des dates écrites
        // hors liens (« Offre 01/10/2026 » en lien ne compte pas) et des
        // <article> qui portent au moins `MOTS_ARTICLE` mots hors liens.
        $timeHorsLiens = $xp->query('//time[not(ancestor::a)]');
        $datesTexte = max(
            (int) preg_match_all($motifDate, implode(' ', $corps)),
            $timeHorsLiens === false ? 0 : $timeHorsLiens->length,
        );
        $articlesTexte = 0;
        foreach ($articles === false ? [] : $articles as $article) {
            if (! $article instanceof \DOMNode) {
                continue;
            }
            $morceaux = $xp->query('.//text()[not(ancestor::a)]', $article);
            $t = '';
            foreach ($morceaux === false ? [] : $morceaux as $n) {
                $t .= ' ' . $n->nodeValue;
            }
            if (count(preg_split('/[^\p{L}\p{N}]+/u', $t, -1, PREG_SPLIT_NO_EMPTY) ?: []) >= self::MOTS_ARTICLE) {
                $articlesTexte++;
            }
        }

        return [
            'zones' => [
                'titre' => mb_substr(implode(' . ', $titre), 0, self::BORNES['titre']),
                'menu' => mb_substr(implode(' . ', $menu), 0, self::BORNES['menu']),
                'texte' => mb_substr(implode(' . ', $texte), 0, self::BORNES['texte']),
                'identite' => mb_substr(implode(' . ', $identite), 0, self::BORNES['identite']),
                'corps' => mb_substr(implode(' . ', $corps), 0, self::BORNES['corps']),
            ],
            'structure' => [
                'articles' => $articles === false ? 0 : $articles->length,
                'dates' => max($dates, $time === false ? 0 : $time->length),
                'articles_texte' => $articlesTexte,
                'dates_texte' => $datesTexte,
            ],
        ];
    }

    /** @return list<string> */
    private static function textes(\DOMXPath $xp, string $requete, int $max, int $longueur = 200): array
    {
        $noeuds = $xp->query($requete);
        if ($noeuds === false) {
            return [];
        }
        $sortie = [];
        foreach ($noeuds as $noeud) {
            if (count($sortie) >= $max) {
                break;
            }
            $t = trim((string) preg_replace('/\s+/u', ' ', (string) $noeud->nodeValue));
            if ($t !== '') {
                $sortie[] = mb_substr($t, 0, $longueur);
            }
        }

        return $sortie;
    }
}
