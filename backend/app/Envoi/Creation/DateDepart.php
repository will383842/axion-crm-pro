<?php

namespace App\Envoi\Creation;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Carbon;

/** Date de départ d'une campagne (`contenu.debut_le`) : une date de calendrier, lue et dite à l'heure de Paris. */
final class DateDepart
{
    private const FUSEAU = 'Europe/Paris';

    /** null : illisible, ou relative (« tomorrow » changerait à chaque lecture). Sans fuseau écrit, l'heure est celle de Paris. */
    public static function lire(mixed $valeur): ?DateTimeImmutable
    {
        if (! is_string($valeur) || preg_match('/^\d{4}-\d{2}-\d{2}(?!\d)/', $valeur) !== 1) {
            return null;
        }
        try {
            return new DateTimeImmutable($valeur, new DateTimeZone(self::FUSEAU));
        } catch (\Exception) {
            return null;
        }
    }

    /**
     * LA date de départ d'une campagne, seule lue par l'affichage, la préparation, le re-étalement et le séquenceur : celle du geste
     * « Changer la date » (`envoi_prevu_le`) si elle existe, sinon celle de la saisie validée. null : aucune date, départ dès la validation.
     *
     * @param  \stdClass  $campagne  au moins `envoi_prevu_le` et `saisie`
     */
    public static function deCampagne(\stdClass $campagne): ?DateTimeImmutable
    {
        if ($campagne->envoi_prevu_le !== null) {
            return new DateTimeImmutable((string) $campagne->envoi_prevu_le);
        }
        $contenu = (json_decode((string) $campagne->saisie, true) ?: [])['contenu'] ?? [];

        return is_array($contenu) ? self::lire($contenu['debut_le'] ?? null) : null;
    }

    /**
     * Ce qui empêche de partir à cette date, à dire à la personne ; null si elle est à venir, absente, ou remplacée par un départ immédiat.
     *
     * @param  array<string, mixed>  $contenu
     */
    public static function motifPassee(array $contenu): ?string
    {
        if (($contenu['depart_immediat'] ?? null) === true || ! isset($contenu['debut_le'])) {
            return null;
        }
        $le = self::lire($contenu['debut_le']);
        if ($le === null) {
            return 'La date de départ est illisible : choisissez une nouvelle date, ou le départ au clic sur « Lancer ».';
        }

        return $le > Carbon::now() ? null : 'La date de départ est passée (' . $le->setTimezone(new DateTimeZone(self::FUSEAU))->format('d/m/Y \à H:i')
            . ', heure de Paris) : choisissez une nouvelle date, ou le départ au clic sur « Lancer ».';
    }
}
