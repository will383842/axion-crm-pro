<?php

namespace App\Crm\Collecte;

use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;

/**
 * V1-22 — REGISTRE FERMÉ DE TOUS LES SYSTÈMES DE COLLECTE.
 *
 * Une clé de ce registre est la valeur de `collecte_passages.systeme` (V1-20) : la liste fermée est tenue ICI,
 * dans le code, donc une clé de plus ne demande pas de migration. Une clé inconnue est refusée.
 *
 * Ce registre NE REMPLACE PAS `scraping_sources` (table de sources : TTL, kill-switch, argumentaire légal ; elle est
 * lue par `FusionFiches::vientDUneCollecte`). Ici : QUI collecte (commande, exécuteur) et dans quel ÉTAT est l'exécuteur.
 *
 * État de l'exécuteur = dernier contact + version + « en marche » / « arrêté ». Le contact est noté dans le cache
 * (`noterContact`), sans table ni donnée personnelle. Un exécuteur sans contact récent est « arrêté ».
 *
 * Garde : `tests/Feature/Collecte/RegistreCollectesGardeTest.php` — toute commande de collecte est ici, ou dans
 * `HORS_COLLECTE` avec sa raison.
 */
final class RegistreCollectes
{
    public const EXECUTEUR_LARAVEL = 'laravel';

    public const EXECUTEUR_WORKERS = 'workers';

    public const ETAT_EN_MARCHE = 'en_marche';

    public const ETAT_ARRETE = 'arrete';

    /** Au-delà de ce silence (en secondes) un exécuteur est « arrêté ». */
    public const SILENCE_MAX_S = 900;

    /** Durée de vie de la note de contact dans le cache (secondes). */
    private const CONSERVATION_S = 86_400;

    /**
     * Systèmes de collecte. Clé : forme `^[a-z][a-z0-9_]{1,49}$` (CHECK de `collecte_passages.systeme`).
     *
     * @var array<string, array{libelle: string, executeur: string, commandes: list<string>}>
     */
    public const SYSTEMES = [
        'sites_entreprises' => [
            'libelle' => 'Sites des entreprises',
            'executeur' => self::EXECUTEUR_LARAVEL,
            'commandes' => [
                'crm:entreprises:chercher-site-prouve',
                'crm:entreprises:email-site-verifie',
                'crm:entreprises:verifier-sites',
                'prospection:find-websites',
            ],
        ],
        'federations' => [
            'libelle' => 'Fédérations',
            'executeur' => self::EXECUTEUR_LARAVEL,
            'commandes' => ['crm:federations:trouver-sites', 'crm:import-federations'],
        ],
        'presse' => [
            'libelle' => 'Presse et médias',
            'executeur' => self::EXECUTEUR_LARAVEL,
            'commandes' => [
                'crm:presse:importer',
                'crm:presse:harmoniser',
                'crm:presse:classer-medias',
                'crm:presse:verifier-sites',
                'media:import-arcom',
                'media:import-opendatasoft',
                'media:import-emissions-wikidata',
                'media:tag-emissions-status',
            ],
        ],
        'fichiers' => [
            'libelle' => 'Fichiers importés',
            'executeur' => self::EXECUTEUR_LARAVEL,
            'commandes' => ['scraping:ingest-file'],
        ],
        'sources_workers' => [
            'libelle' => 'Sources collectées par les workers',
            'executeur' => self::EXECUTEUR_WORKERS,
            'commandes' => [],
        ],
    ];

    /**
     * Commandes qui touchent le réseau SANS être une collecte, avec la raison (liste fermée).
     *
     * @var array<string, string>
     */
    public const HORS_COLLECTE = [
        'crm:flush-outbound' => 'envoi sortant, pas une collecte',
        'app:pentest-self-check' => 'auto-contrôle de sécurité de l\'application',
    ];

    /** @var (callable(string): ?array{contact: string, version: ?string})|null */
    private $lecteur;

    /** @param (callable(string): ?array{contact: string, version: ?string})|null $lecteur lecture du dernier contact (défaut : cache) */
    public function __construct(?callable $lecteur = null)
    {
        $this->lecteur = $lecteur;
    }

    /** @return list<string> */
    public static function cles(): array
    {
        return array_keys(self::SYSTEMES);
    }

    public static function existe(string $systeme): bool
    {
        return isset(self::SYSTEMES[$systeme]);
    }

    public static function exiger(string $systeme): void
    {
        if (! self::existe($systeme)) {
            throw new InvalidArgumentException("Système de collecte inconnu : {$systeme}");
        }
    }

    /** Toutes les commandes de collecte du registre. @return list<string> */
    public static function commandes(): array
    {
        $toutes = [];
        foreach (self::SYSTEMES as $systeme) {
            array_push($toutes, ...$systeme['commandes']);
        }

        return $toutes;
    }

    public static function systemeDeLaCommande(string $commande): ?string
    {
        foreach (self::SYSTEMES as $cle => $systeme) {
            if (in_array($commande, $systeme['commandes'], true)) {
                return $cle;
            }
        }

        return null;
    }

    /** L'exécuteur du système signale qu'il vit (appelé au début d'un passage, ou par le battement des workers). */
    public static function noterContact(string $systeme, ?string $version = null, ?DateTimeInterface $maintenant = null): void
    {
        self::exiger($systeme);
        $version = $version !== null ? substr(preg_replace('/[^A-Za-z0-9._+-]/', '', $version) ?? '', 0, 40) : null;
        Cache::put(self::clefCache($systeme), [
            'contact' => ($maintenant ?? new DateTimeImmutable)->format(DATE_ATOM),
            'version' => $version === '' ? null : $version,
        ], self::CONSERVATION_S);
    }

    /**
     * État de l'exécuteur d'un système.
     *
     * @return array{systeme: string, libelle: string, executeur: string, dernier_contact: ?string, version: ?string, etat: string}
     */
    public function etat(string $systeme, ?DateTimeInterface $maintenant = null): array
    {
        self::exiger($systeme);
        $maintenant ??= new DateTimeImmutable;
        $lu = $this->lecteur !== null ? ($this->lecteur)($systeme) : Cache::get(self::clefCache($systeme));
        $contact = null;
        $version = null;
        if (is_array($lu) && isset($lu['contact']) && is_string($lu['contact'])) {
            $contact = DateTimeImmutable::createFromFormat(DATE_ATOM, $lu['contact']) ?: null;
            $version = isset($lu['version']) && is_string($lu['version']) ? $lu['version'] : null;
        }
        $enMarche = $contact !== null
            && $contact <= $maintenant
            && ($maintenant->getTimestamp() - $contact->getTimestamp()) <= self::SILENCE_MAX_S;

        return [
            'systeme' => $systeme,
            'libelle' => self::SYSTEMES[$systeme]['libelle'],
            'executeur' => self::SYSTEMES[$systeme]['executeur'],
            'dernier_contact' => $contact?->format(DATE_ATOM),
            'version' => $version,
            'etat' => $enMarche ? self::ETAT_EN_MARCHE : self::ETAT_ARRETE,
        ];
    }

    /** @return list<array{systeme: string, libelle: string, executeur: string, dernier_contact: ?string, version: ?string, etat: string}> */
    public function etats(?DateTimeInterface $maintenant = null): array
    {
        return array_map(fn (string $cle): array => $this->etat($cle, $maintenant), self::cles());
    }

    private static function clefCache(string $systeme): string
    {
        return 'collecte:executeur:' . $systeme;
    }
}
