<?php

namespace App\Crm\Listes;

use App\Crm\Gestes\ContactPris;
use App\Crm\Opposition\OppositionsExport;
use App\Crm\Sites\QuarantaineSite;
use App\Models\Media;
use App\Support\MasquageCoordonnees;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;
use stdClass;
use Throwable;

/**
 * `vue=fiches` : les coordonnées de la PAGE seulement, en un nombre de requêtes qui ne dépend pas de sa taille.
 * Ordre des états : masque (sans le droit), oppose, inconnu, absent, ouvert. Une valeur ne part que pour `ouvert` ;
 * les colonnes brutes de la ligne sont retirées de la réponse.
 */
final class CoordonneesDePage
{
    /**
     * @param  array<int, Media>  $lignes  pas encore masquées
     * @return array<int, array<string, array<string, mixed>>> canaux par identifiant de média
     */
    public static function medias(string $espace, array $lignes): array
    {
        $masque = MasquageCoordonnees::requis();
        $verdicts = $masque ? [] : self::verdicts($espace, $lignes);
        $canaux = [];
        foreach ($lignes as $m) {
            $v = $verdicts[$m->id] ?? ['email' => null, 'telephone' => null];
            $site = (string) ($m->getAttribute('site_verifie') ?? '');
            $aVerifier = $site === '' && trim((string) $m->website) !== '';
            $canaux[$m->id] = [
                'site' => self::canal(false, null, $aVerifier ? $m->website : $site) + ($aVerifier ? ['a_verifier' => true] : []),
                'telephone' => self::canal($masque, $v['telephone'], $m->phone),
                'email' => self::canal($masque, $v['email'], $m->email),
            ];
        }

        return $canaux;
    }

    /**
     * Pose `canaux`, `principal` et `contact_pris`, et retire les coordonnées brutes. À appeler APRÈS le masquage.
     *
     * @param  array<int, Media>  $lignes
     * @param  array<int, array<string, array<string, mixed>>>  $canaux
     */
    public static function poserSurMedias(string $espace, array $lignes, array $canaux, ?string $moi): void
    {
        $pris = ContactPris::pour($espace, 'media', array_values(array_map(static fn (Media $m): int => $m->id, $lignes)), $moi);
        foreach ($lignes as $m) {
            $m->setAttribute('canaux', $canaux[$m->id]);
            $m->setAttribute('principal', null);
            $m->setAttribute('contact_pris', $pris[$m->id] ?? null);
            $m->makeHidden(['email', 'phone', 'socials', 'liens_publies']);
            $m->podcast?->makeHidden(['adresse_sur_la_fiche', 'presentation', 'format_preuve', 'pays_preuve']);
        }
    }

    /**
     * Filtres « a un e-mail » et « a un téléphone » : la présence est lue en base, les lignes fermées depuis sont
     * retirées après lecture, par la liste comme par l'export.
     *
     * @param  array<int, Media>  $lignes
     * @param  array<array-key, mixed>  $filtres
     * @return array<int, true> les identifiants à retirer
     */
    public static function mediasARetirer(string $espace, array $lignes, array $filtres): array
    {
        $vises = array_keys(array_filter([
            'email' => filter_var($filtres['a_email'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'telephone' => filter_var($filtres['a_telephone'] ?? false, FILTER_VALIDATE_BOOLEAN),
        ]));
        $retirees = [];
        foreach ($vises === [] ? [] : self::verdicts($espace, $lignes) as $id => $v) {
            foreach ($vises as $canal) {
                if ($v[$canal] === 'oppose') {
                    $retirees[$id] = true;
                }
            }
        }

        return $retirees;
    }

    /**
     * La porte de l'export (`OppositionsExport`), sur des COPIES : ce que le fichier ne sortirait pas est fermé ici.
     *
     * @param  array<int, Media>  $lignes
     * @return array<int, array{email: ?string, telephone: ?string}> `null` : ouvert
     */
    private static function verdicts(string $espace, array $lignes): array
    {
        if ($lignes === []) {
            return [];
        }
        try {
            return WorkspaceContext::run($espace, static function () use ($espace, $lignes): array {
                $ids = array_values(array_map(static fn (Media $m): int => $m->id, $lignes));
                $fiches = array_values(array_unique(array_filter(array_map(static fn (Media $m): ?int => $m->company_id, $lignes))));
                $sirens = $fiches === [] ? [] : DB::table('companies')->where('workspace_id', $espace)->whereIn('id', $fiches)->pluck('siren', 'id')->all();
                // Adresse d'un site deviné non vérifié : elle ne sort pas de l'export, elle n'est pas proposée ici.
                $quarantaine = DB::table('media')->whereIn('id', $ids)->whereRaw(QuarantaineSite::mediaSql('media'))->pluck('id')->flip()->all();
                $copies = collect($lignes)->map(static fn (Media $m): stdClass => (object) [
                    'id' => $m->id, 'email' => $m->email, 'phone' => $m->phone, 'siren' => $m->siren,
                    'siren_lie' => $sirens[$m->company_id] ?? null, 'fiche_id' => $m->company_id, 'media_ref' => $m->id,
                ])->values();
                $gardees = (new OppositionsExport($espace, ecarterApporteurs: false))->fermerLignes($copies, numeros: true)->keyBy('id');

                $verdicts = [];
                foreach ($lignes as $m) {
                    $g = $gardees->get($m->id);
                    $verdicts[$m->id] = [
                        'email' => $g === null ? 'oppose' : (isset($quarantaine[$m->id]) ? 'inconnu' : null),
                        'telephone' => $g === null || ($g->phone === null && $m->phone !== null) ? 'oppose' : null,
                    ];
                }

                return $verdicts;
            });
        } catch (Throwable) {
            // Lecture impossible (déjà journalisée par la porte) : jamais « ouvert ».
            return array_fill_keys(array_map(static fn (Media $m): int => $m->id, $lignes), ['email' => 'inconnu', 'telephone' => 'inconnu']);
        }
    }

    /** @return array<string, mixed> */
    private static function canal(bool $masque, ?string $verdict, ?string $valeur): array
    {
        if ($masque) {
            return ['etat' => 'masque'];
        }
        if ($verdict !== null) {
            return ['etat' => $verdict];
        }
        $valeur = trim((string) $valeur);

        return $valeur === '' ? ['etat' => 'absent'] : ['etat' => 'ouvert', 'valeur' => $valeur];
    }
}
