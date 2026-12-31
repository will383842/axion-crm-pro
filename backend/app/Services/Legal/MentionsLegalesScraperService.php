<?php

namespace App\Services\Legal;

use App\Crm\Collecte\AgentCollecte;
use App\Crm\Emails\AdresseConstruite;
use App\Crm\Identite\CleDePersonne;
use App\Crm\Opposition\GardeCoordonnees;
use App\Crm\Presse\LecturePageAccueil;
use App\Crm\Sites\QuarantaineSite;
use App\Crm\Sites\TraceLectureAdresse;
use App\Models\Company;
use App\Services\Email\EmailConfidenceService;
use App\Services\Email\MxEmailValidator;
use App\Services\Http\SsrfGuard;
use App\Services\Waterfall\EcritureSiInchangee;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Sentry\State\Hub;

/**
 * Scrape la page « Mentions Légales » (ou variantes) d'un site web pour extraire,
 * de façon EXHAUSTIVE (Sprint H17, 2026-07-08) :
 *  - TOUS les emails visibles (plus seulement le 1er), chacun devenant une fiche
 *    contact : dirigeant connu, personne nommée, ou boîte « service »
 *    (commercial@, compta@, rh@…) avec un rôle déduit.
 *  - TOUS les téléphones visibles (format national 0X… et international +33…).
 *  - email contact générique (companies.email_generic) + téléphone principal
 *    (companies.phone) pour rétro-compat.
 *  - La liste COMPLETE des emails/téléphones dans signals.contact_channels
 *    (aucun canal perdu, même s'il ne devient pas une fiche contact).
 *
 * Doctrine « 0 email douteux » : chaque email est validé (MX), les invalides et
 * jetables sont rejetés. 100 % gratuit (HTTP + DNS), aucun crédit consommé.
 *
 * Skip silently pages JS-rendered (< 500 octets de texte parsé).
 */
class MentionsLegalesScraperService
{
    /**
     * Sprint H10 (2026-05-18) — Élargi de 8 à 18 paths.
     * Ordre : pages les plus probables d'avoir email/phone visibles d'abord
     * (contact > mentions légales > a-propos > home). Early exit dès qu'on a
     * accumulé assez de contenu (cf. fetchAnyMentionsLegalesPage()).
     */
    private const PATHS = [
        // 1. Pages contact (les plus fréquentes pour email + tel)
        '/contact',
        '/contact.html',
        '/contactez-nous',
        '/contact-us',
        '/nous-contacter',
        '/contact/',
        // 2. Mentions légales (info juridique + email obligatoire FR)
        '/mentions-legales',
        '/mentions-legales.html',
        '/legal',
        '/imprint',
        '/a-propos/mentions-legales',
        // 3. À propos / équipe (souvent dirigeants + email)
        '/a-propos',
        '/about',
        '/about-us',
        '/equipe',
        '/team',
        // 4. CGV / CGU (souvent email contact en bas)
        '/cgv',
        '/cgu',
        '/conditions-generales',
        // 5. Home page (footer contient souvent email + tel)
        '/',
    ];

    private const HTTP_TIMEOUT_SECONDS = 6;

    /** Timeout d'établissement de connexion (TCP/TLS) — coupe vite les sites morts. */
    private const HTTP_CONNECT_TIMEOUT = 3;

    /** Boîtes techniques inutiles pour la prospection — jamais capturées. */
    private const EMAIL_BLACKLIST_PREFIXES = ['no-reply@', 'noreply@', 'postmaster@', 'abuse@', 'webmaster@'];

    private const MIN_BODY_LENGTH = 500;

    /** Changements d'hôte suivis (chacun relu par robots.txt) au plus. */
    private const SAUTS_AUTRE_SITE_MAX = 3;

    /**
     * Sprint H17 — Déduction du rôle d'une boîte « service » depuis le préfixe
     * (partie avant le @). Ordre significatif : Commercial avant Communication
     * (sinon « commercial » matcherait « comm »). Les mots-clés courts (< 4)
     * exigent une égalité exacte pour éviter les faux positifs (ex. « dg » dans
     * « budget »).
     *
     * @var array<string, array<int, string>>
     */
    public const SERVICE_ROLE_MAP = [
        'Commercial' => ['commercial', 'commerciale', 'sales', 'vente', 'ventes', 'devis'],
        'Comptabilité' => ['compta', 'comptabilite', 'facturation', 'facture', 'billing', 'finance', 'finances'],
        'Ressources humaines' => ['rh', 'recrut', 'recrutement', 'emploi', 'job', 'jobs', 'career', 'careers', 'candidature'],
        'Direction' => ['direction', 'ceo', 'gerance', 'gerant', 'pdg', 'dg', 'president', 'presidente'],
        'Support / SAV' => ['sav', 'support', 'aide', 'help', 'assistance', 'serviceclient', 'service-client'],
        'Communication / Presse' => ['presse', 'press', 'media', 'medias', 'communication', 'comm'],
        'Marketing' => ['marketing', 'mkt', 'digital'],
        'Achats' => ['achat', 'achats', 'purchasing', 'procurement', 'fournisseur', 'fournisseurs'],
        'Contact général' => ['contact', 'info', 'infos', 'information', 'accueil', 'hello', 'bonjour', 'welcome', 'mail', 'societe'],
    ];

    /** Le dernier `scrape()` a lu une adresse opposée ou en rebond dur : elle n'est pas écrite. */
    public bool $adresseEcartee = false;

    /** @var array<string, string> page lue (adresse d'arrivée) => corps, de la dernière lecture d'un site. */
    private array $pagesLues = [];

    public function __construct(
        private readonly ?MxEmailValidator $emailValidator = null,
        private ?LecturePageAccueil $lecteur = null,
    ) {}

    /**
     * Le lecteur honnête (robots.txt, délai, garde SSRF). Par défaut : 1 s entre
     * deux requêtes ; l'attente n'est vécue qu'en production et en préproduction
     * (comme le délai de `fetch()`), l'horloge étant injectable en test.
     */
    private function lecteur(): LecturePageAccueil
    {
        return $this->lecteur ??= new LecturePageAccueil(
            concurrence: 1,
            timeout: self::HTTP_TIMEOUT_SECONDS,
            delaiMs: 1000,
            dormir: static function (int $ms): void {
                if ($ms > 0 && app()->environment('production', 'staging')) {
                    usleep($ms * 1000);
                }
            },
        );
    }

    /**
     * Scrape le site et capture TOUS les emails + téléphones.
     * Retourne true si au moins un canal utile (email ou téléphone) a été trouvé.
     */
    public function scrape(Company $company): bool
    {
        $this->adresseEcartee = false;
        if (! $company->website) {
            return false;
        }

        $body = $this->fetchAnyMentionsLegalesPage($company->website);
        if ($body === null) {
            return false;
        }

        // UN filtre pour tout ce qui suit (contacts, email_generic, phone, contact_channels), relu APRÈS la lecture du site.
        $lues = $this->extractAllUsableEmails($body);
        ['opposee' => $opposee, 'adresses' => $emails, 'numeros' => $phones] = GardeCoordonnees::filtrer(
            (string) $company->workspace_id,
            $lues,
            $this->extractAllPhones($body),
            $company->siren,
            $company->email_generic,
            (int) $company->id,
        );
        $this->adresseEcartee = count($emails) < count($lues);
        if ($opposee) {
            return false;
        }

        $signals = $company->signals ?? [];
        $dirigeants = $signals['legal']['dirigeants'] ?? [];
        if (! is_array($dirigeants)) {
            $dirigeants = [];
        }

        $acceptedEmails = [];   // tous les emails validés (fiches + liste complète)
        $genericEmail = null;   // 1er email « service » → email_generic (rétro-compat)

        foreach ($emails as $email) {
            // Validation MX — on ne garde JAMAIS un email invalide/jetable.
            $emailStatus = 'unknown';
            $validation = null;
            if ($this->emailValidator !== null) {
                $validation = $this->emailValidator->validate($email);
                if (in_array($validation['status'], ['invalid', 'disposable'], true)) {
                    continue;
                }
                $emailStatus = $this->mapMxStatus($validation['status']);
            }

            $class = $this->classifyEmail($email, $dirigeants);
            $this->persistContact($company, $email, $emailStatus, $validation, $class);

            $acceptedEmails[] = $email;
            if ($genericEmail === null && $class['kind'] === 'service') {
                $genericEmail = $email;
            }
        }

        // Fallback email_generic : à défaut de boîte « service », le 1er accepté.
        if ($genericEmail === null && ! empty($acceptedEmails)) {
            $genericEmail = $acceptedEmails[0];
        }

        // Backfill company-level — n'écrase jamais l'existant, ni une saisie arrivée pendant la lecture du site.
        $sansAdresse = ! $company->email_generic;
        EcritureSiInchangee::poser($company, array_filter([
            'email_generic' => $company->email_generic ? null : $genericEmail,
            'phone' => $company->phone ? null : ($phones[0] ?? null),
        ]));

        if ($sansAdresse && $genericEmail !== null && $company->email_generic === $genericEmail) {
            TraceLectureAdresse::oublierOrigine((string) $company->workspace_id, (int) $company->id);
        }

        // Liste COMPLETE conservée — aucun email/téléphone perdu.
        $channels = $signals['contact_channels'] ?? [];
        $channels['emails'] = array_values(array_unique(array_merge($channels['emails'] ?? [], $acceptedEmails)));
        $channels['phones'] = array_values(array_unique(array_merge($channels['phones'] ?? [], $phones)));
        $channels['scraped_at'] = now()->toIso8601String();
        $signals['contact_channels'] = $channels;
        // Où et quand l'adresse en place a été lue (écrite à l'instant, ou déjà là à l'identique).
        $enPlace = (string) $company->email_generic;
        $page = $this->pageDe($enPlace);
        if ($page !== null) {
            $signals = TraceLectureAdresse::composer($signals, $enPlace, $page, $company->website, $company->metadata, 'mentions-legales', now());
        }
        $company->signals = $signals;

        $company->save();
        if ($page !== null) {
            TraceLectureAdresse::poserOrigine((string) $company->workspace_id, (int) $company->id);
        }

        return ! empty($acceptedEmails) || ! empty($phones);
    }

    /**
     * Récupère le TEXTE brut agrégé des pages ours/contact/mentions-légales/équipe
     * d'un site (mêmes 18 paths, rotation UA, délais polis, early-exit). Réutilisé
     * par `journalists:scrape-ours` pour envoyer ce texte à l'extraction LLM.
     *
     * Retourne null si aucune page exploitable (≥ 500 octets de texte) n'est trouvée.
     */
    public function fetchPagesText(string $website): ?string
    {
        $html = $this->fetchAnyMentionsLegalesPage($website);
        if ($html === null) {
            return null;
        }
        $text = trim((string) preg_replace('/\s+/', ' ', strip_tags($html)));

        return $text !== '' ? $text : null;
    }

    /**
     * Récolte brute des canaux de contact (emails + téléphones) depuis le site d'une
     * entité NON-Company (média, etc.), SANS persistance. Réutilise EXACTEMENT les mêmes
     * extracteurs que scrape() → même qualité, même filtrage anti-assets. La validation
     * MX et le choix de l'email principal restent à la charge de l'appelant.
     *
     * @return array{emails: list<string>, phones: list<string>}
     */
    public function harvestFromWebsite(string $website): array
    {
        $body = $this->fetchAnyMentionsLegalesPage($website);
        if ($body === null) {
            return ['emails' => [], 'phones' => []];
        }

        return [
            'emails' => $this->extractAllUsableEmails($body),
            'phones' => $this->extractAllPhones($body),
        ];
    }

    /**
     * Téléphones lus sur le site, avec la part qui ne vient PAS d'une page de mentions
     * légales (là, le numéro est souvent celui de l'hébergeur ou de l'éditeur du site).
     * `null` = aucune page n'a répondu (panne réseau, site muet) : à distinguer de
     * « pages lues, aucun numéro ». Un robots.txt qui interdit toutes les pages
     * rend des listes vides (et non `null`) : la fiche n'est pas reprise sans fin.
     *
     * @return array{phones: list<string>, hors_mentions: list<string>}|null
     */
    public function harvestTelephones(string $website): ?array
    {
        $body = $this->fetchAnyMentionsLegalesPage($website, $toutInterdit);
        if ($body === null) {
            return $toutInterdit ? ['phones' => [], 'hors_mentions' => []] : null;
        }
        $hors = [];
        // Pages accumulées : `<!-- page: {chemin} -->` puis le corps de la page.
        preg_match_all('/<!-- page: (\S+) -->(.*?)(?=<!-- page: |\z)/s', $body, $pages, PREG_SET_ORDER);
        foreach ($pages as [, $chemin, $contenu]) {
            if (preg_match('~mentions|legal|imprint~i', $chemin) !== 1) {
                $hors = [...$hors, ...$this->extractAllPhones($contenu)];
            }
        }

        return ['phones' => array_values($this->extractAllPhones($body)), 'hors_mentions' => array_values(array_unique($hors))];
    }

    /**
     * Lit les 8 paths les plus utiles (contact + mentions-légales), UN À LA FOIS
     * et dans l'ordre ; dès ~10 000 chars accumulés, les pages restantes ne sont
     * pas demandées.
     *
     * Fusionne les bodies utiles, chacun préfixé de `<!-- page: {path} -->`
     * (extractAll*() parsent le texte concaténé). Une page en erreur est
     * simplement ignorée (pas de crash).
     *
     * Retourne le body accumulé, ou null si aucune page exploitable
     * (≥ MIN_BODY_LENGTH octets de texte parsé). `$toutInterdit` passe à vrai si
     * robots.txt a interdit chacune des pages.
     *
     * @param-out bool $toutInterdit
     */
    private function fetchAnyMentionsLegalesPage(string $website, ?bool &$toutInterdit = null): ?string
    {
        $toutInterdit = false;
        $this->pagesLues = [];
        $base = rtrim($website, '/');

        // ── C19-001 — LA GARDE SSRF, ENFIN BRANCHÉE ─────────────────────────
        // `$website` vient de `companies.website` (ou de `medias.website`) :
        // c'est de la DONNÉE, écrite par l'import, par le DomainFinder ou à la
        // main. Elle n'était jusqu'ici soumise à aucun contrôle, alors que
        // `SsrfGuard` existait et était testé. Une seule ligne en base suffisait
        // à faire lire 169.254.169.254, Redis en 127.0.0.1:6379 ou un service
        // du réseau privé — et le corps était ensuite PARSÉ et PERSISTÉ en
        // fiches contact, donc exfiltré vers l'IHM.
        //
        // Un contrôle sur `$base` couvre les 8 chemins (même hôte) ; chaque
        // redirection est revérifiée par le lecteur.
        //
        // Note : une URL sans schéma (`acme.fr`) est refusée ici comme
        // `invalid_url`. Ce n'est pas une régression — Guzzle refusait déjà une
        // URI relative, l'exception était avalée et la fonction rendait `null`.
        $verdict = SsrfGuard::check($base . '/');
        if (! $verdict['ok']) {
            Log::warning('MentionsLegales: URL refusee par la garde SSRF', [
                'website' => $website,
                'motif' => $verdict['reason'],
            ]);

            return null;
        }

        // V1-19 — lecture HONNÊTE : robots.txt du site lu d'abord (une page
        // interdite n'est jamais demandée, un site qui interdit tout n'est
        // touché que par robots.txt), une page à la fois par site avec au moins
        // 1 s d'attente (ou le Crawl-delay du site), garde SSRF et redirections
        // revérifiées. Une page en erreur ou illisible est simplement ignorée.
        $paths = array_slice(self::PATHS, 0, 8);
        $interdites = 0;
        $accumulated = '';
        foreach ($paths as $path) {
            try {
                $lue = $this->lireSuivi($base . $path);
            } catch (\Throwable $e) {
                if (class_exists(Hub::class)) {
                    \Sentry\captureException($e);
                }
                Log::debug('MentionsLegales lecture failed', ['website' => $website, 'error' => $e->getMessage()]);

                continue;
            }
            $statut = $lue['statut'];
            if ($statut === LecturePageAccueil::STATUT_ROBOTS) {
                $interdites++;
            }
            if ($statut !== LecturePageAccueil::STATUT_LU) {
                continue;
            }
            $body = (string) ($lue['corps'] ?? '');
            if (strlen(strip_tags($body)) < self::MIN_BODY_LENGTH) {
                continue;
            }
            $accumulated .= "\n\n<!-- page: {$path} -->\n" . $body;
            $this->pagesLues[(string) ($lue['finale'] ?? $base . $path)] = $body;
            if (strlen($accumulated) >= 10000) {
                break; // assez de contenu : on ne demande plus rien au site
            }
        }
        $toutInterdit = $interdites === count($paths);

        return $accumulated !== '' ? $accumulated : null;
    }

    /** La première page lue qui affiche cette adresse, ou null. */
    private function pageDe(string $email): ?string
    {
        $email = mb_strtolower(trim($email));
        foreach ($this->pagesLues as $url => $corps) {
            if ($email !== '' && in_array($email, $this->extractAllUsableEmails($corps), true)) {
                return $url;
            }
        }

        return null;
    }

    /**
     * Lit `$url` ; si elle mène à un AUTRE hôte, relit cet hôte par `lire()`
     * (donc son robots.txt d'abord, puis le délai), comme
     * `LecteurHonnete::lireSuivi`.
     *
     * @return array<string, mixed>
     */
    private function lireSuivi(string $url): array
    {
        for ($saut = 0; $saut <= self::SAUTS_AUTRE_SITE_MAX; $saut++) {
            $lue = $this->lecteur()->lire([$url], true, false, true)[$url] ?? [];
            if (($lue['statut'] ?? null) !== LecturePageAccueil::STATUT_AUTRE_SITE) {
                return $lue;
            }
            $url = (string) ($lue['redirection'] ?? '');
        }

        return ['statut' => LecturePageAccueil::STATUT_ILLISIBLE];
    }

    /**
     * ⚠️ SITE JUMEAU. Cette méthode n'a plus AUCUN appelant depuis le passage à
     * la salve concurrente (`grep -n 'this->fetch(' ` → 0 résultat, mesuré le
     * 2026-08-20) : c'est le chemin séquentiel historique, resté en place.
     *
     * Elle est durcie quand même, et c'est délibéré. Le défaut caractéristique
     * de ce dépôt (patron A-011, 20+ cas) est précisément qu'un correctif est
     * écrit à un endroit et pas au jumeau. Une méthode morte qu'on ressuscite
     * six mois plus tard est le meilleur véhicule connu pour réintroduire un
     * trou déjà bouché.
     */
    private function fetch(string $url): ?string
    {
        $verdict = SsrfGuard::check($url);
        if (! $verdict['ok']) {
            Log::warning('MentionsLegales: URL refusee par la garde SSRF', [
                'url' => $url,
                'motif' => $verdict['reason'],
            ]);

            return null;
        }

        try {
            $response = Http::timeout(self::HTTP_TIMEOUT_SECONDS)
                ->connectTimeout(self::HTTP_CONNECT_TIMEOUT)
                ->withOptions(SsrfGuard::redirectOptions())
                ->withHeaders([
                    'User-Agent' => AgentCollecte::userAgent(),
                    'Accept' => 'text/html,application/xhtml+xml',
                ])
                ->retry(1, 500, function (\Throwable $e) {
                    return $e instanceof ConnectionException;
                })
                ->get($url);

            if (! $response->successful()) {
                return null;
            }

            // Random delay 100-300ms entre paths pour ne pas marteler le serveur.
            // Skip si test/Http::fake (microsleep mesurable en perf-critical tests).
            if (app()->environment('production', 'staging')) {
                usleep(random_int(100_000, 300_000));
            }

            return $response->body();
        } catch (\Throwable $e) {
            if (class_exists(Hub::class)) {
                \Sentry\captureException($e);
            }
            Log::debug('MentionsLegales fetch failed', ['url' => $url, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /** Extensions de fichiers qui matchent le regex email mais sont du bruit (ex. image@2x.png). */
    private const EMAIL_FALSE_TLDS = [
        'png', 'jpg', 'jpeg', 'gif', 'svg', 'webp', 'bmp', 'ico', 'css', 'js',
        'json', 'xml', 'map', 'woff', 'woff2', 'ttf', 'eot', 'mp4', 'webm', 'pdf', 'zip',
    ];

    /**
     * Extrait TOUS les emails exploitables du body (dédupliqués, minuscules),
     * en filtrant le bruit (assets image) et les boîtes techniques blacklistées.
     *
     * @return array<int, string>
     */
    private function extractAllUsableEmails(string $body): array
    {
        if (! preg_match_all('/\b[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}\b/', $body, $matches)) {
            return [];
        }
        $out = [];
        foreach ($matches[0] as $raw) {
            $email = strtolower($raw);
            if (isset($out[$email]) || ! $this->looksLikeRealEmail($email)) {
                continue;
            }
            $skip = false;
            foreach (self::EMAIL_BLACKLIST_PREFIXES as $prefix) {
                if (str_starts_with($email, $prefix)) {
                    $skip = true;
                    break;
                }
            }
            if (! $skip) {
                $out[$email] = true;
            }
        }

        return array_keys($out);
    }

    /**
     * Rejette les faux emails captés dans le HTML : noms d'images (`img@2x.png`),
     * assets (`x@1x.svg`), et tout ce dont le TLD est une extension de fichier.
     */
    private function looksLikeRealEmail(string $email): bool
    {
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return false;
        }
        // Motif « retina » : quelque-chose@2x.png / @3x.jpg …
        if (preg_match('/@\d+x\./', $email)) {
            return false;
        }
        $domain = (string) substr(strrchr($email, '@') ?: '@', 1);
        $tld = str_contains($domain, '.') ? substr((string) strrchr($domain, '.'), 1) : '';

        return ! in_array($tld, self::EMAIL_FALSE_TLDS, true);
    }

    /**
     * Extrait TOUS les téléphones (dédupliqués, normalisés en 0XXXXXXXXX) :
     * format national 0X XX XX XX XX + format international +33 X XX XX XX XX.
     *
     * @return array<int, string>
     */
    private function extractAllPhones(string $body): array
    {
        $out = [];
        // Format national : 0X XX XX XX XX (séparateurs espace/point/tiret tolérés)
        if (preg_match_all('/\b0[1-9](?:[\s.\-]?\d{2}){4}\b/', $body, $m)) {
            foreach ($m[0] as $raw) {
                $out[(string) preg_replace('/[\s.\-]/', '', $raw)] = true;
            }
        }
        // Format international : +33 X XX XX XX XX → normalisé en 0X…
        if (preg_match_all('/\+33[\s.\-]?[1-9](?:[\s.\-]?\d{2}){4}\b/', $body, $m2)) {
            foreach ($m2[0] as $raw) {
                $digits = (string) preg_replace('/\D/', '', $raw);      // 33XXXXXXXXX
                $digits = (string) preg_replace('/^33/', '0', $digits); // 0XXXXXXXXX
                $out[$digits] = true;
            }
        }

        return array_keys($out);
    }

    /**
     * Classe un email : dirigeant connu, personne nommée, ou boîte service.
     *
     * @param  array<int, array{first_name?: string|null, last_name?: string, role?: string}>  $dirigeants
     * @return array{first_name: string|null, last_name: string, role: string, kind: string}
     */
    private function classifyEmail(string $email, array $dirigeants): array
    {
        $local = strtolower(strstr($email, '@', true) ?: '');

        // 1. Dirigeant connu (nom ou prénom présent dans le préfixe).
        foreach ($dirigeants as $rep) {
            $first = strtolower((string) ($rep['first_name'] ?? ''));
            $last = strtolower((string) ($rep['last_name'] ?? ''));
            if (($last !== '' && strlen($last) >= 3 && str_contains($local, $last))
                || ($first !== '' && strlen($first) >= 3 && str_contains($local, $first))) {
                return [
                    'first_name' => $rep['first_name'] ?? null,
                    'last_name' => (string) ($rep['last_name'] ?? 'Dirigeant'),
                    'role' => $rep['role'] ?? 'dirigeant',
                    'kind' => 'dirigeant',
                ];
            }
        }

        // 2. Boîte service (commercial@, compta@, rh@…).
        $roleLabel = $this->roleLabelFromLocalPart($local);
        if ($roleLabel !== null) {
            return [
                'first_name' => null,
                'last_name' => ucfirst($local),
                'role' => $roleLabel,
                'kind' => 'service',
            ];
        }

        // 3. Personne nommée (jean.dupont, m.martin).
        $person = $this->parsePersonName($local);
        if ($person !== null) {
            return [
                'first_name' => $person['first_name'],
                'last_name' => $person['last_name'],
                'role' => 'à qualifier',
                'kind' => 'person',
            ];
        }

        // 4. Fallback : boîte générique non catégorisée.
        return [
            'first_name' => null,
            'last_name' => ucfirst($local),
            'role' => 'Service',
            'kind' => 'service',
        ];
    }

    /** Déduit un libellé de rôle depuis le préfixe email, ou null si ce n'est pas une boîte service connue. */
    private function roleLabelFromLocalPart(string $local): ?string
    {
        foreach (self::SERVICE_ROLE_MAP as $label => $keywords) {
            foreach ($keywords as $kw) {
                if ($local === $kw) {
                    return $label;
                }
                if (strlen($kw) >= 4 && str_contains($local, $kw)) {
                    return $label;
                }
            }
        }

        return null;
    }

    /**
     * Parse un préfixe « prénom.nom » (séparateurs . _ -) en nom exploitable.
     *
     * @return array{first_name: string, last_name: string}|null
     */
    private function parsePersonName(string $local): ?array
    {
        if (preg_match('/^([a-zà-ÿ]+)[._\-]([a-zà-ÿ]{2,})$/u', $local, $m)) {
            return ['first_name' => ucfirst($m[1]), 'last_name' => ucfirst($m[2])];
        }

        return null;
    }

    /** Mappe le statut du validateur MX vers l'enum contacts.email_status. */
    private function mapMxStatus(string $status): string
    {
        return match ($status) {
            'verified' => 'valid',
            'risky' => 'catchall',
            'role' => 'role',
            default => 'unknown',
        };
    }

    /**
     * Insère une fiche contact (idempotent via UNIQUE(workspace_id, normalized_hash)).
     *
     * @param  array{first_name: string|null, last_name: string, role: string, kind: string}  $class
     */
    private function persistContact(Company $company, string $email, string $emailStatus, ?array $validation, array $class): void
    {
        try {
            // L'adresse d'une personne en quarantaine de cette fiche n'est pas recréée à côté, sous un autre nom.
            if (DB::table('contacts')->join('companies', 'companies.id', '=', 'contacts.company_id')
                ->where('contacts.company_id', $company->id)->whereNull('contacts.deleted_at')->whereRaw('contacts.email = ?::citext', [$email])
                ->whereRaw(QuarantaineSite::personneSql('contacts', 'companies'))->exists()) {
                return;
            }
            // L'homonyme déjà là garde sa ligne (`insertOrIgnore`) : son adresse construite vient d'être lue sur le site.
            AdresseConstruite::lue(DB::table('contacts')->where('company_id', $company->id)->whereNull('deleted_at'), $email);
            DB::table('contacts')->insertOrIgnore([[
                'workspace_id' => $company->workspace_id,
                'company_id' => $company->id,
                'first_name' => $class['first_name'],
                'last_name' => $class['last_name'],
                'role' => $class['role'],
                'email' => $email,
                'email_status' => $emailStatus,
                // A05-001 (S1) : SITE JUMEAU de `ScrapedRecordIngestService`.
                // Ce chemin-ci fabrique lui aussi des fiches personne PORTEUSES
                // D'UNE ADRESSE, et n'a jamais posé la clé de rapprochement —
                // il compte donc parmi les 1 319 567 contacts sans `person_key`
                // mesurés le 2026-08-18. `null` si le secret n'est pas
                // configuré : on ne fabrique jamais de clé de complaisance.
                'person_key' => CleDePersonne::pour($email),
                // Score de confiance A/B/C (déterministe, sans SMTP) posé dès la
                // capture — priorise l'envoi via ESP. Additif : n'altère rien.
                'email_confidence' => (new EmailConfidenceService)->score($email, $company->website),
                'discovery_source' => 'mentions-legales',
                'sources' => json_encode(['mentions-legales']),
                'metadata' => json_encode([
                    'kind' => $class['kind'],
                    'mx_validation' => $validation,
                ]),
                'created_at' => now(),
                'updated_at' => now(),
            ]]);
        } catch (\Throwable $e) {
            Log::warning('contact insert (all-channels) failed', [
                'email' => $email,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
