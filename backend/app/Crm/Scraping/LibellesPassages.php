<?php

namespace App\Crm\Scraping;

use Illuminate\Support\Str;

/** Les mots français de l'écran « Passages » et de son export. Un code inconnu est rendu tel quel, jamais caché. */
final class LibellesPassages
{
    /** États écrits par `scraper_runs` (contrainte en base), dans l'ordre des onglets. */
    public const STATUTS = [
        'running' => 'En cours',
        'pending' => 'En attente',
        'success' => 'Terminé',
        'partial' => 'Partiel',
        'failed' => 'Échec',
        'cancelled' => 'Annulé',
    ];

    /** Codes au tiret ; le tiret bas des collectes (`google_maps`) est ramené au tiret par `source()`. */
    public const SOURCES = [
        'insee' => 'INSEE Sirene',
        'annuaire' => 'Annuaire des entreprises',
        'annuaire-entreprises' => 'Annuaire des entreprises',
        'bodacc' => 'BODACC (annonces légales)',
        'ban' => 'Base Adresse Nationale',
        'google-maps' => 'Google Maps',
        'google-places' => 'Google Places',
        'gplaces' => 'Google Places',
        'google-search' => 'Recherche Google',
        'pages-jaunes' => 'Pages Jaunes',
        'website' => 'Site web de l’entreprise',
        'direction-finder' => 'Recherche des dirigeants',
        'france-travail' => 'France Travail',
        'mesri' => 'Établissements d’enseignement supérieur',
        'crunchbase' => 'Crunchbase',
        'infogreffe' => 'Infogreffe',
        'societe-com' => 'Societe.com',
        'social-light' => 'Réseaux sociaux',
        'mentions-legales' => 'Mentions légales du site',
        'implantations-fr-etranger' => 'Implantations françaises à l’étranger',
        'evenements-pro' => 'Événements professionnels',
        'federations-2026' => 'Fédérations et ordres',
        'gofab-2026' => 'Salon GOFAB 2026',
        'presse-2026' => 'Médias et journalistes',
    ];

    public static function source(string $code): string
    {
        return self::SOURCES[str_replace('_', '-', $code)] ?? $code;
    }

    public static function statut(string $code): string
    {
        return self::STATUTS[$code] ?? $code;
    }

    /** @return list<string> les codes (tiret et tiret bas) dont le nom français contient ces mots, sans accent ni casse */
    public static function codesDe(string $mots): array
    {
        $cherche = self::plat($mots);
        $codes = [];
        foreach ($cherche === '' ? [] : self::SOURCES as $code => $libelle) {
            if (str_contains(self::plat($libelle), $cherche)) {
                array_push($codes, $code, str_replace('-', '_', $code));
            }
        }

        return array_values(array_unique($codes));
    }

    private static function plat(string $texte): string
    {
        return trim(Str::ascii(mb_strtolower($texte)));
    }
}
