<?php

namespace App\Crm\Collecte\Moteur;

use App\Crm\Collecte\LecteurHonnete;
use App\Crm\Collecte\Recette\RegexSure;
use App\Crm\Presse\LecturePageAccueil;
use Closure;

/**
 * V1-37 — trouve les fiches d'un site selon `decouverte` d'une recette `recette.v2` validée :
 *   - sitemap : `urlset` ou `sitemapindex` (lu par `LecteurHonnete::analyserSitemap`, sans entité externe) ;
 *   - pagination : `modele` avec `{n}`, de 1 à `max_pages`, arrêt sur page vide si demandé ;
 *   - listes : page de départ → pages par ville (même chemin) → liens de fiches (`filtre_url`) ;
 *   - api_json : `depart` (avec `{n}` si paginé), les éléments de la première liste trouvée.
 * Toute requête passe par le `Rythme` puis le `Transport` (domaine, SSRF, taille, budget) ; un arrêt du rythme
 * arrête la découverte avec son motif.
 *
 * `incomplet` (V3-10) : la liste des fiches peut être partielle (page illisible, robots, maximum atteint) ; l'appelant ne doit
 * alors conclure à aucune disparition.
 *
 * Reprise : `etat` dit où la lecture de la liste s'est arrêtée (temps épuisé, plage fermée) ; rendu tel quel au lancement suivant, il la
 * fait repartir de là, sans relire une page de liste. Il ne porte que des adresses de pages, jamais les éléments d'une API.
 *
 * @phpstan-type EtatListe array{urls: list<string>, file: list<string>, position: int, incomplet: ?string, fini: bool}
 */
final class Decouverte
{
    public const URLS_MAX = 5000;

    private const SITEMAPS_MAX = 20;

    private const LISTES_MAX = 300;

    /** Temps de calcul (filtre_url, liens) par page, en nanosecondes : borne le total des regex. */
    private const BUDGET_PAGE_NS = 1_500_000_000;

    /** @var array<string, true> */
    private array $urls = [];

    /** @var list<array<array-key, mixed>> */
    private array $elements = [];

    private int $pages = 0;

    /** @var list<string> pages de liste connues (sitemaps, villes), dans l'ordre de lecture */
    private array $file = [];

    /** Prochaine page de liste à lire : numéro de page, ou rang dans `$file`. */
    private int $position = 0;

    private ?string $arret = null;

    private ?string $incomplet = null;

    /** @var Closure(): int */
    private Closure $horloge;

    /** @param (Closure(): int)|null $horloge nanosecondes (remplaçable en test) */
    public function __construct(private readonly Transport $transport, private readonly Rythme $rythme, private readonly string $domaine, ?Closure $horloge = null)
    {
        $this->horloge = $horloge ?? static fn (): int => hrtime(true);
    }

    /**
     * @param  array<string, mixed>  $d  `decouverte` de la recette
     * @param  EtatListe|null  $etat  rendu par le lancement précédent du même passage
     * @return array{urls: list<string>, elements: list<array<array-key, mixed>>, pages: int, arret: ?string, incomplet: ?string, etat: EtatListe}
     */
    public function decouvrir(array $d, ?array $etat = null): array
    {
        $this->urls = array_fill_keys($etat['urls'] ?? [], true);
        $this->file = $etat['file'] ?? [];
        $this->position = $etat['position'] ?? 0;
        $this->elements = [];
        $this->pages = 0;
        $this->arret = null;
        $this->incomplet = $etat['incomplet'] ?? null;
        $filtre = is_string($d['filtre_url'] ?? null) ? $d['filtre_url'] : null;
        $depart = is_string($d['depart'] ?? null) ? $d['depart'] : '';
        $p = is_array($d['pagination'] ?? null) ? $d['pagination'] : [];
        $max = max(1, min(1000, is_int($p['max_pages'] ?? null) ? $p['max_pages'] : 1));
        $arretSiVide = ($p['arret_si_vide'] ?? true) === true;

        match (($etat['fini'] ?? false) ? null : $d['mode'] ?? null) {
            'sitemap' => $this->sitemap($depart, $filtre),
            'pagination' => $this->numerotees((string) ($p['modele'] ?? ''), $max, $arretSiVide, fn (string $html, string $url): int => $this->liens($html, $url, $filtre)),
            'listes' => $this->listes($depart, $filtre),
            'api_json' => str_contains($depart, '{n}')
                ? $this->numerotees($depart, $max, $arretSiVide, fn (string $corps): int => $this->json($corps), 'json')
                : $this->numerotees($depart, 1, false, fn (string $corps): int => $this->json($corps), 'json'),
            default => null,
        };

        $urls = array_map(strval(...), array_keys($this->urls));

        return ['urls' => $urls, 'elements' => $this->elements, 'pages' => $this->pages, 'arret' => $this->arret, 'incomplet' => $this->incomplet,
            'etat' => ['urls' => $urls, 'file' => $this->file, 'position' => $this->position, 'incomplet' => $this->incomplet, 'fini' => $this->arret === null]];
    }

    /**
     * @param  'html'|'json'|'xml'  $type
     * @param  bool  $finPermise  une page absente (404, 410) marque alors la fin normale d'une pagination
     */
    private function lire(string $url, string $type, bool $finPermise = false): ?string
    {
        if ($this->arret !== null) {
            return null;
        }
        $r = $this->rythme->lire($this->transport, $url, $type);
        $this->pages++;
        if (str_starts_with((string) $r['refus'], 'arret:') || $this->rythme->etat()['arret'] !== null) {
            $this->arret = $this->rythme->etat()['arret'] ?? substr((string) $r['refus'], 6);

            return null;
        }

        if ($r['refus'] === null && $r['code'] >= 200 && $r['code'] < 300) {
            return $r['corps'];
        }
        if (! ($finPermise && $r['refus'] === null && in_array($r['code'], [404, 410], true))) {
            $this->incomplet ??= $r['refus'] === 'robots' ? 'robots' : 'page_illisible';
        }

        return null;
    }

    private function sitemap(string $depart, ?string $filtre): void
    {
        $file = $this->file === [] ? [$depart] : $this->file;
        $vus = array_fill_keys($file, true);
        for ($i = $this->position; $i < count($file) && $i < self::SITEMAPS_MAX; $i++) {
            $corps = $this->lire($file[$i], 'xml');
            if ($this->arret !== null) {
                return; // page non lue : la reprise repart d'elle
            }
            if (is_string($corps) && str_starts_with($corps, "\x1f\x8b")) {
                $corps = LecturePageAccueil::decompresser($corps, ZLIB_ENCODING_GZIP, Transport::CORPS_MAX);
            }
            $s = $corps === null ? null : LecteurHonnete::analyserSitemap($corps, $file[$i], $this->domaine);
            if ($s === null) {
                $this->incomplet ??= 'page_illisible';
            }
            $index = $s !== null && $s['index'];
            $fin = ($this->horloge)() + self::BUDGET_PAGE_NS;
            foreach ($s === null ? [] : $s['urls'] as $u) {
                if (($this->horloge)() > $fin) {
                    $this->incomplet ??= 'budget_calcul';
                    break;
                }
                if (! $index) {
                    $this->garder($u, $filtre);
                } elseif (! isset($vus[$u]) && count($file) < self::SITEMAPS_MAX && Transport::dansLeSite($u, $this->domaine)) {
                    $vus[$u] = true;
                    $file[] = $u;
                } elseif (! isset($vus[$u])) {
                    $this->incomplet ??= 'sitemaps_max';
                }
            }
            $this->file = $file;
            $this->position = $i + 1;
        }
    }

    /**
     * @param  callable(string, string): int  $lire  rend le nombre d'éléments nouveaux de la page
     * @param  'html'|'json'  $type
     */
    private function numerotees(string $modele, int $max, bool $arretSiVide, callable $lire, string $type = 'html'): void
    {
        for ($n = max(1, $this->position); $n <= $max && count($this->urls) + count($this->elements) < self::URLS_MAX; $n++) {
            $url = str_replace('{n}', (string) $n, $modele);
            $corps = $this->lire($url, $type, $n > 1);
            if ($this->arret !== null) {
                return;
            }
            $this->position = $n + 1;
            $nouveaux = $corps === null ? 0 : $lire($corps, $url);
            if ($nouveaux === 0 && ($arretSiVide || $corps === null)) {
                return;
            }
        }
        // Sortie par le maximum alors que la dernière page donnait encore des fiches : il peut en rester.
        if (($nouveaux ?? 0) > 0 && str_contains($modele, '{n}')) {
            $this->incomplet ??= 'max_pages';
        }
    }

    /** Pages par ville : liens du même site sous le chemin de départ, puis fiches sur chacune d'elles. */
    private function listes(string $depart, ?string $filtre): void
    {
        if ($this->file === []) {
            $html = $this->lire($depart, 'html');
            if ($html === null) {
                return;
            }
            $villes = [];
            $this->liens($html, $depart, $filtre, $villes);
            if (count($villes ?? []) > self::LISTES_MAX) {
                $this->incomplet ??= 'listes_max';
            }
            $this->file = array_map(strval(...), array_slice(array_keys($villes ?? []), 0, self::LISTES_MAX));
        }
        for ($i = $this->position; $i < count($this->file); $i++) {
            $page = $this->lire($this->file[$i], 'html');
            if ($this->arret !== null) {
                return;
            }
            $page === null || $this->liens($page, $this->file[$i], $filtre);
            $this->position = $i + 1;
        }
    }

    /**
     * Garde les liens de fiches de la page ; `$listes` reçoit (mode listes) les autres liens sous le chemin de départ.
     *
     * @param  array<string, true>|null  $listes
     */
    private function liens(string $html, string $base, ?string $filtre, ?array &$listes = null): int
    {
        $avant = count($this->urls);
        $fin = ($this->horloge)() + self::BUDGET_PAGE_NS;
        $dom = new \DOMDocument;
        $erreurs = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($erreurs);
        $prefixe = rtrim((string) parse_url($base, PHP_URL_PATH), '/') . '/';
        $n = 0;
        foreach ((new \DOMXPath($dom))->query('//a/@href') ?: [] as $href) {
            if (++$n > 20_000 || ($this->horloge)() > $fin) {
                $this->incomplet ??= 'budget_calcul';
                break;
            }
            $u = LecturePageAccueil::resoudre($base, substr(trim((string) $href->nodeValue), 0, 2000));
            $u = $u === null ? null : (string) preg_replace('/#.*$/', '', $u);
            if ($u === null || ! Transport::dansLeSite($u, $this->domaine)) {
                continue;
            }
            if (! $this->garder($u, $filtre) && $listes !== null && $u !== $base && str_starts_with((string) parse_url($u, PHP_URL_PATH), $prefixe)) {
                $listes[$u] = true;
            }
        }

        return count($this->urls) - $avant;
    }

    private function garder(string $url, ?string $filtre): bool
    {
        if (! Transport::dansLeSite($url, $this->domaine)) {
            return false;
        }
        if (count($this->urls) >= self::URLS_MAX) {
            $this->incomplet ??= 'urls_max';

            return false;
        }
        if ($filtre !== null && RegexSure::executer($filtre, $url)['valeur'] === null) {
            return false;
        }
        $this->urls[$url] = true;

        return true;
    }

    private function json(string $corps): int
    {
        $donnees = json_decode($corps, true, 64);
        if (! is_array($donnees)) {
            $this->incomplet ??= 'page_illisible';
        }
        $liste = is_array($donnees) && array_is_list($donnees) ? $donnees : null;
        foreach (is_array($donnees) && $liste === null ? $donnees : [] as $v) {
            if (is_array($v) && array_is_list($v)) {
                $liste = $v;
                break;
            }
        }
        $avant = count($this->elements);
        if (count($liste ?? []) > self::URLS_MAX - $avant) {
            $this->incomplet ??= 'urls_max';
        }
        foreach (array_slice($liste ?? [], 0, self::URLS_MAX - $avant) as $e) {
            is_array($e) && $this->elements[] = $e;
        }

        return count($this->elements) - $avant;
    }
}
