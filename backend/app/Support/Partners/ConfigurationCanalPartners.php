<?php

namespace App\Support\Partners;

use RuntimeException;

/**
 * Configuration VALIDÉE du futur canal Axion Partners (lot N11).
 *
 * Une seule porte d'entrée, `depuisConfig()`, appelée :
 *   - au démarrage par `CanalPartnersServiceProvider` (refus de démarrer sur
 *     une configuration fausse) ;
 *   - à chaque requête par `VerificateurCanalPartners` (la même validation, la
 *     même lecture : aucun chemin ne lit les secrets sans les avoir vérifiés).
 *
 * RÈGLES :
 *   - `mode` ∈ {off, essai, actif}, sinon refus (même en l'absence de secret) ;
 *   - en `off`, les secrets ne sont PAS exigés (canal fermé, valeur par défaut) ;
 *   - hors `off`, `entrant_secrets` est obligatoire ; chaque liste posée suit
 *     `kid:secret[,kid:secret]` — deux clés au plus (rotation), `kid` au format
 *     fermé `^[a-z0-9-]{1,32}$`, pas de `kid` en double, secret d'au moins
 *     32 octets dont 12 caractères distincts, sans préfixe de développement
 *     (`dev`, `test`, `changeme`…) ; kid et secret sont rognés (`trim`) ; une
 *     virgule est impossible dans un secret (c'est le séparateur) ;
 *   - `kid_essai`, s'il est posé, doit désigner une clé entrante ; en `actif`,
 *     il doit rester au moins une clé qui ne soit pas la clé d'essai ;
 *   - `site_secrets` (facultatif, vide = aucune clé du site) : mêmes règles, deux
 *     places PROPRES au site ; ni identifiant ni secret partagé avec une autre
 *     liste, ni secret présent dans un autre réglage. Ces clés n'ouvrent que les
 *     routes de `site_routes` (liste fermée `ROUTES` ; vide = aucune route).
 *
 * Les messages d'erreur nomment la variable, le NUMÉRO de l'entrée et la règle,
 * JAMAIS une valeur posée, pas même le `kid` : dans une paire écrite à l'envers
 * (`secret:kid`), c'est le secret qui se trouve à la place du `kid`.
 */
final class ConfigurationCanalPartners
{
    public const MODE_OFF = 'off';

    public const MODE_ESSAI = 'essai';

    public const MODE_ACTIF = 'actif';

    public const MODES = [self::MODE_OFF, self::MODE_ESSAI, self::MODE_ACTIF];

    public const MOTIF_KID = '/^[a-z0-9-]{1,32}$/';

    public const LONGUEUR_MIN_SECRET = 32;

    /** Contre `aaaa…` ou `0101…` : un secret long mais pauvre n'en est pas un. */
    public const CARACTERES_DISTINCTS_MIN = 12;

    /** Préfixe du NOM Laravel des routes du canal (`routes/api.php`). */
    public const PREFIXE_ROUTE = 'internal.partners.';

    /** Routes du canal qu'on peut ouvrir aux clés du site (tenue égale au routeur par un test). */
    public const ROUTES = [
        'ping',
        'reseau-apporteur-synchro',
        'reseau-apporteur-indicateurs',
        'reseau-apporteur-declaration',
        'reseau-complement-entreprise',
        'reseau-enrichissement-contact',
        'reseau-apporteur-dementi',
    ];

    /** Deux valeurs au plus : l'ancienne et la nouvelle pendant une rotation. */
    public const CLES_MAX = 2;

    /**
     * Préfixes trahissant un secret de développement ou d'exemple (comparés
     * sans tenir compte de la casse).
     */
    public const PREFIXES_INTERDITS = [
        'dev', 'test', 'changeme', 'change-me', 'change_me', 'example', 'exemple',
        'placeholder', 'dummy', 'fake', 'todo', 'xxx', 'secret', 'password',
    ];

    /**
     * @param  array<string, string>  $clesEntrantes  kid => secret
     * @param  array<string, string>  $clesSortantes  kid => secret
     * @param  array<string, string>  $jetonsApi3  kid => jeton
     * @param  array<string, string>  $clesSite  kid => secret
     * @param  list<string>  $routesSite  noms pris dans ROUTES
     */
    private function __construct(
        public readonly string $mode,
        private readonly array $clesEntrantes,
        private readonly array $clesSortantes,
        private readonly array $jetonsApi3,
        public readonly ?string $kidEssai,
        private readonly array $clesSite = [],
        private readonly array $routesSite = [],
    ) {}

    /**
     * @throws RuntimeException si la configuration ne peut pas servir
     */
    public static function depuisConfig(): self
    {
        $mode = config('crm.partners.mode');
        if (! is_string($mode) || ! in_array($mode, self::MODES, true)) {
            throw self::refus('CRM_PARTNERS_MODE', sprintf(
                'mode inconnu (%s) ; attendu : off, essai ou actif',
                is_scalar($mode) ? var_export($mode, true) : get_debug_type($mode),
            ));
        }

        if ($mode === self::MODE_OFF) {
            return new self($mode, [], [], [], null);
        }

        $entrantes = self::lireListe('CRM_PARTNERS_ENTRANT_SECRETS', config('crm.partners.entrant_secrets'), true);
        $sortantes = self::lireListe('CRM_PARTNERS_SORTANT_SECRETS', config('crm.partners.sortant_secrets'), false);
        $api3 = self::lireListe('CRM_PARTNERS_API3_TOKENS', config('crm.partners.api3_tokens'), false);

        $kidEssai = config('crm.partners.kid_essai');
        $kidEssai = is_string($kidEssai) ? trim($kidEssai) : $kidEssai;
        if ($kidEssai === null || $kidEssai === '') {
            $kidEssai = null;
        } elseif (! is_string($kidEssai) || preg_match(self::MOTIF_KID, $kidEssai) !== 1) {
            throw self::refus('CRM_PARTNERS_KID_ESSAI', 'identifiant hors format ^[a-z0-9-]{1,32}$');
        } elseif (! array_key_exists($kidEssai, $entrantes)) {
            throw self::refus('CRM_PARTNERS_KID_ESSAI', 'ne désigne aucune clé de CRM_PARTNERS_ENTRANT_SECRETS');
        }

        if ($mode === self::MODE_ACTIF && array_keys($entrantes) === [$kidEssai]) {
            throw self::refus(
                'CRM_PARTNERS_ENTRANT_SECRETS',
                'en mode actif, la seule clé entrante est la clé d’essai : aucune requête ne serait acceptée',
            );
        }

        $site = self::lireListe('CRM_PARTNERS_SITE_SECRETS', config('crm.partners.site_secrets'), false);
        self::exigerClesPropresAuSite($site, $entrantes + $sortantes + $api3);

        return new self($mode, $entrantes, $sortantes, $api3, $kidEssai, $site, self::lireRoutesSite(config('crm.partners.site_routes')));
    }

    /**
     * @param  array<string, string>  $site  kid => secret
     * @param  array<string, string>  $autres  clés des autres listes du canal
     */
    private static function exigerClesPropresAuSite(array $site, array $autres): void
    {
        if ($site === []) {
            return;
        }

        // Lecture tolérante : une liste fausse de l'espace apporteur ne ferme que son propre canal.
        $espace = config('crm.espace_apporteur.entrant_secrets');
        foreach (explode(',', is_string($espace) ? $espace : '') as $entree) {
            $autres[trim(explode(':', $entree, 2)[0])] = '';
        }

        if (array_intersect_key($site, $autres) !== []) {
            throw self::refus('CRM_PARTNERS_SITE_SECRETS', 'identifiant déjà utilisé par une autre liste de clés');
        }
        if (count(array_unique($site)) !== count($site)) {
            throw self::refus('CRM_PARTNERS_SITE_SECRETS', 'même secret sous deux identifiants');
        }

        $reglages = config()->all();
        unset($reglages['crm']['partners']['site_secrets']);
        if (self::secretPresentDans($site, $reglages)) {
            throw self::refus('CRM_PARTNERS_SITE_SECRETS', 'secret déjà utilisé par un autre réglage');
        }
    }

    /**
     * Un de ces secrets figure-t-il dans ces réglages ? Tableaux imbriqués compris, sans tenir compte de la
     * casse, et sous son écriture base64 aussi : un canal ajouté plus tard est couvert sans liste à tenir.
     *
     * @param  array<string, string>  $cles  kid => secret
     * @param  array<array-key, mixed>  $reglages
     */
    public static function secretPresentDans(array $cles, array $reglages): bool
    {
        $ecritures = [...array_values($cles), ...array_map(fn (string $s): string => rtrim(base64_encode($s), '='), array_values($cles))];
        $trouve = false;
        array_walk_recursive($reglages, function (mixed $valeur) use ($ecritures, &$trouve): void {
            foreach ($ecritures as $ecriture) {
                $trouve = $trouve || (is_string($valeur) && stripos($valeur, $ecriture) !== false);
            }
        });

        return $trouve;
    }

    /**
     * @return list<string>
     *
     * @throws RuntimeException nom hors de ROUTES (désigné par son numéro, jamais recopié)
     */
    private static function lireRoutesSite(mixed $brut): array
    {
        if ($brut === null || (is_string($brut) && trim($brut) === '')) {
            return [];
        }
        if (! is_string($brut)) {
            throw self::refus('CRM_PARTNERS_SITE_ROUTES', 'doit être une chaîne route[,route]');
        }

        $routes = array_map('trim', explode(',', $brut));
        foreach ($routes as $position => $route) {
            if (! in_array($route, self::ROUTES, true)) {
                throw self::refus('CRM_PARTNERS_SITE_ROUTES', sprintf(
                    'entrée n°%d : route inconnue ; attendu : %s',
                    $position + 1,
                    implode(', ', self::ROUTES),
                ));
            }
        }

        return $routes;
    }

    public function estOuvert(): bool
    {
        return $this->mode !== self::MODE_OFF;
    }

    /**
     * Secret entrant ACCEPTÉ pour ce `kid` dans le mode courant, sinon null.
     *
     * Le `kid` reçu est d'abord confronté au format fermé, puis cherché par
     * comparaison dans la liste — il n'entre jamais dans une clé de
     * configuration ni dans un chemin. La clé d'essai n'est rendue qu'en mode
     * `essai`.
     *
     * Une clé du site n'est rendue que si `$nomRoute`, le nom de la route
     * RÉSOLUE par le routeur (jamais le texte de l'adresse), lui est ouvert ;
     * sinon null, exactement comme une clé inconnue.
     */
    public function secretEntrantPour(?string $kid, ?string $nomRoute = null): ?string
    {
        if ($kid === null || preg_match(self::MOTIF_KID, $kid) !== 1) {
            return null;
        }

        foreach ($this->clesSite as $kidSite => $secret) {
            if (hash_equals((string) $kidSite, $kid)) {
                return $this->routeOuverteAuSite($nomRoute) ? $secret : null;
            }
        }

        $trouve = null;
        foreach ($this->clesEntrantes as $kidConnu => $secret) {
            if (hash_equals($kidConnu, $kid)) {
                $trouve = $kidConnu;
            }
        }

        if ($trouve === null) {
            return null;
        }

        if ($trouve === $this->kidEssai && $this->mode !== self::MODE_ESSAI) {
            return null;
        }

        return $this->clesEntrantes[$trouve];
    }

    private function routeOuverteAuSite(?string $nomRoute): bool
    {
        return $nomRoute !== null
            && in_array($nomRoute, array_map(fn (string $r): string => self::PREFIXE_ROUTE . $r, $this->routesSite), true);
    }

    /** @return list<string> identifiants des clés sortantes posées (futur) */
    public function kidsSortants(): array
    {
        return array_keys($this->clesSortantes);
    }

    /** @return list<string> identifiants des jetons API 3 posés (futur) */
    public function kidsApi3(): array
    {
        return array_keys($this->jetonsApi3);
    }

    /**
     * @return array<string, string> kid => secret
     *
     * @throws RuntimeException
     */
    public static function lireListe(string $variable, mixed $brut, bool $obligatoire): array
    {
        if ($brut === null || (is_string($brut) && trim($brut) === '')) {
            if ($obligatoire) {
                throw self::refus($variable, 'absente ou vide alors que le canal n’est pas en mode off');
            }

            return [];
        }

        if (! is_string($brut)) {
            throw self::refus($variable, 'doit être une chaîne kid:secret[,kid:secret]');
        }

        $cles = [];
        foreach (explode(',', $brut) as $position => $entree) {
            $numero = $position + 1;
            $morceaux = explode(':', $entree, 2);
            if (count($morceaux) !== 2) {
                throw self::refus($variable, "entrée n°{$numero} sans séparateur « : » (attendu kid:secret)");
            }

            // Chaque moitié est rognée : `kid: secret` garderait sinon un espace
            // en tête du secret — démarrage accepté, puis 401 silencieux.
            $kid = trim($morceaux[0]);
            $secret = trim($morceaux[1]);
            if (preg_match(self::MOTIF_KID, $kid) !== 1) {
                throw self::refus($variable, "entrée n°{$numero} : identifiant hors format ^[a-z0-9-]{1,32}$");
            }
            if (array_key_exists($kid, $cles)) {
                throw self::refus($variable, "entrée n°{$numero} : identifiant en double");
            }
            if (strlen($secret) < self::LONGUEUR_MIN_SECRET) {
                throw self::refus($variable, sprintf(
                    'entrée n°%d : secret trop court (%d octets au moins)',
                    $numero,
                    self::LONGUEUR_MIN_SECRET,
                ));
            }
            if (strlen(count_chars($secret, 3)) < self::CARACTERES_DISTINCTS_MIN) {
                throw self::refus($variable, sprintf(
                    'entrée n°%d : secret trop pauvre (%d caractères distincts au moins)',
                    $numero,
                    self::CARACTERES_DISTINCTS_MIN,
                ));
            }
            foreach (self::PREFIXES_INTERDITS as $prefixe) {
                if (str_starts_with(strtolower($secret), $prefixe)) {
                    throw self::refus($variable, "entrée n°{$numero} : secret au préfixe de développement « {$prefixe} »");
                }
            }

            $cles[$kid] = $secret;
        }

        if (count($cles) > self::CLES_MAX) {
            throw self::refus($variable, sprintf('%d clés posées ; deux au plus (rotation)', count($cles)));
        }

        return $cles;
    }

    private static function refus(string $variable, string $raison): RuntimeException
    {
        return new ConfigurationCanalInvalide(sprintf(
            'Configuration invalide du canal Partners : %s — %s. '
            . "L'application refuse de démarrer tant que la valeur n'est pas corrigée.",
            $variable,
            $raison,
        ), $variable, $raison);
    }
}
