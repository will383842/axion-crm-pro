<?php

namespace App\Crm\Listes;

use App\Crm\Gestes\ContactPris;
use App\Crm\Opposition\OppositionsExport;
use App\Crm\Opposition\StatutTelephone;
use App\Crm\Presse\ContactsPodcast;
use App\Crm\Sites\QuarantaineSite;
use App\Models\Company;
use App\Models\Journalist;
use App\Models\Media;
use App\Support\MasquageCoordonnees;
use App\Support\WorkspaceContext;
use Closure;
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
     * @param  array<int, Journalist>  $lignes  pas encore masquées, `etat_telephone` posé
     * @return array<int, array<string, mixed>> par identifiant de journaliste
     */
    public static function journalistes(string $espace, array $lignes): array
    {
        $masque = MasquageCoordonnees::requis();
        $verdicts = $masque ? [] : self::verdictsJournalistes($espace, $lignes);
        $fiches = [];
        foreach ($lignes as $j) {
            $v = $verdicts[$j->id] ?? ['email' => null, 'telephone' => null, 'linkedin' => null];
            $appel = $j->getAttribute('etat_telephone');
            if ($appel !== null && $appel !== StatutTelephone::OUVERT) {
                $v['telephone'] = $appel === StatutTelephone::INCONNU ? 'inconnu' : 'oppose';
            }
            if ($j->opt_out) {
                $v = ['email' => 'oppose', 'telephone' => 'oppose', 'linkedin' => 'oppose'];
            }
            $fiches[$j->id] = ['canaux' => [
                'telephone' => self::canal($masque, $v['telephone'], $j->phone),
                'linkedin' => self::canal($masque, $v['linkedin'], self::profil($j)),
                'email' => self::canal($masque, $v['email'], $j->email),
            ]];
        }

        return $fiches;
    }

    /**
     * Comme {@see poserSurMedias}. Le média inclus à la demande (`include=media`) perd aussi ses coordonnées.
     *
     * @param  array<int, Journalist>  $lignes
     * @param  array<int, array<string, mixed>>  $fiches
     */
    public static function poserSurJournalistes(string $espace, array $lignes, array $fiches, ?string $moi): void
    {
        $pris = ContactPris::pour($espace, 'journaliste', array_values(array_map(static fn (Journalist $j): int => $j->id, $lignes)), $moi);
        foreach ($lignes as $j) {
            $j->setAttribute('canaux', $fiches[$j->id]['canaux']);
            $j->setAttribute('principal', null);
            $j->setAttribute('contact_pris', $pris[$j->id] ?? null);
            $j->makeHidden(['email', 'phone', 'socials', 'linkedin_slug', 'lien_linkedin', 'source_url']);
            if ($j->relationLoaded('media')) {
                $j->media?->makeHidden(['email', 'phone', 'socials']);
            }
        }
    }

    /**
     * Filtres « a un téléphone » et « a un LinkedIn » : comme {@see mediasARetirer}.
     *
     * @param  array<int, Journalist>  $lignes
     * @param  array<array-key, mixed>  $filtres
     * @return array<int, true>
     */
    public static function journalistesARetirer(string $espace, array $lignes, array $filtres): array
    {
        $vises = array_keys(array_filter([
            'telephone' => filter_var($filtres['a_telephone'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'linkedin' => filter_var($filtres['a_linkedin'] ?? false, FILTER_VALIDATE_BOOLEAN),
        ]));
        $retirees = [];
        foreach ($vises === [] ? [] : self::verdictsJournalistes($espace, $lignes) as $id => $v) {
            foreach ($vises as $canal) {
                if ($v[$canal] === 'oppose') {
                    $retirees[$id] = true;
                }
            }
        }
        foreach ($vises === [] ? [] : $lignes as $j) {
            if ($j->opt_out) {
                $retirees[$j->id] = true;
            }
        }

        return $retirees;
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
     * @param  array<int, Media>  $lignes
     * @return array<int, array{email: ?string, telephone: ?string, linkedin: ?string}> `null` : ouvert
     */
    private static function verdicts(string $espace, array $lignes): array
    {
        return self::porte($espace, array_values(array_map(static fn (Media $m): int => $m->id, $lignes)), static function () use ($espace, $lignes): array {
            $sirens = self::sirens($espace, array_map(static fn (Media $m): ?int => $m->company_id, $lignes));
            $copies = array_map(static fn (Media $m): stdClass => (object) [
                'id' => $m->id, 'email' => $m->email, 'phone' => $m->phone, 'siren' => $m->siren,
                'siren_lie' => $sirens[$m->company_id] ?? null, 'fiche_id' => $m->company_id, 'media_ref' => $m->id,
            ], $lignes);
            // Adresse d'un site deviné non vérifié : elle ne sort pas de l'export, elle n'est pas proposée ici.
            $quarantaine = DB::table('media')->whereNull('deleted_at')->whereIn('id', array_column($copies, 'id'))->whereRaw(QuarantaineSite::mediaSql('media'))->pluck('id');

            return [array_values($copies), $quarantaine->flip()->all()];
        });
    }

    /**
     * @param  array<int, Journalist>  $lignes
     * @return array<int, array{email: ?string, telephone: ?string, linkedin: ?string}>
     */
    private static function verdictsJournalistes(string $espace, array $lignes): array
    {
        return self::porte($espace, array_values(array_map(static fn (Journalist $j): int => $j->id, $lignes)), static function () use ($espace, $lignes): array {
            $ids = array_values(array_filter(array_map(static fn (Journalist $j): ?int => $j->media_id, $lignes)));
            $medias = $ids === [] ? collect() : Media::withTrashed()->where('workspace_id', $espace)->whereIn('id', $ids)->get(['id', 'siren', 'company_id'])->keyBy('id');
            $sirens = self::sirens($espace, $medias->pluck('company_id')->all());
            $copies = array_map(static function (Journalist $j) use ($medias, $sirens): stdClass {
                $media = $medias->get($j->media_id);

                return (object) [
                    'id' => $j->id, 'email' => $j->email, 'phone' => $j->phone, 'contact_id' => $j->contact_id,
                    'siren' => $media?->siren, 'siren_lie' => $sirens[$media?->company_id] ?? null,
                    'linkedin_url' => self::profil($j), 'fiche_id' => $j->company_id, 'fiche_liee' => $media?->company_id, 'media_ref' => $j->media_id,
                ];
            }, $lignes);
            $quarantaine = DB::table('journalists')->whereNull('deleted_at')->whereIn('id', array_column($copies, 'id'))->whereRaw(QuarantaineSite::journalisteSql('journalists'))->pluck('id');

            return [array_values($copies), $quarantaine->flip()->all()];
        });
    }

    /**
     * La porte de l'export (`OppositionsExport`), sur des COPIES : ce que le fichier ne sortirait pas est fermé ici.
     *
     * @param  list<int>  $ids
     * @param  Closure(): array{0: list<stdClass>, 1: array<int, mixed>}  $lire  copies, et adresses en quarantaine
     * @return array<int, array{email: ?string, telephone: ?string, linkedin: ?string}>
     */
    private static function porte(string $espace, array $ids, Closure $lire): array
    {
        if ($ids === []) {
            return [];
        }
        try {
            return WorkspaceContext::run($espace, static function () use ($espace, $lire): array {
                [$copies, $quarantaine] = $lire();
                $numeros = array_column(array_map(static fn (stdClass $c): array => (array) $c, $copies), 'phone', 'id');
                $gardees = (new OppositionsExport($espace, ecarterApporteurs: false))->fermerLignes(collect($copies), numeros: true)->keyBy('id');

                $verdicts = [];
                foreach ($numeros as $id => $numero) {
                    $g = $gardees->get($id);
                    $verdicts[(int) $id] = [
                        'email' => $g === null ? 'oppose' : (isset($quarantaine[$id]) ? 'inconnu' : null),
                        'telephone' => $g === null || ($g->phone === null && $numero !== null) ? 'oppose' : null,
                        'linkedin' => $g === null ? 'oppose' : null,
                    ];
                }

                return $verdicts;
            });
        } catch (Throwable) {
            // Lecture impossible (déjà journalisée par la porte) : jamais « ouvert ».
            return array_fill_keys($ids, ['email' => 'inconnu', 'telephone' => 'inconnu', 'linkedin' => 'inconnu']);
        }
    }

    /**
     * @param  array<int, mixed>  $fiches
     * @return array<int, ?string> SIREN par fiche entreprise
     */
    private static function sirens(string $espace, array $fiches): array
    {
        $fiches = array_values(array_unique(array_filter($fiches)));

        // Corbeille comprise, exprès : l'opposition d'une fiche écartée ferme toujours.
        return $fiches === [] ? [] : Company::withTrashed()->where('workspace_id', $espace)->whereIn('id', $fiches)->pluck('siren', 'id')->all();
    }

    private static function profil(Journalist $j): ?string
    {
        return trim((string) $j->linkedin_slug) === '' ? null : 'https://www.linkedin.com/in/' . $j->linkedin_slug;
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
