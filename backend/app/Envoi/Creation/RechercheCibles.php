<?php

namespace App\Envoi\Creation;

use Illuminate\Support\Str;

/**
 * Recherche d'une cible de campagne : sans accents, casse ni ponctuation, sur le nom gardé en base ET, pour les étiquettes de
 * collecte, sur le libellé simple que l'écran affiche.
 */
final class RechercheCibles
{
    private const PREFIXE = 'src:scraping-';

    /** Même table que `frontend/src/lib/etiquettes.ts` (un essai tient les deux ensemble). */
    public const SOURCES = [
        'insee' => 'Répertoire des entreprises (INSEE)',
        'annuaire-entreprises' => 'Annuaire des entreprises',
        'bodacc' => 'Annonces légales',
        'google-maps' => 'Google Maps',
        'pages-jaunes' => 'Pages Jaunes',
        'website' => 'Site des entreprises',
        'google-search' => 'Recherche Google',
        'direction-finder' => 'Recherche des dirigeants',
        'france-travail' => 'Offres d’emploi (France Travail)',
        'mesri' => 'Établissements d’enseignement et de recherche',
        'social-light' => 'Réseaux sociaux',
        'mentions-legales' => 'Mentions légales des sites',
        'implantations-fr-etranger' => 'Entreprises françaises à l’étranger',
        'evenements-pro' => 'Organisateurs d’événements',
        'federations-2026' => 'Fédérations professionnelles',
        'gofab-2026' => 'Salon GOFAB 2026',
        'presse-2026' => 'Médias et journalistes',
        'gplaces' => 'Adresses trouvées par Google',
    ];

    public static function libelleEtiquette(string $code, string $nom): string
    {
        $source = str_starts_with($code, self::PREFIXE) ? (self::SOURCES[substr($code, strlen(self::PREFIXE))] ?? null) : null;

        return $source === null ? $nom : 'Collecte — ' . $source;
    }

    private static function normaliser(string $texte): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', strtolower(Str::ascii($texte))));
    }

    /** Vrai sans recherche ; une saisie faite de seule ponctuation ne désigne rien. */
    public static function correspond(?string $recherche, string ...$textes): bool
    {
        if ($recherche === null || trim($recherche) === '') {
            return true;
        }
        $cherche = self::normaliser($recherche);
        if ($cherche === '') {
            return false;
        }
        foreach ($textes as $texte) {
            if (str_contains(self::normaliser($texte), $cherche)) {
                return true;
            }
        }

        return false;
    }
}
