<?php

namespace App\Crm\Listes;

use App\Crm\Gestes\ContactPris;
use App\Crm\Opposition\OppositionsExport;
use App\Crm\Presse\ContactsPodcast;
use App\Crm\Sites\QuarantaineSite;
use App\Models\Company;
use App\Models\Media;
use App\Support\MasquageCoordonnees;
use App\Support\WorkspaceContext;
use Illuminate\Database\Eloquent\Collection as Modeles;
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
     * @return array<int, array<string, mixed>> par identifiant de média : `canaux`, et `animateur` d'un podcast
     */
    public static function medias(string $espace, array $lignes): array
    {
        $masque = MasquageCoordonnees::requis();
        $podcasts = array_filter($lignes, static fn (Media $m): bool => $m->media_type === 'podcast');
        $verdicts = $masque ? [] : self::verdicts($espace, $lignes);
        $fiches = self::podcasts($espace, $podcasts, $masque, $verdicts);
        foreach ($lignes as $m) {
            if ($m->media_type === 'podcast') {
                continue;
            }
            $v = $verdicts[$m->id] ?? ['email' => null, 'telephone' => null];
            $site = (string) ($m->getAttribute('site_verifie') ?? '');
            $aVerifier = $site === '' && trim((string) $m->website) !== '';
            $fiches[$m->id] = ['canaux' => [
                'site' => self::canal(false, null, $aVerifier ? $m->website : $site) + ($aVerifier ? ['a_verifier' => true] : []),
                'telephone' => self::canal($masque, $v['telephone'], $m->phone),
                'email' => self::canal($masque, $v['email'], $m->email),
            ]];
        }

        return $fiches;
    }

    /**
     * Les contacts PUBLIÉS : les liens posés par la liste (`liens_publies`), et l'adresse « à demander » à la fiche,
     * jamais envoyée ici. Un contact opposé ferme les trois, comme la porte d'export (organisation « ne pas démarcher »).
     *
     * @param  array<int, Media>  $lignes
     * @param  array<int, array{email: ?string, telephone: ?string}>  $verdicts
     * @return array<int, array<string, mixed>>
     */
    private static function podcasts(string $espace, array $lignes, bool $masque, array $verdicts): array
    {
        $releves = self::releves($espace, $lignes);
        $publies = ContactsPodcast::publies($espace, $releves);
        $fiches = [];
        foreach ($lignes as $m) {
            $publie = $publies[$m->id] ?? null;
            $v = $verdicts[$m->id] ?? ['email' => null, 'telephone' => null];
            // Numéro « inconnu » : porte illisible. La quarantaine de `media.email` ne concerne pas les contacts publiés.
            $ferme = match (true) {
                $v['email'] === 'oppose' => 'oppose',
                $v['telephone'] === 'inconnu' => 'inconnu',
                $publie === null && self::aDesContacts($releves[$m->id]) => 'oppose',
                default => null,
            };
            $liens = (array) $m->getAttribute('liens_publies');
            $linkedin = $liens['linkedin'] ?? $liens['linkedin_a_verifier'] ?? null;
            $adresse = ($publie['email'] ?? $publie['autres_emails'] ?? null) !== null;
            $fiches[$m->id] = [
                'canaux' => [
                    'youtube' => self::canal($masque, $ferme, $liens['chaine_youtube'] ?? null),
                    'linkedin' => self::canal($masque, $ferme, $linkedin)
                        + (! $masque && $ferme === null && $linkedin !== null && ($liens['linkedin'] ?? null) === null ? ['a_verifier' => true] : []),
                    'email' => $masque ? ['etat' => 'masque'] : ['etat' => $ferme ?? ($adresse ? 'a_demander' : 'absent')],
                ],
                'animateur' => $ferme === null ? ($publie['podcasteur'] ?? null) : null,
            ];
        }

        return $fiches;
    }

    /**
     * Les relevés de l'espace, par identifiant de média.
     *
     * @param  array<int, Media>  $lignes
     * @return array<int, array<string, mixed>>
     */
    private static function releves(string $espace, array $lignes): array
    {
        (new Modeles(array_values($lignes)))->loadMissing('podcast');
        $releves = [];
        foreach ($lignes as $m) {
            $releve = $m->podcast;
            $releves[$m->id] = $releve !== null && $releve->workspace_id === $espace ? $releve->getAttributes() : [];
        }

        return $releves;
    }

    /** @param array<string, mixed> $releve */
    private static function aDesContacts(array $releve): bool
    {
        return array_filter(array_intersect_key($releve, array_flip(ContactsPodcast::COLONNES)), static fn ($v): bool => $v !== null) !== [];
    }

    /**
     * Pose `canaux`, `principal` et `contact_pris`, et retire les coordonnées brutes. À appeler APRÈS le masquage.
     *
     * @param  array<int, Media>  $lignes
     * @param  array<int, array<string, mixed>>  $fiches
     */
    public static function poserSurMedias(string $espace, array $lignes, array $fiches, ?string $moi): void
    {
        $pris = ContactPris::pour($espace, 'media', array_values(array_map(static fn (Media $m): int => $m->id, $lignes)), $moi);
        foreach ($lignes as $m) {
            foreach ($fiches[$m->id] as $cle => $valeur) {
                $m->setAttribute($cle, $valeur);
            }
            $m->setAttribute('principal', null);
            $m->setAttribute('contact_pris', $pris[$m->id] ?? null);
            $m->makeHidden(['email', 'email_confidence', 'phone', 'socials', 'liens_publies']);
            $m->podcast?->makeHidden(['adresse_sur_la_fiche', 'presentation', 'format_preuve', 'pays_preuve']);
        }
    }

    /**
     * Filtres « a un e-mail », « a un téléphone », e-mail publié d'un podcast et recherche par animateur : la présence
     * est lue en base, les lignes fermées depuis sont retirées après lecture, par la liste comme par l'export.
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
        $publiee = ($filtres['coordonnee'] ?? null) === 'email';
        $nom = self::texte($filtres['nom'] ?? null);
        $parContact = $publiee || ($nom !== '' && ! MasquageCoordonnees::requis());
        $podcasts = array_filter($lignes, static fn (Media $m): bool => $m->media_type === 'podcast');
        $juges = $vises !== [] ? $lignes : ($parContact ? $podcasts : []);
        $verdicts = self::verdicts($espace, $juges);
        $retirees = [];
        foreach ($verdicts as $id => $v) {
            foreach ($vises as $canal) {
                if ($v[$canal] === 'oppose') {
                    $retirees[$id] = true;
                }
            }
        }

        if (! $parContact) {
            return $retirees;
        }
        $releves = self::releves($espace, $podcasts);
        $fermes = array_filter(
            array_diff_key($releves, ContactsPodcast::publies($espace, $releves)),
            static fn (array $releve): bool => self::aDesContacts($releve),
        );
        // Fermé par la porte d'export (organisation opposée), même sans contact publié : la liste suit le fichier.
        $fermes += array_filter($releves, static fn (int $id): bool => ($verdicts[$id]['email'] ?? null) === 'oppose', ARRAY_FILTER_USE_KEY);
        if ($fermes === []) {
            return $retirees;
        }
        // Trouvé par le nom du podcast, la ligne reste : seul l'animateur refusé ne doit pas la désigner.
        $parLeNom = $publiee ? [] : DB::table('media')->where('workspace_id', $espace)->whereNull('deleted_at')->whereIn('id', array_keys($fermes))
            ->whereRaw('lower(unaccent(name)) LIKE lower(unaccent(?))', [self::motif($nom)])->pluck('id')->flip()->all();

        return $retirees + array_fill_keys(array_keys(array_diff_key($fermes, $parLeNom)), true);
    }

    public static function texte(mixed $valeur): string
    {
        // Le filtre découpe à la virgule : on recolle.
        return trim(implode(',', array_filter((array) $valeur, is_string(...))));
    }

    public static function motif(string $texte): string
    {
        return '%' . addcslashes($texte, '%_\\') . '%';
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
                // Corbeille comprise, exprès : l'opposition d'une fiche écartée ferme toujours.
                $sirens = $fiches === [] ? [] : Company::withTrashed()->where('workspace_id', $espace)->whereIn('id', $fiches)->pluck('siren', 'id')->all();
                // Adresse d'un site deviné non vérifié : elle ne sort pas de l'export, elle n'est pas proposée ici.
                $quarantaine = DB::table('media')->whereNull('deleted_at')->whereIn('id', $ids)->whereRaw(QuarantaineSite::mediaSql('media'))->pluck('id')->flip()->all();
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
