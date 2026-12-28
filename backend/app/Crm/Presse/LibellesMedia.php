<?php

namespace App\Crm\Presse;

use App\Crm\Taxonomy;

/** Les mots français d'un média, pour l'export. Mêmes mots qu'à l'écran (`MEDIA_TYPE_OPTIONS`). Un code inconnu est rendu tel quel. */
final class LibellesMedia
{
    public const TYPES = [
        'presse_quotidien' => 'Presse quotidienne',
        'presse_hebdo' => 'Presse hebdomadaire',
        'presse_mensuel' => 'Presse mensuelle',
        'presse_journal' => 'Journal',
        'presse_revue' => 'Revue / périodique',
        'presse_autre' => 'Autre presse',
        'radio' => 'Radio',
        'tv' => 'Télévision',
        'tv_emission' => 'Émission de télévision',
        'agence_presse' => 'Agence de presse',
        'portail_web' => 'Portail / site d’information',
        'blog' => 'Blog',
        'podcast' => 'Podcast',
        'production_audiovisuelle' => 'Production audiovisuelle',
    ];

    public static function type(?string $code): ?string
    {
        return $code === null ? null : (self::TYPES[$code] ?? $code);
    }

    public static function periodicite(?string $code): ?string
    {
        return $code === null ? null : mb_strtoupper(mb_substr($code, 0, 1)) . mb_substr($code, 1);
    }

    public static function zone(?string $code): ?string
    {
        $zone = EtiquettesMedia::zone($code);

        return $code === null || $zone === 'inconnue' ? $code : Taxonomy::MEDIA_ZONES[$zone];
    }

    public static function region(?string $code): ?string
    {
        return $code === null ? null : (Taxonomy::REGIONS[$code] ?? $code);
    }
}
