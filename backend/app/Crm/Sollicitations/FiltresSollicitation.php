<?php

namespace App\Crm\Sollicitations;

use App\Models\Company;
use App\Models\Contact;
use App\Socle\Produits\ProduitsEspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Spatie\QueryBuilder\AllowedFilter;

/**
 * `filter[jamais_contactee]`, `filter[contactee_depuis]` (1 à 730 jours) et `filter[campagne]`, même définition d'une sollicitation que
 * {@see DerniereSollicitation} : entreprises avec leurs fiches fusionnées, personnes par leurs seules inscriptions. Partagés par les
 * listes et l'export. Une valeur incomprise ne rend AUCUNE fiche, et {@see refus} dit pourquoi : un critère n'est jamais ignoré.
 */
final class FiltresSollicitation
{
    public const JOURS_MAX = 730;

    private const CLES = ['jamais_contactee', 'contactee_depuis', 'campagne'];

    private const OUI = ['1', 1, true, 'true', 'oui'];

    private const NON = ['', '0', 0, false, 'false', 'non', null];

    /** Pourquoi ces filtres ne peuvent pas s'appliquer, en clair ; `null` s'ils le peuvent. Lu par les listes et l'export AVANT toute lecture. */
    public static function refus(Request $r, string $ws): ?string
    {
        $filtres = $r->input('filter');
        $poses = array_filter(array_intersect_key(is_array($filtres) ? $filtres : [], array_flip(self::CLES)), static fn (mixed $v): bool => $v !== null && $v !== '');
        if ($poses === []) {
            return null;
        }
        foreach ($poses as $cle => $valeur) {
            if (! self::compris($cle, $valeur)) {
                return match ($cle) {
                    'contactee_depuis' => 'Le filtre « Dernier message » attend un nombre de jours, de 1 à ' . self::JOURS_MAX . '.',
                    'campagne' => 'Cette campagne n’est pas reconnue. Choisissez-la de nouveau dans la liste.',
                    default => 'Le filtre « Jamais contactée » n’a pas été compris. Choisissez-le de nouveau.',
                };
            }
        }

        return ProduitsEspace::actif($ws, 'envoi') ? null : 'Les envois ne sont pas ouverts pour votre espace : retirez les filtres sur les envois.';
    }

    /**
     * Une liste numérotée refusée : ni vide muette, ni zéro (`total` inconnu), et le message à afficher. Même forme qu'un nom trop court.
     *
     * @return array<string, mixed>
     */
    public static function reponse(string $message, int $parPage): array
    {
        return [
            'data' => [],
            'meta' => ['total' => null, 'per_page' => $parPage, 'current_page' => 1, 'last_page' => 1, 'suite' => false, 'a_relire' => false],
            'indice' => 'filtre_refuse',
            'message' => $message,
        ];
    }

    /**
     * @param  bool|null  $vaste  reçoit `true` si la liste filtrée est longue à compter (cf. {@see EnsembleSollicite})
     * @return list<AllowedFilter>
     */
    public static function entreprises(?bool &$vaste = null): array
    {
        return self::filtres(EnsembleSollicite::entreprises(...), $vaste);
    }

    /**
     * @param  bool|null  $vaste  comme {@see entreprises}
     * @return list<AllowedFilter>
     */
    public static function contacts(?bool &$vaste = null): array
    {
        return self::filtres(EnsembleSollicite::contacts(...), $vaste);
    }

    private static function compris(string $cle, mixed $valeur): bool
    {
        return match ($cle) {
            'contactee_depuis' => is_scalar($valeur) && ctype_digit((string) $valeur) && (int) $valeur >= 1 && (int) $valeur <= self::JOURS_MAX,
            'campagne' => is_string($valeur) && Str::isUuid($valeur),
            default => in_array($valeur, [...self::OUI, ...self::NON], true),
        };
    }

    /**
     * « Il y a moins de N jours », au calendrier de Paris, comme les dates affichées : un message d'il y a N jours pile n'en est pas.
     * Au jour près : la même condition toute la journée, le total daté reste réutilisable.
     */
    private static function debut(int $jours): string
    {
        return now('Europe/Paris')->startOfDay()->subDays($jours - 1)->toIso8601String();
    }

    /**
     * @param  \Closure(Builder<Company>|Builder<Contact>, string, bool, ?string, ?string): bool  $poser
     * @return list<AllowedFilter>
     */
    private static function filtres(\Closure $poser, ?bool &$vaste): array
    {
        return array_map(static function (string $cle) use ($poser, &$vaste): AllowedFilter {
            return AllowedFilter::callback($cle, static function (Builder $query, mixed $valeur) use ($cle, $poser, &$vaste): void {
                $ws = app()->bound('workspace.id') ? app('workspace.id') : null;
                if ($cle === 'jamais_contactee' && in_array($valeur, self::NON, true)) {
                    return;
                }
                // Envoi non actif : rien n'est lu.
                if (! is_string($ws) || ! self::compris($cle, $valeur) || ! ProduitsEspace::actif($ws, 'envoi')) {
                    $query->whereRaw('1 = 0');

                    return;
                }
                $vaste = $poser($query, $ws, $cle === 'jamais_contactee', $cle === 'contactee_depuis' ? self::debut((int) $valeur) : null, $cle === 'campagne' ? (string) $valeur : null) || $vaste === true;
            });
        }, self::CLES);
    }
}
