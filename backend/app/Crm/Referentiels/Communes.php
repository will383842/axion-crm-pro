<?php

namespace App\Crm\Referentiels;

use Illuminate\Database\Query\Builder;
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

    /** Les arrondissements : une ville entière se compte une fois. */
    private const CODE_ARRONDISSEMENT = '^(751[0-2][0-9]|6938[1-9]|132(0[1-9]|1[0-6]))$';

    /**
     * Communes dont le nom, ou l'un de ses mots, commence par `$saisie`
     * (accents ignorés, « st » valant « saint »), ou dont un code postal
     * commence par elle. D'abord le nom exact, puis ceux qui COMMENCENT par la
     * saisie, et à égalité la plus peuplée. Sans population (absente du fichier,
     * ou pas encore chargée) : un code postal en « 000 » (chef-lieu) et le nombre
     * de codes postaux en tiennent lieu, puis la longueur du nom.
     *
     * @return list<array{code: string, nom: string, codes_postaux: list<string>, departement: ?string}>
     */
    public static function chercher(string $saisie): array
    {
        $saisie = trim($saisie);
        $requete = DB::table('communes')->whereRaw('code_insee !~ ?', [self::CODE_ARRONDISSEMENT]);
        if (preg_match('/^\d{2,5}$/D', $saisie) === 1) {
            $requete->whereRaw('EXISTS (SELECT 1 FROM unnest(codes_postaux) cp WHERE cp LIKE ?)', [$saisie . '%']);
        } else {
            $nom = self::sansAccents($saisie);
            if ($nom === '') {
                return [];
            }
            $nom = (string) preg_replace(['/\bst\b/', '/\bste\b/'], ['saint', 'sainte'], $nom);
            $requete->whereRaw('(nom_sans_accents LIKE ? OR nom_sans_accents LIKE ?)', [$nom . '%', '% ' . $nom . '%'])
                ->orderByRaw('nom_sans_accents <> ?', [$nom])->orderByRaw('nom_sans_accents NOT LIKE ?', [$nom . '%']);
        }

        return self::enListe($requete
            ->orderByRaw('population DESC NULLS LAST')
            ->orderByRaw("NOT (code_insee IN ('75056', '69123', '13055') OR EXISTS (SELECT 1 FROM unnest(codes_postaux) cp WHERE cp LIKE '%000'))")
            ->orderByRaw('cardinality(codes_postaux) DESC')->orderByRaw('length(nom)')->orderBy('nom')->orderBy('code_insee')->limit(20));
    }

    /**
     * @param  list<string>  $codes
     * @return list<array{code: string, nom: string, codes_postaux: list<string>, departement: ?string}>
     */
    public static function lire(array $codes): array
    {
        return self::enListe(DB::table('communes')->whereIn('code_insee', $codes)->orderBy('code_insee'));
    }

    /** Le nombre des AUTRES communes à `$km` au plus de `$centre` (arrondissements non comptés). */
    public static function autresAutour(string $centre, int $km): int
    {
        return DB::table('communes')->whereIn('code_insee', self::autour($centre, $km))
            ->where('code_insee', '<>', $centre)->whereRaw('code_insee !~ ?', [self::CODE_ARRONDISSEMENT])->count();
    }

    /** @return list<array{code: string, nom: string, codes_postaux: list<string>, departement: ?string}> */
    private static function enListe(Builder $requete): array
    {
        return array_values($requete->get(['code_insee', 'nom', 'codes_postaux', 'departement'])->map(static fn (object $c): array => [
            'code' => (string) $c->code_insee,
            'nom' => (string) $c->nom,
            'codes_postaux' => array_values(array_filter(explode(',', trim((string) $c->codes_postaux, '{}')))),
            'departement' => $c->departement,
        ])->all());
    }

    /** La forme de `nom_sans_accents`. */
    private static function sansAccents(string $texte): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', Str::lower(Str::ascii($texte))));
    }

    /**
     * Charge un fichier au format de l'interface publique des communes
     * (`geo.api.gouv.fr/communes`, champs `code, nom, codesPostaux,
     * codeDepartement, codeRegion, centre`, et `population` facultative). Tout ou
     * rien : une entrée mal formée refuse le fichier entier. Les lignes déjà là
     * sont mises à jour, aucune n'est retirée.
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

        // Écrit paquet par paquet, chaque entrée rendue aussitôt : le fichier lu et
        // toutes les lignes ne tiendraient pas ensemble dans les 128 Mo d'une
        // commande. Une seule transaction : une entrée refusée annule tout.
        return DB::transaction(static function () use (&$lu): array {
            $codes = [];
            $paquet = [];
            $sansCentre = 0;
            // Avec son décalage : la session de base n'est pas forcément à l'heure de l'application.
            $maintenant = now()->format('Y-m-d H:i:sP');
            foreach (array_keys($lu) as $rang) {
                $ligne = self::ligne($rang, $lu[$rang], $maintenant);
                unset($lu[$rang]);
                if ($ligne === null) {
                    $sansCentre++;

                    continue;
                }
                $codes[$ligne['code_insee']] = true;
                $paquet[$ligne['code_insee']] = $ligne;
                if (count($paquet) === 1000) {
                    DB::table('communes')->upsert(array_values($paquet), ['code_insee']);
                    $paquet = [];
                }
            }
            if ($paquet !== []) {
                DB::table('communes')->upsert(array_values($paquet), ['code_insee']);
            }

            return ['chargees' => count($codes), 'sans_centre' => $sansCentre];
        });
    }

    /**
     * La ligne de table d'une entrée du fichier ; `null` si elle n'a pas de centre.
     *
     * @return array<string, mixed>|null
     *
     * @throws InvalidArgumentException entrée mal formée
     */
    private static function ligne(int $rang, mixed $commune, string $maintenant): ?array
    {
        $code = $commune['code'] ?? null;
        $nom = $commune['nom'] ?? null;
        if (! is_string($code) || preg_match(self::CODE, $code) !== 1 || ! is_string($nom) || trim($nom) === '') {
            throw new InvalidArgumentException("commune n° {$rang} : code ou nom mal formé");
        }
        if (! isset($commune['centre'])) {
            return null;
        }
        $point = $commune['centre']['coordinates'] ?? null;
        [$lon, $lat] = is_array($point) && array_is_list($point) && count($point) === 2 ? $point : [null, null];
        if (! (is_int($lon) || is_float($lon)) || ! (is_int($lat) || is_float($lat)) || abs($lat) > 90 || abs($lon) > 180) {
            throw new InvalidArgumentException("commune n° {$rang} : centre mal formé");
        }
        $population = $commune['population'] ?? null;
        if ($population !== null && (! is_int($population) || $population < 0 || $population > 2_147_483_647)) {
            throw new InvalidArgumentException("commune n° {$rang} : population mal formée");
        }
        $postaux = array_filter((array) ($commune['codesPostaux'] ?? []), static fn ($cp): bool => is_string($cp) && preg_match('/^\d{5}$/D', $cp) === 1);

        return [
            'code_insee' => $code,
            'nom' => $nom,
            'nom_sans_accents' => self::sansAccents($nom),
            'codes_postaux' => '{' . implode(',', $postaux) . '}',
            'departement' => $commune['codeDepartement'] ?? null,
            'region' => $commune['codeRegion'] ?? null,
            'latitude' => $lat,
            'longitude' => $lon,
            'population' => $population,
            'chargee_le' => $maintenant,
        ];
    }

    /**
     * Ce qui est chargé. `dernier_chargement` est en UTC, `null` si rien ne l'a
     * daté (aucune commune, ou chargement antérieur à la colonne).
     *
     * @return array{chargees: int, avec_population: int, dernier_chargement: ?string}
     */
    public static function etat(): array
    {
        $lu = DB::table('communes')->selectRaw(
            'count(*) AS chargees, count(population) AS avec_population,'
            . " to_char(max(chargee_le) AT TIME ZONE 'UTC', 'DD/MM/YYYY \"à\" HH24:MI') AS dernier",
        )->first();

        return [
            'chargees' => (int) ($lu->chargees ?? 0),
            'avec_population' => (int) ($lu->avec_population ?? 0),
            'dernier_chargement' => isset($lu->dernier) ? (string) $lu->dernier : null,
        ];
    }
}
