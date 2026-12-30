<?php

namespace App\Crm\Referentiels;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Le référentiel des communes (table `communes`, commune à tous les espaces) :
 * chargement, et « quelles communes à moins de N km de celle-ci ? ».
 *
 * Le fichier `resources/referentiels/communes.json` vient des données publiques
 * de l'État (source, licence et date : `resources/referentiels/LISEZMOI.md`).
 */
final class Communes
{
    public const KM_MIN = 1;

    public const KM_MAX = 100;

    /** Code INSEE d'une commune (« 2A »/« 2B » pour la Corse). */
    public const CODE = '/^(\d{2}|2[AB])\d{3}$/D';

    /** Communes à arrondissements : les fiches portent le code de l'arrondissement. */
    private const ARRONDISSEMENTS = ['75056' => [75101, 75120], '69123' => [69381, 69389], '13055' => [13201, 13216]];

    /**
     * Les codes donnés, plus les arrondissements de Paris, Lyon et Marseille
     * quand la ville entière est citée.
     *
     * @param  list<string>  $codes
     * @return list<string>
     */
    public static function avecArrondissements(array $codes): array
    {
        $tous = $codes;
        foreach ($codes as $code) {
            if (isset(self::ARRONDISSEMENTS[$code])) {
                array_push($tous, ...array_map(strval(...), range(...self::ARRONDISSEMENTS[$code])));
            }
        }

        return array_values(array_unique($tous));
    }

    public static function existe(string $code): bool
    {
        return DB::table('communes')->where('code_insee', $code)->exists();
    }

    /**
     * Les communes dont le centre est à `$km` au plus (à vol d'oiseau) du
     * centre de `$centre`, lui compris. Centre inconnu : liste vide — le
     * critère est refusé en amont, jamais élargi.
     *
     * @return list<string>
     */
    public static function autour(string $centre, int $km): array
    {
        $point = DB::table('communes')->where('code_insee', $centre)->first(['latitude', 'longitude']);
        if ($point === null) {
            return [];
        }
        // Formule de haversine, rayon terrestre moyen 6 371 km.
        $codes = array_values(DB::table('communes')->whereRaw(
            '12742 * asin(least(1, sqrt(power(sin(radians(latitude - ?) / 2), 2)'
            . ' + cos(radians(?)) * cos(radians(latitude)) * power(sin(radians(longitude - ?) / 2), 2)))) <= ?',
            [$point->latitude, $point->latitude, $point->longitude, $km],
        )->pluck('code_insee')->all());

        // La ville de départ est prise entière. Une autre ville à
        // arrondissements retenue par son seul centre les vaut tous, sauf si le
        // fichier les porte : chacun est alors jugé sur le sien.
        $tous = self::avecArrondissements([$centre]);
        foreach ($codes as $code) {
            $bornes = self::ARRONDISSEMENTS[$code] ?? null;
            $juges = $bornes !== null && DB::table('communes')->whereBetween('code_insee', array_map(strval(...), $bornes))->exists();
            array_push($tous, ...($juges ? [$code] : self::avecArrondissements([$code])));
        }

        return array_values(array_unique(array_map(strval(...), $tous)));
    }

    /**
     * Charge un fichier au format de l'interface publique des communes
     * (`geo.api.gouv.fr/communes`, champs `code, nom, codesPostaux,
     * codeDepartement, codeRegion, centre`). Tout est vérifié AVANT d'écrire ;
     * les lignes déjà là sont mises à jour, aucune n'est retirée.
     *
     * @return array{chargees: int, sans_centre: int}
     *
     * @throws InvalidArgumentException fichier illisible, vide ou mal formé
     */
    public static function charger(string $chemin): array
    {
        $lu = is_file($chemin) ? json_decode((string) file_get_contents($chemin), true) : null;
        if (! is_array($lu) || $lu === [] || ! array_is_list($lu)) {
            throw new InvalidArgumentException('fichier absent, vide ou qui n\'est pas une liste JSON de communes');
        }

        $lignes = [];
        $sansCentre = 0;
        foreach ($lu as $rang => $commune) {
            $code = $commune['code'] ?? null;
            $nom = $commune['nom'] ?? null;
            if (! is_string($code) || preg_match(self::CODE, $code) !== 1 || ! is_string($nom) || trim($nom) === '') {
                throw new InvalidArgumentException("commune n° {$rang} : code ou nom mal formé");
            }
            if (! isset($commune['centre'])) {
                $sansCentre++;

                continue;
            }
            $point = $commune['centre']['coordinates'] ?? null;
            [$lon, $lat] = is_array($point) && array_is_list($point) && count($point) === 2 ? $point : [null, null];
            if (! (is_int($lon) || is_float($lon)) || ! (is_int($lat) || is_float($lat)) || abs($lat) > 90 || abs($lon) > 180) {
                throw new InvalidArgumentException("commune n° {$rang} : centre mal formé");
            }
            $postaux = array_filter((array) ($commune['codesPostaux'] ?? []), static fn ($cp): bool => is_string($cp) && preg_match('/^\d{5}$/D', $cp) === 1);
            $lignes[$code] = [
                'code_insee' => $code,
                'nom' => $nom,
                'nom_sans_accents' => trim((string) preg_replace('/[^a-z0-9]+/', ' ', Str::lower(Str::ascii($nom)))),
                'codes_postaux' => '{' . implode(',', $postaux) . '}',
                'departement' => $commune['codeDepartement'] ?? null,
                'region' => $commune['codeRegion'] ?? null,
                'latitude' => $lat,
                'longitude' => $lon,
            ];
        }

        DB::transaction(function () use ($lignes): void {
            foreach (array_chunk(array_values($lignes), 1000) as $paquet) {
                DB::table('communes')->upsert($paquet, ['code_insee']);
            }
        });

        return ['chargees' => count($lignes), 'sans_centre' => $sansCentre];
    }
}
