<?php

namespace App\Http\Controllers\Api;

use App\Crm\Gestes\ContactPris;
use App\Crm\Listes\CoordonneesDePage;
use App\Crm\Listes\FiltresCoordonnees;
use App\Crm\Opposition\OppositionsExport;
use App\Crm\Presse\ContactsPodcast;
use App\Crm\Presse\LibellesMedia;
use App\Crm\Presse\SiteMedia;
use App\Crm\Presse\TelephonePresse;
use App\Crm\Sites\QuarantaineSite;
use App\Crm\Sollicitations\FiltresSollicitation;
use App\Crm\Taxonomy;
use App\Models\Media;
use App\Support\CelluleCsv;
use App\Support\FichierCsv;
use App\Support\MasquageCoordonnees;
use App\Support\PanneSansCoordonnee;
use App\Support\PlafondExport;
use App\Support\TriNomMedia;
use App\Support\TriPodcast;
use App\Support\WorkspaceContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use RuntimeException;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\AllowedSort;
use Spatie\QueryBuilder\QueryBuilder;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * API des MÉDIAS (TV, radio, presse, portails, agences, blogs, émissions).
 * Calquée sur {@see CompaniesController} : index paginé + query filtrée partagée
 * avec l'export CSV streamé, scoping workspace explicite, défensif (jamais 500).
 */
class MediaController extends ApiController
{
    /** « En vidéo » : la même règle que la pastille de l'écran (`audioOuVideo`), pour le filtre et pour les nombres. */
    private const EN_VIDEO = 'EXISTS (SELECT 1 FROM media_podcasts p WHERE p.media_id = media.id AND p.workspace_id = media.workspace_id'
        . " AND coalesce(p.video, '') <> 'a_verifier' AND (p.video IN ('oui', 'probable') OR p.format IN ('video', 'les_deux')))";

    private const NOUVEAU = "EXISTS (SELECT 1 FROM media_podcasts p WHERE p.media_id = media.id AND p.workspace_id = media.workspace_id AND p.nouveau = 'oui')";

    public function index(Request $r): JsonResponse
    {
        $perPage = min(100, max(1, (int) $r->query('per_page', 25)));

        if (! Schema::hasTable('media')) {
            return $this->ok([
                'data' => [],
                'meta' => ['total' => 0, 'per_page' => $perPage, 'current_page' => 1, 'last_page' => 1],
            ]);
        }
        if (($refus = FiltresCoordonnees::refus($r)) !== null) {
            return $this->ok(FiltresSollicitation::reponse($refus, $perPage));
        }

        try {
            $page = $this->buildFilteredQuery()
                // Finitions P2 — « + Plus » ou « "Le Journal" » ne remontent
                // plus en tête : le nom est trié sans ses signes de tête
                // (index `idx_media_tri_nom`, voir `TriNomMedia`).
                ->allowedSorts(
                    AllowedSort::custom('name', new TriNomMedia),
                    AllowedSort::custom('note', new TriPodcast('note')),
                    AllowedSort::custom('anciennete', new TriPodcast('premier_episode')),
                    'enriched_at',
                    'created_at',
                    'media_type',
                )
                ->defaultSort(AllowedSort::custom('name', new TriNomMedia))
                ->orderBy('media.id') // départage : une ligne ni répétée ni sautée d'une page à l'autre
                // Lot 3 — le marqueur `site_media` de la fiche liée : la liste ne
                // montre plus que des sites VÉRIFIÉS (cf. `avecSiteVerifie`).
                ->select('media.*')
                ->selectRaw("(SELECT c.metadata -> '" . SiteMedia::CLE . "' FROM companies c WHERE c.id = media.company_id) AS site_media_marqueur")
                ->with('podcast')
                ->paginate($perPage);

            $espace = (string) $this->espaceCourantOuNull();
            $lignes = array_map(fn (Media $m): Media => self::avecSiteVerifie($m), $page->items());
            self::poserLiensPublies($espace, $lignes);
            $retirees = CoordonneesDePage::mediasARetirer($espace, $lignes, (array) $r->query('filter', []));
            $lignes = array_values(array_filter($lignes, fn (Media $m): bool => ! isset($retirees[$m->id])));
            // Lu AVANT le masquage, posé après : `canaux` porte ses propres états.
            $canaux = $r->query('vue') === 'fiches' && $espace !== '' ? CoordonneesDePage::medias($espace, $lignes) : null;
            $masquees = MasquageCoordonnees::masquerSiRequis($lignes);
            if ($canaux !== null) {
                CoordonneesDePage::poserSurMedias($espace, $lignes, $canaux, $r->user()?->id);
            }

            return $this->ok([
                // 🔴 SITE JUMEAU de B12-002 / F36-006. `media.email` est
                // l'equivalent exact de `companies.email_generic`, qui EST
                // masque depuis le correctif : deux colonnes de meme nature,
                // une seule couverte. C'est le motif A-011 dans sa forme la
                // plus pure.
                'data' => $masquees,
                'meta' => [
                    'total' => $page->total(),
                    'per_page' => $page->perPage(),
                    'current_page' => $page->currentPage(),
                    'last_page' => $page->lastPage(),
                    // Vaut pour le compte entier : ne dit rien d'un podcast donné.
                    'liens_masques' => MasquageCoordonnees::requis(),
                ],
            ]);
        } catch (\Throwable $e) {
            PanneSansCoordonnee::journaliser('media.index failed', $e);

            return $this->ok([
                'data' => [],
                'meta' => ['total' => 0, 'per_page' => $perPage, 'current_page' => 1, 'last_page' => 1],
                'degraded' => true,
            ]);
        }
    }

    /**
     * Query filtrée partagée liste (index) ↔ export → l'export = la liste affichée.
     *
     * 🔴 CONSTAT G41-010 (S2), corrige le 2026-08-22. Cette requete de base ne
     * portait AUCUN predicat `workspace_id`. L'unique `where('workspace_id')` du
     * fichier vivait dans `export()` : la LISTE rendait les medias de TOUS les
     * espaces, l'export non. C'est exactement le defaut deja repare dans le
     * controleur voisin `JournalistsController` (P6-API-001) — meme patron, meme
     * fichier a cote, un seul des deux corrige. Motif A-011 dans sa forme la
     * plus pure.
     *
     * Rien ne rattrapait la liste : `App\Models\Media` n'emploie aucun trait de
     * portee par espace, et la RLS Postgres est contournee par le role de
     * connexion de l'application. Le filtre est donc pose ICI, a la source de
     * toutes les lectures du controleur.
     *
     * ⚠️ CE QUI REND CE CORRECTIF SANS PERTE DE DONNEES — mesure du 2026-08-22,
     * pas une supposition. Le risque redoute etait « des lignes creees sans
     * workspace_id disparaitront de l'ecran ». Elles ne peuvent pas exister :
     * `media.workspace_id` est declare `UUID NOT NULL REFERENCES workspaces(id)`
     * (migration `2026_07_06_000002_create_media_and_journalists.php:34`). Et les
     * index composites que le predicat rend enfin utilisables sont deja poses
     * — `media_workspace_type_idx (workspace_id, media_type)`,
     * `media_workspace_dept_idx`, `media_workspace_theme_idx` (memes lignes 66-72).
     *
     * Sans contexte d'espace : on ne rend RIEN. Meme arbitrage que
     * `RgpdRequestsController` — le doute se tranche en faveur du silence,
     * jamais du fail-open.
     *
     * ⚠️ `export()` garde son propre `where('workspace_id', $workspaceId)`. Il
     * est desormais redondant, pas faux : les deux valeurs viennent du meme
     * `app('workspace.id')`. On ne retire pas une serrure parce qu'une autre
     * vient d'etre posee.
     *
     * ⚠️ `@return QueryBuilder<Media>` est OBLIGATOIRE, pas decoratif.
     * `Spatie\QueryBuilder\QueryBuilder` est `@template TModel of Model` : sans
     * le parametre, `TModel` reste non resolu et tout ce qui recoit ensuite le
     * Builder — ici `EligibiliteCampagne::exclureOpposes()`, elle aussi
     * templatee — devient inanalysable. Mesure du 2026-08-21 : c'est la cause
     * de 5 des 38 erreurs PHPStan de la branche.
     *
     * @return QueryBuilder<Media>
     */
    private function buildFilteredQuery(): QueryBuilder
    {
        $espaceCourant = $this->espaceCourantOuNull();

        return QueryBuilder::for(
            Media::query()
                ->whereNull('deleted_at')
                ->when(
                    $espaceCourant !== null && $espaceCourant !== '',
                    fn ($q) => $q->where('workspace_id', $espaceCourant),
                    fn ($q) => $q->whereRaw('1 = 0'),
                ),
        )
            ->allowedFilters(...[
                AllowedFilter::exact('media_type'),
                AllowedFilter::exact('media_family'),
                // V2-53 — catégorie de médias (liste fermée `Taxonomy::MEDIA_CATEGORIES`) ;
                // une catégorie inconnue ne rend rien.
                AllowedFilter::callback('categorie', function ($query, $value) {
                    $types = Taxonomy::MEDIA_CATEGORIES[(string) (is_array($value) ? ($value[0] ?? '') : $value)]['types'] ?? [];
                    $types === [] ? $query->whereRaw('1 = 0') : $query->whereIn('media.media_type', $types);
                }),
                AllowedFilter::exact('email_confidence'),
                AllowedFilter::exact('periodicity'),
                AllowedFilter::exact('editorial_theme'),
                AllowedFilter::exact('diffusion_zone'),
                AllowedFilter::exact('department_code'),
                AllowedFilter::exact('region_code'),
                AllowedFilter::exact('enrich_status'),
                AllowedFilter::exact('source'),
                AllowedFilter::partial('name'),
                // « Il doit avoir » (présentation commune) : la présence est lue en base.
                ...array_map(static fn (string $nom, string $colonne): AllowedFilter => AllowedFilter::callback($nom, function ($query, $value) use ($colonne) {
                    if (filter_var($value, FILTER_VALIDATE_BOOLEAN)) {
                        $query->whereNotNull("media.{$colonne}");
                    }
                }), ['a_email', 'a_telephone'], ['email', 'phone']),
                // Vue Podcasts : thème (contient), note minimale, encore actif
                // (dernier épisode de moins de 6 mois), coordonnée présente.
                AllowedFilter::callback('theme', function ($query, $value) {
                    $texte = implode(',', (array) $value);
                    $query->whereRaw('lower(unaccent(media.editorial_theme)) LIKE lower(unaccent(?))', ['%' . addcslashes($texte, '%_\\') . '%']);
                }),
                AllowedFilter::callback('note_min', function ($query, $value) {
                    $min = filter_var($value, FILTER_VALIDATE_INT);
                    $min === false
                        ? $query->whereRaw('1 = 0')
                        : $query->whereExists(fn ($sq) => self::releve($sq)->where('p.note', '>=', $min));
                }),
                AllowedFilter::callback('actif', function ($query, $value) {
                    $recent = fn ($sq) => self::releve($sq)->where('p.dernier_episode', '>=', now()->subMonthsNoOverflow(6)->toDateString());
                    filter_var($value, FILTER_VALIDATE_BOOLEAN) ? $query->whereExists($recent) : $query->whereNotExists($recent);
                }),
                AllowedFilter::callback('coordonnee', function ($query, $value) {
                    // L'adresse PUBLIÉE du podcast, jamais `media.email`.
                    if ($value === 'email') {
                        $query->whereExists(fn ($sq) => self::releve($sq)->whereRaw('coalesce(p.email, p.autres_emails) IS NOT NULL'));

                        return;
                    }
                    $presente = function ($q): void {
                        $q->whereNotNull('media.email')->orWhereNotNull('media.phone')
                            ->orWhereExists(fn ($sq) => $sq->selectRaw('1')->from('journalists as j')
                                ->whereColumn('j.media_id', 'media.id')->whereColumn('j.workspace_id', 'media.workspace_id')
                                ->whereNull('j.deleted_at')->where('j.opt_out', false)
                                ->where(fn ($c) => $c->whereNotNull('j.email')->orWhereNotNull('j.phone')))
                            // Contacts publiés d'un podcast (à la main seulement).
                            ->orWhereExists(fn ($sq) => self::releve($sq)->whereRaw('coalesce(p.email, p.autres_emails, p.linkedin, p.chaine_youtube) IS NOT NULL'));
                    };
                    filter_var($value, FILTER_VALIDATE_BOOLEAN) ? $query->where($presente) : $query->whereNot($presente);
                }),
                // Vue Podcasts (format final) : nouveau, vidéo, activité, région, radio.
                ...array_map(static fn (string $champ): AllowedFilter => AllowedFilter::callback($champ, function ($query, $value) use ($champ) {
                    $query->whereExists(fn ($sq) => self::releve($sq)->where("p.{$champ}", implode(',', (array) $value)));
                }), ['nouveau', 'radio']),
                // Nom du podcast OU de l'animateur ; le nom seul sans le droit sur les coordonnées.
                AllowedFilter::callback('nom', function ($query, $value) {
                    $motif = CoordonneesDePage::motif(CoordonneesDePage::texte($value));
                    $query->where(function ($q) use ($motif) {
                        $q->whereRaw('lower(unaccent(media.name)) LIKE lower(unaccent(?))', [$motif]);
                        if (! MasquageCoordonnees::requis()) {
                            $q->orWhereExists(fn ($sq) => self::releve($sq)->whereRaw('lower(unaccent(p.podcasteur)) LIKE lower(unaccent(?))', [$motif]));
                        }
                    });
                }),
                // « Audio ou vidéo » : `true` : vidéo sûre ou probable ; `false` :
                // tout le reste ; `audio` ; `a_verifier`.
                AllowedFilter::callback('video', function ($query, $value) {
                    $audio = fn ($sq) => self::releve($sq)->where('p.format', 'audio')->whereRaw("coalesce(p.video, '') IN ('', 'non_trouvee')");
                    match (true) {
                        $value === 'audio' => $query->whereExists($audio),
                        $value === 'a_verifier' => $query->whereRaw('NOT ' . self::EN_VIDEO)->whereNotExists($audio),
                        filter_var($value, FILTER_VALIDATE_BOOLEAN) => $query->whereRaw(self::EN_VIDEO),
                        default => $query->whereRaw('NOT ' . self::EN_VIDEO),
                    };
                }),
                // Avec une chaîne YouTube, avec un LinkedIn (sûr ou à vérifier).
                // Sans droit sur les coordonnées, aucun lien : la liste est vide.
                ...array_map(static fn (string $nom, array $colonnes, string $hote): AllowedFilter => AllowedFilter::callback($nom, function ($query, $value) use ($colonnes, $hote) {
                    if (! filter_var($value, FILTER_VALIDATE_BOOLEAN)) {
                        return;
                    }
                    if (MasquageCoordonnees::requis()) {
                        $query->whereRaw('1 = 0');

                        return;
                    }
                    $motif = ContactsPodcast::adresseDansUnTexte($hote);
                    $query->whereExists(fn ($sq) => self::releve($sq)->where(function ($q) use ($colonnes, $motif) {
                        foreach ($colonnes as $colonne) {
                            $q->orWhereRaw("p.{$colonne} ~* ?", [$motif]);
                        }
                        // « oui » dans `linkedin_a_verifier` : le profil est dans `linkedin`, déjà lu.
                    }));
                }), ['youtube', 'linkedin'], [['chaine_youtube'], ['linkedin', 'linkedin_a_verifier']], [ContactsPodcast::HOTE_YOUTUBE, ContactsPodcast::HOTE_LINKEDIN]),
                // Principale ou secondaire. Une activité contient des virgules :
                // le paramètre découpé est recollé.
                AllowedFilter::callback('activite', function ($query, $value) {
                    $activite = implode(',', (array) $value);
                    $query->whereExists(fn ($sq) => self::releve($sq)->where(fn ($q) => $q->where('p.activite', $activite)
                        ->orWhere('p.autres_activites', 'like', '%' . addcslashes($activite, '%_\\') . '%')));
                }),
                // Code de région : celui du département du média, sinon le nom relevé.
                AllowedFilter::callback('region', function ($query, $value) {
                    $code = implode(',', (array) $value);
                    $nom = (string) LibellesMedia::region($code);
                    $query->where(fn ($q) => $q->where('media.region_code', $code)
                        ->orWhereExists(fn ($sq) => self::releve($sq)->whereRaw('lower(unaccent(p.region)) = lower(unaccent(?))', [$nom])));
                }),
                AllowedFilter::callback('has_website', function ($query, $value) {
                    filter_var($value, FILTER_VALIDATE_BOOLEAN)
                        ? $query->whereNotNull('website')
                        : $query->whereNull('website');
                }),
                AllowedFilter::callback('has_email', function ($query, $value) {
                    filter_var($value, FILTER_VALIDATE_BOOLEAN)
                        ? $query->whereNotNull('email')
                        : $query->whereNull('email');
                }),
                // Lot 3 — « site fiable » = site VÉRIFIÉ par
                // `crm:presse:verifier-sites` (`SiteMedia::STATUTS_VERIFIES`),
                // et non une colonne `website` remplie : beaucoup sont des
                // sites DEVINÉS depuis le nom (« agence.com », « paris.fr »).
                AllowedFilter::callback('site_fiable', function ($query, $value) {
                    $existe = fn ($sq) => $sq->selectRaw('1')->from('companies as c')
                        ->whereColumn('c.id', 'media.company_id')
                        ->whereRaw(SiteMedia::conditionSql('c'));
                    filter_var($value, FILTER_VALIDATE_BOOLEAN)
                        ? $query->whereExists($existe)
                        : $query->whereNotExists($existe);
                }),
            ]);
    }

    /**
     * `liens_publies` des podcasts de la page, contrôlés ensemble (aucune requête
     * par ligne). Les autres médias n'ont pas la clé.
     *
     * @param  array<Media>  $lignes
     */
    private static function poserLiensPublies(string $espace, array $lignes): void
    {
        $releves = [];
        foreach ($lignes as $i => $m) {
            if ($m->media_type === 'podcast') {
                $releve = $m->podcast;
                $releves[$i] = $releve !== null && $releve->workspace_id === $espace ? $releve->getAttributes() : [];
            }
        }
        foreach (ContactsPodcast::liensPublies($espace, $releves) as $i => $liens) {
            $lignes[$i]->setAttribute('liens_publies', $liens);
        }
    }

    /** Le relevé podcast du média courant, dans son espace (sous-requête `EXISTS`). */
    private static function releve(Builder $sq): Builder
    {
        return $sq->selectRaw('1')->from('media_podcasts as p')
            ->whereColumn('p.media_id', 'media.id')->whereColumn('p.workspace_id', 'media.workspace_id');
    }

    /**
     * Le site à AFFICHER d'un média : seulement s'il est vérifié.
     *
     * Audit visuel du 2026-10-02 : la liste montrait `media.website` tel
     * quel, donc des sites devinés et faux (« agence.com »). Désormais :
     *   - `site_verifie` : l'URL vérifiée (`SiteMedia::urlVerifiee`), ou null ;
     *   - `site_statut`  : le statut du marqueur (`verifie`, `a-confirmer`,
     *     `non-conforme`…), null si jamais vérifié ;
     *   - `website` reste rendu (rien n'est effacé) : l'écran le marque
     *     « non vérifié ».
     */
    public static function avecSiteVerifie(Media $m): Media
    {
        $brut = $m->getAttribute('site_media_marqueur');
        $marqueur = is_string($brut) ? json_decode($brut, true) : $brut;
        $m->offsetUnset('site_media_marqueur');
        $m->setAttribute('site_verifie', SiteMedia::urlVerifiee($marqueur));
        $m->setAttribute(
            'site_statut',
            is_array($marqueur) && is_string($marqueur['statut'] ?? null) ? $marqueur['statut'] : null,
        );

        return $m;
    }

    /**
     * Lot 3 — les indicateurs de l'écran Médias, sur TOUTE la sélection.
     *
     * Avant : « Avec site web 23 % » et « Top type » étaient calculés sur les
     * 100 lignes AFFICHÉES, présentés à côté du total. Ils portent désormais
     * sur l'ensemble filtré (mêmes filtres que la liste), servis depuis un
     * cache de 10 min par espace et par filtre. Le décompte des sites vérifiés
     * est une semi-jointure servie par `idx_companies_ws_site_media_verifie`.
     */
    public function stats(Request $r): JsonResponse
    {
        $vide = ['par_categorie' => [], 'total' => 0, 'avec_site_fiable' => 0, 'avec_email' => 0, 'top_type' => null];
        $espace = $this->espaceCourantOuNull();
        if ($espace === null || $espace === '' || ! Schema::hasTable('media')) {
            return $this->ok($vide);
        }

        if (($refus = FiltresCoordonnees::refus($r)) !== null) {
            // Aucun nombre : ils diraient combien de fiches ont la coordonnée.
            return $this->ok(['total' => null, 'avec_site_fiable' => null, 'avec_email' => null, 'indice' => 'filtre_refuse', 'message' => $refus] + $vide);
        }

        $filtres = $r->query('filter', []);
        // Les filtres de liens ne rendent pas la même chose selon le droit sur
        // les coordonnées : il fait partie de la clé.
        $droit = MasquageCoordonnees::requis() ? 'masque' : 'clair';
        // Les nombres des cases « Podcasts », avec `vue=fiches` seulement.
        $cases = $r->query('vue') === 'fiches' && is_array($filtres) && ($filtres['media_type'] ?? null) === 'podcast';
        $cle = 'crm:media:stats:v4:' . $espace . ':' . $droit . ':' . ($cases ? 'fiches:' : '') . md5((string) json_encode(is_array($filtres) ? $filtres : []));
        // Le filtre est lu de la requête COURANTE : on construit la requête
        // ICI, pas dans la fermeture — le recalcul différé de `flexible`
        // tourne après la réponse.
        $base = $this->buildFilteredQuery()->getEloquentBuilder()->toBase();

        /** @var mixed $charge */
        $charge = Cache::flexible($cle, [600, 86400], function () use ($espace, $base, $cases): array {
            return WorkspaceContext::run($espace, function () use ($espace, $base, $cases): array {
                $ligne = (clone $base)->selectRaw('count(*) AS total, count(media.email) AS avec_email')->first();
                // À part, en semi-jointure : servi par l'index partiel des sites vérifiés, sans relire la fiche
                // (et son `metadata`) de chaque média.
                $fiables = (clone $base)->whereExists(fn ($q) => $q->selectRaw('1')->from('companies as c')
                    ->whereColumn('c.id', 'media.company_id')
                    ->where('c.workspace_id', $espace)
                    ->whereRaw(SiteMedia::conditionSql('c')))->count();
                $top = (clone $base)->selectRaw('media.media_type, count(*) AS n')
                    ->groupBy('media.media_type')->orderByDesc('n')->first();

                $parType = (clone $base)->reorder()->selectRaw('media.media_type, count(*) AS n')
                    ->groupBy('media.media_type')->pluck('n', 'media_type');
                $parCategorie = [];
                foreach (Taxonomy::MEDIA_CATEGORIES as $cle => $cat) {
                    $parCategorie[$cle] = (int) collect($cat['types'])->sum(fn ($t) => (int) ($parType[$t] ?? 0));
                }

                // UNE requête, sur les mêmes règles que les filtres de la liste.
                $podcasts = ! $cases ? null : (array) (clone $base)->reorder()->selectRaw(
                    'count(*) FILTER (WHERE ' . self::NOUVEAU . ' AND ' . self::EN_VIDEO . ') AS nouveaux_video, '
                    . 'count(*) FILTER (WHERE ' . self::EN_VIDEO . ') AS video, '
                    . 'count(*) FILTER (WHERE NOT ' . self::EN_VIDEO . ') AS sans_video, '
                    . 'count(*) FILTER (WHERE ' . self::NOUVEAU . ') AS nouveaux, count(*) AS tous',
                )->first();

                return ($podcasts === null ? [] : ['podcasts' => array_map(intval(...), $podcasts)]) + [
                    'par_categorie' => $parCategorie,
                    'total' => (int) ($ligne->total ?? 0),
                    'avec_site_fiable' => $fiables,
                    'avec_email' => (int) ($ligne->avec_email ?? 0),
                    'top_type' => $top === null ? null : ['media_type' => $top->media_type, 'n' => (int) $top->n],
                    // L'écran écrit « mis à jour il y a N min » : un chiffre en
                    // cache ne se présente pas comme instantané.
                    'computed_at' => now()->utc()->toIso8601ZuluString(),
                ];
            });
        }, lock: ['seconds' => 60]);

        $charge = is_array($charge) ? $charge : $vide;
        if ($r->query('vue') === 'fiches' && $droit === 'masque') {
            // Le nombre d'e-mails dirait, filtre après filtre, quel média en a un.
            $charge['avec_email'] = null;
        }

        return $this->ok($charge);
    }

    public function export(Request $r): StreamedResponse|JsonResponse
    {
        if (($refus = FiltresCoordonnees::refus($r)) !== null) {
            return $this->ok(['indice' => 'filtre_refuse', 'message' => $refus], 422);
        }

        $workspaceId = app()->bound('workspace.id') ? app('workspace.id') : null;
        $filename = 'medias-' . now()->format('Y-m-d') . '.csv';
        $header = ['Nom', 'Type', 'Famille', 'Périodicité', 'Thème', 'Zone', 'Département', 'Région', 'Ville', 'Éditeur', 'Site web', 'Email rédaction', 'Confiance email', 'Téléphone', 'N° CPPAP', 'N° ARCOM'];

        if (! Schema::hasTable('media') || $workspaceId === null) {
            return response()->streamDownload(function () use ($header) {
                $out = fopen('php://output', 'w');
                if ($out === false) {
                    // `php://output` ne s'ouvre pas : il n'y a aucun flux ou ecrire. On LEVE
                    // plutot que de poursuivre — `fputcsv(false, ...)` est une TypeError en
                    // PHP 8, et le telechargement rendrait un fichier vide ou tronque sans
                    // que l'operateur puisse savoir que son export est incomplet. C'est le
                    // defaut meme que le plafond partage (G41-007) sert a rendre VISIBLE.
                    throw new RuntimeException("Export CSV : impossible d'ouvrir php://output.");
                }
                fwrite($out, "\xEF\xBB\xBF");
                fputcsv($out, $header);
                fclose($out);
            }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
        }

        // Scope EXPLICITE workspace (défense principale contre fuite inter-tenants).
        //
        // 🔴 Et les oppositions, lues par lot à l'écriture (`OppositionsExport`) : adresse, organisation de la fiche liée, numéro.
        // ⚠️ ON NE CHAINE PAS `->where(...)->getEloquentBuilder()`, ET CE N'EST
        // PAS UN GOUT. `Spatie\QueryBuilder\QueryBuilder` porte
        // `@mixin EloquentBuilder<TModel>` : pour l'analyse statique, `->where()`
        // rend un `Eloquent\Builder`, qui n'a AUCUN `getEloquentBuilder()`.
        // A l'execution le chainage marche — `__call` reforwarde puis rend
        // l'enveloppe — mais PHPStan ne peut pas le savoir, et il avait raison
        // de se plaindre : c'est le meme ecart enveloppe/Builder qui a produit
        // le 500 du constat F36-008. On garde donc l'enveloppe dans une
        // variable, on la mute, et on ne la deballe qu'une fois.
        $filtree = $this->buildFilteredQuery();
        $filtree->where('workspace_id', $workspaceId);

        $query = $filtree->getEloquentBuilder();
        // 🔴 QUARANTAINE (lot N5, `QuarantaineSite::mediaSql`) : l'adresse
        // d'un média au site deviné non vérifié ne sort JAMAIS (la ligne sort,
        // sans l'adresse ; rien n'est effacé). Expression de la liste de
        // sélection : une lecture de `companies` par clé primaire par ligne.
        $query->select('media.*')
            ->selectRaw(QuarantaineSite::mediaSql('media') . ' AS email_en_quarantaine')
            ->selectRaw('(SELECT c.siren FROM companies c WHERE c.id = media.company_id) AS siren_lie')
            ->selectRaw('media.company_id AS fiche_id, media.id AS media_ref');

        $filtres = (array) $r->query('filter', []);

        return FichierCsv::preparer((string) $workspaceId, $filename, function ($out, OppositionsExport $oppositions) use ($query, $header, $filtres, $workspaceId): void {
            fputcsv($out, $header);
            // Plafond partagé (constat G41-007) : cf. App\Support\PlafondExport.
            $tronque = PlafondExport::parcourirParLots($query, function (Collection $lot) use ($out, $oppositions, $filtres, $workspaceId): void {
                // Comme la liste : lu AVANT que la porte ne vide les numéros fermés.
                /** @var array<int, Media> $medias */
                $medias = $lot->all();
                $retirees = CoordonneesDePage::mediasARetirer((string) $workspaceId, $medias, $filtres);
                foreach ($oppositions->fermerLignes($lot->reject(fn ($m): bool => isset($retirees[(int) $m->getKey()])), numeros: true) as $m) {
                    fputcsv($out, CelluleCsv::ligne([
                        $m->name,
                        LibellesMedia::type($m->media_type),
                        $m->media_family === 'audiovisual_production' ? 'Production audiovisuelle' : 'Rédactionnel',
                        LibellesMedia::periodicite($m->periodicity),
                        $m->editorial_theme,
                        LibellesMedia::zone($m->diffusion_zone),
                        $m->department_code,
                        LibellesMedia::region($m->region_code),
                        $m->city,
                        $m->publisher,
                        $m->website,
                        $m->getAttribute('email_en_quarantaine') ? null : $m->email,
                        $m->getAttribute('email_en_quarantaine') ? null : $m->email_confidence,
                        $m->phone,
                        $m->cppap_number,
                        $m->arcom_id,
                    ]));
                }
            });
            if ($tronque) {
                PlafondExport::ecrireAvertissement($out, count($header));
            }
        }, PlafondExport::entetes());
    }

    public function show(Media $media): JsonResponse
    {
        // Constat B12-001 / F36-005 : la resolution de route rendait
        // l'enregistrement sans aucun filtre d'espace. 404, jamais 403 :
        // « interdit » confirmerait son existence.
        $this->refuserHorsEspace($media);

        // 🔴 SITE JUMEAU de B12-002 / F36-006, et le plus grave des six : cette
        // fiche charge `journalists`. Elle livrait donc, en une requete, le
        // courriel et le telephone de TOUTE la redaction — des personnes
        // physiques nommees — a un compte en lecture seule. C'est le meme
        // mecanisme que la fiche entreprise qui livrait ses `contacts`.
        //
        // ⚠️ Rejeu du 2026-08-26 : le lot presse venait d'une branche antérieure
        // à ce masquage et rendait la fiche EN CLAIR. Prendre sa version telle
        // quelle aurait rouvert la fuite en croyant n'ajouter qu'une timeline.
        // Les deux apports se cumulent, ils ne se remplacent pas.
        $media->load(['journalists', 'parent', 'children', 'company', 'podcast']);
        TelephonePresse::completer((string) $media->workspace_id, $media->journalists);
        // L'état du site, comme dans la liste : la fiche ne montre un lien que s'il est vérifié.
        $media->setAttribute('site_media_marqueur', $media->company?->metadata[SiteMedia::CLE] ?? null);
        self::avecSiteVerifie($media);
        // « Contact publié du podcast » : relu contre les oppositions AVANT le
        // masquage, qui réécrit l'adresse en mémoire ; il se masque lui-même.
        $publie = $media->podcast === null ? null : ContactsPodcast::pourLaFiche((string) $media->workspace_id, $media->podcast->getAttributes());
        $fiche = MasquageCoordonnees::masquerSiRequis($media);
        $media->podcast?->setAttribute('contact_publie', $publie);

        // La timeline part dans le MÊME appel que l'identité, comme sur la fiche
        // journaliste : « qu'est-ce qu'on leur a envoyé » n'est pas une question
        // secondaire qu'on irait chercher dans un second onglet — c'est la
        // question. Une fiche rendue sans ses échanges laisse croire qu'il n'y
        // en a pas.
        return $this->ok([
            'data' => $fiche,
            'timeline' => $this->timeline($media),
        ]);
    }

    /**
     * Consigner un geste de relations presse sur une RÉDACTION.
     *
     * Jumeau de {@see JournalistsController::logActivity()}, à une différence
     * près qui justifie son existence : on n'envoie pas toujours un communiqué
     * à une personne. Le Mémorial de l'Isère se joint à `redaction@…` — il n'y
     * a pas de journaliste nommé à qui rattacher l'envoi. Sans ce point
     * d'entrée, ces envois-là ne se consignaient nulle part, et le suivi
     * n'était complet que pour les contacts nominatifs.
     *
     * Même garde d'idempotence : `external_ref` porte l'empreinte du geste, et
     * l'index unique `activities_workspace_external_ref_key` fait qu'un
     * double-clic ne dédouble pas l'historique.
     */
    public function logActivity(Request $request, Media $media): JsonResponse
    {
        // Avant toute validation : on ne consigne rien contre une fiche d'un
        // autre workspace. Sans ce refus, l'écriture aurait été acceptée et
        // rangée dans le workspace de l'appelant, en pointant une fiche
        // étrangère — une ligne d'historique impossible à interpréter ensuite.
        // ⚠️ `refuserHorsEspace()` et NON une garde locale : la garde B12-001
        // recense les méthodes qui reçoivent un modèle cloisonné par résolution
        // de route, et exige CETTE pièce-là — celle d'`ApiController`. Réécrire
        // la sienne, c'est le patron A-011 qui recommence, et le recensement
        // ne la reconnaît pas.
        $this->refuserHorsEspace($media);

        $workspaceId = app()->bound('workspace.id') ? app('workspace.id') : null;
        if (! $workspaceId) {
            return $this->ok(['error' => 'workspace required'], 422);
        }

        $data = $request->validate([
            'kind' => ['required', Rule::in(self::KINDS_PRESSE)],
            'title' => ['required', 'string', 'max:300'],
            'content' => ['nullable', 'string', 'max:5000'],
            // Un envoi se consigne souvent après coup. Date passée acceptée,
            // date future refusée : « on leur a écrit demain » est une faute de
            // saisie, pas un fait.
            'occurred_at' => ['nullable', 'date', 'before_or_equal:now'],
        ]);

        $occurredAt = isset($data['occurred_at'])
            ? new \DateTimeImmutable($data['occurred_at'])
            : new \DateTimeImmutable;

        $ref = 'console:media:' . $media->id . ':' . $data['kind'] . ':'
            . $occurredAt->format('Y-m-d\TH:i') . ':' . substr(sha1($data['title']), 0, 12);

        $existant = DB::table('activities')
            ->where('workspace_id', $workspaceId)
            ->where('external_ref', $ref)
            ->first();

        if ($existant !== null) {
            return $this->ok([
                'timeline' => $this->timeline($media),
                'deja_consigne' => true,
            ]);
        }

        DB::table('activities')->insert([
            'workspace_id' => $workspaceId,
            'user_id' => optional($request->user())->id,
            // `type` (texte libre, historique) reçoit la même valeur que `kind`
            // le temps de la phase « expand » — cf. SiteSyncIngestService.
            'type' => $data['kind'],
            'kind' => $data['kind'],
            'occurred_at' => $occurredAt,
            'external_ref' => $ref,
            'subject_type' => 'media',
            'subject_id' => $media->id,
            'title' => $data['title'],
            'content' => $data['content'] ?? null,
            'payload' => json_encode([
                'surface' => 'console:media',
                'saisie' => 'manuelle',
            ], JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);

        return $this->ok(['timeline' => $this->timeline($media)], 201);
    }

    /**
     * Natures d'échange proposées sur une fiche rédaction.
     *
     * Identique au sous-ensemble de la fiche journaliste, et ce n'est pas une
     * duplication regrettable : c'est la même règle métier vue des deux côtés.
     * La garde réelle reste le `CHECK` en base sur `activities.kind`.
     *
     * @var list<string>
     */
    private const KINDS_PRESSE = [
        'press_release_sent',
        'press_followup',
        'press_reply',
        'press_coverage',
        'linkedin_message',
        'call',
    ];

    /**
     * Les échanges d'une rédaction — les siens ET ceux de ses journalistes.
     *
     * ── Le point de cette méthode : elle AGRÈGE ────────────────────────────
     * Un communiqué envoyé à un journaliste du Mémorial est un échange avec Le
     * Mémorial. Si la fiche rédaction ne montrait que les lignes portant
     * `subject_type = 'media'`, elle afficherait « aucun échange » alors qu'on
     * a écrit trois fois à ses journalistes — et c'est précisément ce genre de
     * demi-vérité qui fait renvoyer un communiqué deux fois au même titre.
     *
     * Chaque ligne porte donc `via` : null quand l'échange vise la rédaction
     * elle-même, le nom du journaliste sinon. Sans ce marqueur, la fiche
     * mélangerait « on a écrit au journal » et « on a écrit à Untel », qui ne
     * se relancent pas de la même manière.
     *
     * `occurred_at` d'abord, `created_at` en second : un échange consigné
     * aujourd'hui mais daté du mois dernier se range à SA place.
     *
     * @return array<int, \stdClass>
     */
    private function timeline(Media $media): array
    {
        $workspaceId = app()->bound('workspace.id') ? app('workspace.id') : null;
        if (! $workspaceId || ! Schema::hasTable('activities')) {
            return [];
        }

        // Chargé, pas re-requêté : `show()` vient de faire le `load`.
        $journalistes = $media->relationLoaded('journalists')
            ? $media->journalists
            : $media->journalists()->get();

        // `first_name` + `last_name` : la table ne porte AUCUNE colonne
        // `full_name` et le modèle n'expose aucun accesseur du même nom. Un
        // `$j->full_name` aurait rendu null sans erreur, et chaque échange se
        // serait affiché « journaliste #412 » — un suivi muet sur l'essentiel.
        /** @var array<string, string> $nomsParId */
        $nomsParId = [];
        foreach ($journalistes as $j) {
            $nom = trim(((string) $j->first_name) . ' ' . ((string) $j->last_name));
            $nomsParId[(string) $j->id] = $nom !== '' ? $nom : ('journaliste #' . $j->id);
        }

        $lignes = DB::table('activities')
            ->where('workspace_id', $workspaceId)
            ->where(function ($q) use ($media, $nomsParId) {
                $q->where(function ($q2) use ($media) {
                    $q2->where('subject_type', 'media')->where('subject_id', $media->id);
                });
                if ($nomsParId !== []) {
                    $q->orWhere(function ($q2) use ($nomsParId) {
                        $q2->where('subject_type', 'journalist')
                            ->whereIn('subject_id', array_keys($nomsParId));
                    });
                }
            })
            ->orderByRaw('coalesce(occurred_at, created_at) DESC')
            ->limit(200)
            ->get(['id', 'kind', 'type', 'title', 'content', 'occurred_at', 'created_at', 'subject_type', 'subject_id', DB::raw(ContactPris::SQL_ANNULE_LE)])
            ->all();

        foreach ($lignes as $ligne) {
            $ligne->via = $ligne->subject_type === 'journalist'
                ? ($nomsParId[(string) $ligne->subject_id] ?? null)
                : null;
        }

        return MasquageCoordonnees::masquerSiRequis($lignes);
    }
}
