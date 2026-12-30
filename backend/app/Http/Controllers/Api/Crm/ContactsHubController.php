<?php

namespace App\Http\Controllers\Api\Crm;

use App\Crm\Console\CompteursHub;
use App\Crm\Joignabilite\Joignabilite;
use App\Crm\Opposition\StatutTelephone;
use App\Crm\Sollicitations\DernierMessage;
use App\Crm\Sollicitations\FiltresSollicitation;
use App\Crm\Taxonomy;
use App\Crm\Telephone\EtatAppel;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Tag;
use App\Support\CompanyQueryFilters;
use App\Support\EntreprisesFermees;
use App\Support\LectureBornee;
use App\Support\MasquageCoordonnees;
use App\Support\PanneSansCoordonnee;
use App\Support\RechercheDenomination;
use App\Support\RechercheEntreprisesParNom;
use App\Support\RecherchePersonne;
use Illuminate\Contracts\Database\Eloquent\Builder as BuilderContract;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Spatie\QueryBuilder\QueryBuilder;

/**
 * HUB DE CONTACTS — l'unique moteur de liste de l'univers business (conception
 * §3a, parti-pris n°2 : « les types ne sont pas des pages différentes, ce sont
 * des vues préréglées du même écran »).
 *
 * Unité de ligne : l'ENTREPRISE avec ses personnes jointes. Ce n'est pas un
 * choix d'affichage, c'est le modèle du plan §2.2a : le CRM Pro est
 * company-centrique et `relation_type` / `lifecycle_stage` vivent sur
 * `companies`. Lister des personnes aurait imposé de dupliquer le type sur
 * chaque contact — donc de le laisser diverger.
 *
 * L'univers VIVIER n'est pas atteignable ici, par construction : la requête est
 * bornée au workspace business courant, et `candidates` est une autre table
 * dans un autre workspace (`CandidatesController`).
 */
class ContactsHubController extends ConsoleController
{
    /**
     * Colonnes de tri exposées. Liste FERMÉE : un tri libre sur une colonne
     * arbitraire, c'est un scan séquentiel de 4,29 M de lignes à un caractère
     * près dans l'URL.
     *
     * @var array<string, string>
     */
    private const SORTS = [
        'recent' => 'updated_at',
        'created' => 'created_at',
        'quality' => 'quality_score',
        'denomination' => 'denomination',
    ];

    /**
     * Colonnes LUES pour la liste — plus de `select *`.
     *
     * Mesure prod du 2026-10-02 : une ligne de `companies` pèse 1 071 octets
     * (`signals`, `metadata`, `field_origins` en JSON…) dont la liste n'affiche
     * rien. `present()` lit ces colonnes-ci et rien d'autre ; les colonnes de
     * TRI y figurent toutes, car la pagination par curseur relit leur valeur
     * sur la dernière ligne de la page pour encoder le curseur suivant.
     *
     * ⚠️ Ajouter un champ à `present()` impose de l'ajouter ici : sinon il
     * sortira `null` sans erreur. Garde : `ContactsHubPerformanceTest`.
     *
     * @var list<string>
     */
    public const COLONNES_LISTE = [
        'id', 'workspace_id', 'siren', 'denomination', 'relation_type',
        'lifecycle_stage', 'legal_basis', 'city_name', 'city', 'department_code',
        'size_category', 'email_generic', 'quality_score', 'created_at',
        'updated_at', 'deleted_at',
    ];

    public function index(Request $request): JsonResponse
    {
        $workspaceId = $this->businessWorkspace($request);
        $perPage = $this->perPage($request);

        $validated = $request->validate([
            'relation_type' => ['nullable', 'string', 'in:' . implode(',', Taxonomy::BUSINESS_RELATION_TYPES)],
            'lifecycle_stage' => ['nullable', 'string', 'in:' . implode(',', Taxonomy::BUSINESS_LIFECYCLE_STAGES)],
            'tags' => ['nullable', 'array', 'max:10'],
            'tags.*' => ['string', 'max:120'],
            'q' => ['nullable', 'string', 'max:120'],
            'sort' => ['nullable', 'string', 'in:' . implode(',', array_keys(self::SORTS))],
            'temperature' => ['nullable', 'string', 'in:actifs,froids,tous'],
        ]);

        $refus = FiltresSollicitation::refus($request, $workspaceId);
        if ($refus !== null) {
            return $this->ok(['data' => [], 'meta' => ['per_page' => $perPage, 'next_cursor' => null, 'prev_cursor' => null, 'has_more' => false], 'indice' => 'filtre_refuse', 'message' => $refus]);
        }

        $fermees = EntreprisesFermees::mode($request->query('fermees'));
        $recherche = $this->recherche($workspaceId, $validated['q'] ?? null);
        // Décidé UNE fois par requête : la permission ne change pas d'une
        // ligne à l'autre.
        $masquer = MasquageCoordonnees::requis();

        $page = $this->page($workspaceId, $validated, $recherche, $fermees, $perPage);
        // « Joignable : téléphone » n'est dit que de qui peut être appelé : le verdict que l'appel recevra, lu par lot.
        $contacts = array_merge([], ...array_map(static fn (Company $c): array => $c->contacts->modelKeys(), $page->items()));
        $telephones = (new EtatAppel)->pourContacts($workspaceId, array_map(intval(...), $contacts));

        $trouvees = $this->personnesTrouvees($workspaceId, $page->items(), $recherche);

        // De même pour l'e-mail (F2) : la réponse de la fiche, de l'export et de la liste des entreprises.
        $emails = Joignabilite::etatsEmail($workspaceId, $page->items());

        $messages = DernierMessage::entreprises($workspaceId, array_values(array_map(static fn (Company $c): int => (int) $c->getKey(), $page->items())));

        return $this->ok([
            'data' => array_map(
                fn (Company $company): array => ['etat_email' => $emails[$company->id] ?? null, 'dernier_message' => $messages[(int) $company->getKey()] ?? null] + $this->present($company, $masquer, $telephones, $trouvees),
                $page->items(),
            ),
            'meta' => [
                'per_page' => $page->perPage(),
                'next_cursor' => $page->nextCursor()?->encode(),
                'prev_cursor' => $page->previousCursor()?->encode(),
                'has_more' => $page->hasMorePages(),
            ] + ($messages === null ? ['sollicitations_illisibles' => true] : []) + ($recherche === null || $request->filled('cursor') || ($validated['temperature'] ?? null) === 'tous'
                ? [] : ['hors_vue' => $this->horsVue($workspaceId, $validated, $recherche, $fermees)]),
        ]);
    }

    /**
     * Compteurs par type de relation — ce sont les pastilles de la navigation
     * (conception §2.2). Le calcul, son cache et son invalidation vivent dans
     * `App\Crm\Console\CompteursHub` : mesuré à 337-476 ms sur 300 000 fiches
     * et de l'ordre de 3 s sur les 4,29 M de la production, il n'a rien à faire
     * en ligne dans un contrôleur d'affichage
     * (`_REPORTS/2026-08-18_MESURE-PERFORMANCE-REFERENCE.md` §4 n°1).
     *
     * `fresh_for_seconds` est rendu au client pour qu'un écran puisse dire
     * « chiffres arrêtés à … » : un compteur mis en cache qui se présente comme
     * instantané est un mensonge d'interface.
     */
    public function counts(Request $request): JsonResponse
    {
        $workspaceId = $this->businessWorkspace($request);

        $aRelire = CompteursHub::aRelire($workspaceId);
        $lus = CompteursHub::pourOuInconnu($workspaceId);
        $compteurs = $lus
            ?? ['total' => null, 'by_relation_type' => null, 'by_lifecycle_stage' => null, 'computed_at' => null, 'calcul_en_cours' => true];

        return $this->ok($compteurs + [
            'fresh_for_seconds' => CompteursHub::FRAIS_SECONDES,
            // Anciens (recalcul parti après cette réponse) ou inconnus : à redemander.
            'a_relire' => $lus === null || ($aRelire && CompteursHub::aRelire($workspaceId)),
            // G1-E : les gestes « Contacts » (fiche, appel, rappel, export) existent côté serveur.
            'gestes_fiches' => true,
        ]);
    }

    /** Au-delà, le terme est fréquent : la liste n'en choisit pas les fiches d'emblée (cf. `page()`). */
    private const FICHES_CHOISIES = 5000;

    /** Délai de CHAQUE requête quand toutes les fiches d'un mot fréquent sont choisies d'un coup ; au-delà, le parcours. */
    private const BUDGET_CHOISIES_MS = 6000;

    /**
     * Ce que cherche `q`, lu UNE fois : les mots d'un nom de personne, et les fiches choisies par les index (`null` : terme trop large).
     *
     * @return array{terme: string, mots: list<string>, ids: ?list<int>}|null
     */
    private function recherche(string $workspaceId, mixed $q): ?array
    {
        $terme = is_string($q) ? trim($q) : '';
        if ($terme === '') {
            return null;
        }
        $mots = RecherchePersonne::mots($terme);
        if (! RecherchePersonne::disponible()) {
            return ['terme' => $terme, 'mots' => $mots, 'ids' => null];
        }
        $ids = array_map(static fn (\stdClass $l): ?int => $l->id === null ? null : (int) $l->id, DB::select(
            'SELECT t.id FROM public.fiches_recherche_ids(?::uuid, ?, ?::text[], ?, ?) AS t(id)',
            [$workspaceId, $terme, RechercheEntreprisesParNom::tableauPg($mots), ! MasquageCoordonnees::requis(), self::FICHES_CHOISIES],
        ));

        return ['terme' => $terme, 'mots' => $mots, 'ids' => in_array(null, $ids, true) ? null : array_values($ids)];
    }

    /**
     * La page. Mot rare : les fiches choisies par les index. Mot fréquent (plus de `FICHES_CHOISIES`), dans cet ordre :
     *  1. vue « actifs » étroite : ses fiches, le mot essayé sur chacune ;
     *  2. le parcours dans l'ordre du tri, borné (`budget_parcours_ms`) : rapide si le mot est courant parmi les premières ;
     *  3. toutes les fiches du mot, jusqu'à `plafond_large`, puis filtrées et triées, borné aussi ;
     *  4. au-delà, trop long, ou si les index ne savent pas répondre comme la condition écrite : le parcours, sans borne propre.
     * Les quatre rendent les mêmes fiches, dans le même ordre, avec les mêmes curseurs : ceux d'une page servent à la suivante.
     *
     * @param  array<string, mixed>  $validated
     * @param  array{terme: string, mots: list<string>, ids: ?list<int>}|null  $recherche
     * @return CursorPaginator<int, Company>
     */
    private function page(string $workspaceId, array $validated, ?array $recherche, string $fermees, int $perPage): CursorPaginator
    {
        $parcours = fn (): CursorPaginator => $this->paginer($this->buildQuery($workspaceId, $validated, $recherche, $fermees), $perPage);
        if ($recherche === null || $recherche['ids'] !== null || ! RecherchePersonne::disponible()) {
            return $parcours();
        }
        $parmi = fn (string $ids): CursorPaginator => $this->paginer($this->requeteChoisie($workspaceId, $validated, $recherche, $fermees, $ids), $perPage);

        $vue = $this->fichesDeVueEtroite($workspaceId, $validated, $fermees);
        if ($vue !== null) {
            return $parmi($vue);
        }
        // Sans trois caractères de suite, `fiches_recherche_ids` ne cherche un nom qu'au début d'un mot, la condition écrite partout :
        // partir de ses fiches en perdrait.
        if (! (bool) DB::scalar("SELECT public.normalize_name(?) ~ '[[:alnum:]]{3}'", [addcslashes($recherche['terme'], '\\%_')])) {
            return $parcours();
        }
        $budget = (int) config('crm.recherche_contacts.budget_parcours_ms');
        if ($budget > 0) {
            $page = LectureBornee::tenter($budget, 'contacts-hub.parcours', $parcours);
            if ($page !== null) {
                return $page;
            }
        }
        // Bornée aussi : à froid, un très grand choix peut coûter plus que le parcours, qui reste alors le repli.
        $choisies = LectureBornee::tenter(self::BUDGET_CHOISIES_MS, 'contacts-hub.choisies', function () use ($workspaceId, $recherche, $parmi): array {
            $ids = $this->toutesLesFiches($workspaceId, $recherche);

            return ['page' => $ids === null ? null : $parmi($ids)];
        });

        return $choisies['page'] ?? $parcours();
    }

    /**
     * Dates lues telles que la base les rend : converties, elles perdaient leurs microsecondes dans le curseur, et la page suivante
     * sautait toutes les fiches modifiées dans la même seconde (import, action de masse).
     *
     * @param  QueryBuilder<Company>|Builder<Company>  $query
     * @return CursorPaginator<int, Company>
     */
    private function paginer(QueryBuilder|Builder $query, int $perPage): CursorPaginator
    {
        return $query->withCasts(['updated_at' => 'string', 'created_at' => 'string'])->cursorPaginate($perPage);
    }

    /**
     * La liste, parmi des fiches déjà choisies (tableau PostgreSQL). Elles sont filtrées, et le mot REVÉRIFIÉ, dans une sous-requête
     * fermée par `OFFSET 0` ; le tri et la page viennent à l'extérieur. Sans cette clôture, PostgreSQL revient à l'index des dates.
     *
     * @param  array<string, mixed>  $validated
     * @param  array{terme: string, mots: list<string>, ids: ?list<int>}  $recherche
     * @return Builder<Company>
     */
    private function requeteChoisie(string $workspaceId, array $validated, array $recherche, string $fermees, string $ids): Builder
    {
        $filtrees = $this->buildQuery($workspaceId, $validated, $recherche, $fermees);
        $filtrees->whereRaw('companies.id = ANY(?::bigint[])', [$ids]);
        $colonne = $this->colonneDeTri($validated);

        return Company::query()
            ->fromSub($filtrees->toBase()->reorder()->offset(0), 'companies')
            ->select(array_map(static fn (string $c): string => 'companies.' . $c, self::COLONNES_LISTE))
            ->with(['contacts', 'tags'])
            ->orderByDesc($colonne)->orderByDesc('id');
    }

    /**
     * Les fiches de la vue « actifs », filtres compris et SANS le mot, si elles sont peu nombreuses (`vue_etroite`) ; sinon `null`.
     *
     * @param  array<string, mixed>  $validated
     */
    private function fichesDeVueEtroite(string $workspaceId, array $validated, string $fermees): ?string
    {
        $borne = (int) config('crm.recherche_contacts.vue_etroite');
        if (($validated['temperature'] ?? 'actifs') !== 'actifs' || $borne <= 0) {
            return null;
        }
        $lues = LectureBornee::tenter(
            (int) config('crm.recherche_contacts.budget_vue_ms'),
            'contacts-hub.vue',
            fn (): array => $this->buildQuery($workspaceId, $validated, null, $fermees)->toBase()->reorder()->limit($borne + 1)->pluck('companies.id')->all(),
        );

        return $lues === null || count($lues) > $borne ? null : '{' . implode(',', array_map(intval(...), $lues)) . '}';
    }

    /**
     * Toutes les fiches du mot, en UN tableau PostgreSQL (jamais 100 000 objets PHP) ; `null` : plus que `plafond_large`.
     *
     * @param  array{terme: string, mots: list<string>, ids: ?list<int>}  $recherche
     */
    private function toutesLesFiches(string $workspaceId, array $recherche): ?string
    {
        /** @var \stdClass $choix */
        $choix = DB::selectOne(
            "SELECT coalesce(array_agg(t.id), '{}')::text AS ids, coalesce(bool_or(t.id IS NULL), false) AS trop
               FROM public.fiches_recherche_ids(?::uuid, ?, ?::text[], ?, ?) AS t(id)",
            [$workspaceId, $recherche['terme'], RechercheEntreprisesParNom::tableauPg($recherche['mots']), ! MasquageCoordonnees::requis(), (int) config('crm.recherche_contacts.plafond_large')],
        );

        return (bool) $choix->trop ? null : (string) $choix->ids;
    }

    /** @param  array<string, mixed>  $validated */
    private function colonneDeTri(array $validated): string
    {
        $cle = is_string($validated['sort'] ?? null) ? $validated['sort'] : 'recent';

        return self::SORTS[$cle] ?? 'updated_at';
    }

    /**
     * F4 — combien de fiches répondent à la même recherche et aux mêmes filtres HORS de la vue (actifs / base froide).
     * `nombre: null` : terme trop large ou trop court pour être compté sans attendre, ou comptage en panne (la liste, elle, part quand même).
     *
     * @param  array<string, mixed>  $validated
     * @param  array{terme: string, mots: list<string>, ids: ?list<int>}  $recherche
     * @return array{nombre: ?int}
     */
    private function horsVue(string $workspaceId, array $validated, array $recherche, string $fermees): array
    {
        if ($recherche['ids'] === null) {
            return ['nombre' => null];
        }
        $compter = fn (array $v): int => $this->buildQuery($workspaceId, $v, $recherche, $fermees)->toBase()->reorder()->count();
        try {
            return ['nombre' => $recherche['ids'] === [] ? 0 : max(0, $compter(['temperature' => 'tous'] + $validated) - $compter($validated))];
        } catch (QueryException $e) {
            PanneSansCoordonnee::journaliser('contacts-hub.hors_vue failed', $e);

            return ['nombre' => null];
        }
    }

    /**
     * @param  array<string, mixed>  $validated
     * @param  array{terme: string, mots: list<string>, ids: ?list<int>}|null  $recherche
     * @return QueryBuilder<Company>
     */
    private function buildQuery(string $workspaceId, array $validated, ?array $recherche, string $fermees = EntreprisesFermees::MASQUER): QueryBuilder
    {
        $base = Company::query()
            ->select(array_map(static fn (string $c): string => 'companies.' . $c, self::COLONNES_LISTE))
            ->whereNull('deleted_at')
            // Scope EXPLICITE, en plus de la RLS : la défense en profondeur du
            // lot L0 vaut pour les deux couches, pas pour l'une OU l'autre.
            ->where('workspace_id', $workspaceId)
            ->with(['contacts', 'tags']);

        // Fermées INSEE (27/10/2026) : masquées par défaut ; la liste n'a pas
        // de total (curseur), la condition est donc posée telle quelle.
        EntreprisesFermees::appliquer($base, $fermees);

        $relationType = $validated['relation_type'] ?? null;
        if (is_string($relationType)) {
            $base->where('relation_type', $relationType);
        }

        $lifecycleStage = $validated['lifecycle_stage'] ?? null;
        if (is_string($lifecycleStage)) {
            $base->where('lifecycle_stage', $lifecycleStage);
        }

        $this->applyTags($base, $validated['tags'] ?? null);
        // Le workspace est passé EXPLICITEMENT : `applyTemperature` doit
        // résoudre les étiquettes de provenance du workspace courant, et une
        // résolution qui les prendrait tous mélangerait deux univers.
        $this->applyTemperature($base, $validated['temperature'] ?? null, $workspaceId);
        $this->applySearch($base, $recherche);

        $column = $this->colonneDeTri($validated);

        $builder = QueryBuilder::for($base)
            ->allowedFilters(...CompanyQueryFilters::allowedWithTaxonomy());

        // La pagination par curseur EXIGE un ordre total : sans `id` en
        // départage, deux lignes de même `updated_at` peuvent s'échanger entre
        // deux pages — une fiche vue deux fois, une autre jamais.
        $builder->orderByDesc($column)->orderByDesc('id');

        return $builder;
    }

    /**
     * Filtre par tags, en ET : une fiche doit porter TOUS les tags demandés.
     * Le OU se fait en changeant de vue, pas en cochant des cases — c'est ce
     * qui rend les vues préréglées lisibles (conception §3a).
     *
     * @param  Builder<Company>  $query
     */
    private function applyTags(Builder $query, mixed $tags): void
    {
        if (! is_array($tags) || $tags === []) {
            return;
        }

        $slugs = array_values(array_unique(array_filter(
            array_map(static fn (mixed $t): string => is_string($t) ? $t : '', $tags),
            static fn (string $t): bool => $t !== '',
        )));

        foreach ($slugs as $slug) {
            CompanyQueryFilters::porteEtiquette($query, $slug);
        }
    }

    /**
     * Chaud / froid — la définition vient de l'audit d'harmonisation §B.2, ce
     * n'est PAS un choix d'interface :
     *   - ACTIF  = étape au-delà de « nouveau », OU une provenance autre que le
     *              scraping (`src:site-*`, `src:calendly`, `src:newsletter`…) ;
     *   - FROID  = étape « nouveau » ET uniquement des tags `src:scraping-*`.
     *
     * Défaut : `actifs`. La masse froide (4,29 M) ne doit jamais noyer le
     * quotidien par simple omission d'un paramètre.
     *
     * ── `G41-001` (S0) : « 3 minutes, et l'application gelée pendant » ───────
     *
     * La définition ci-dessus n'a PAS changé. Sa mise en œuvre, si — elle
     * joignait `tags` À L'INTÉRIEUR du sous-select corrélé :
     *
     *     EXISTS (SELECT 1 FROM company_tag JOIN tags ON …
     *              WHERE company_tag.company_id = companies.id
     *                AND tags.slug NOT LIKE 'src:scraping-%'
     *                AND tags.slug LIKE 'src:%')
     *
     * 🔴 Postgres « hashe » ce sous-plan : il le dé-corrèle et **balaie
     * `company_tag` EN ENTIER** pour construire la table de hachage. Mesuré sur
     * 150 000 fiches / 300 300 étiquettes : `Seq Scan on company_tag`, 67 ms.
     *
     * Et ce n'est pas une pente, c'est une FALAISE. En production `company_tag`
     * porte plusieurs étiquettes par fiche au-dessus de 4,29 M de fiches : la
     * table de hachage finit par déborder `work_mem`, et Postgres retombe alors
     * en **ré-exécution du sous-select ligne par ligne**. D'où les 3 minutes, et
     * d'où le gel : l'écran d'accueil tient une connexion du pool pendant tout
     * ce temps, à chaque session ouverte.
     *
     * ── LE CORRECTIF A DEUX MOITIÉS, ET UNE SEULE NE SUFFIT PAS ─────────────
     *
     * Mesuré aujourd'hui, même volume, requête de l'écran d'accueil :
     *
     *   forme d'origine (jointure dans le sous-select) . Seq Scan     67,3 ms
     *   ids en sous-requête `IN (SELECT …)` + index .... Seq Scan     73,8 ms
     *   ids LITTÉRAUX, sans index ...................... Seq Scan     80,3 ms
     *   ids LITTÉRAUX + index (tag_id, company_id) ..... Index Only    0,90 ms
     *
     *   1. **Résoudre les étiquettes en amont**, en une requête, et passer des
     *      identifiants. `tags` compte quelques dizaines de lignes ; la garder
     *      dans le sous-select oblige Postgres à raisonner sur une jointure
     *      dont il estime très mal la sélectivité (225 225 lignes estimées
     *      contre 300 réelles) — d'où le balayage. Une liste d'entiers, elle,
     *      s'appuie sur les statistiques réelles de `tag_id`.
     *      ⚠️ `IN (SELECT …)` NE SUFFIT PAS : mesuré ci-dessus, même défaut.
     *
     *   2. **Un index `company_tag (tag_id, company_id)`**
     *      (`idx_company_tag_tag`, migration 2026_08_20_110000). Sans lui, même
     *      avec des identifiants littéraux, on reste en balayage (80,3 ms) :
     *      la clé primaire est `(company_id, tag_id)` et ne sert donc PAS une
     *      recherche PAR étiquette.
     *      → Patron `A-011` : la table jumelle `candidate_tag` porte cet index
     *        depuis le 2026-08-14 (`idx_candidate_tag_tag`). Il n'avait jamais
     *        été porté sur `company_tag`, la seule des deux qui porte 4,29 M.
     *
     * `namespace` plutôt que `slug LIKE 'src:%'` : c'est une colonne GENERATED
     * (`NULLIF(split_part(slug, ':', 1), slug)`) strictement équivalente au
     * motif, et couverte par `idx_tags_workspace_namespace`.
     *
     * Garde : `tests/Feature/Infra/VolumeDeProductionHubConsoleTest.php`.
     *
     * @param  Builder<Company>  $query
     */
    private function applyTemperature(Builder $query, mixed $temperature, string $workspaceId): void
    {
        $mode = is_string($temperature) ? $temperature : 'actifs';

        if ($mode === 'tous') {
            return;
        }

        $etiquettesHumaines = $this->etiquettesDeProvenanceHumaine($workspaceId);

        // « La fiche porte-t-elle une provenance AUTRE que le scraping ? »
        // Plus AUCUNE jointure ici : une sonde sur `company_tag`, servie par
        // `idx_company_tag_tag`.
        $hasHumanSource = static function (\Illuminate\Database\Query\Builder $sub) use ($etiquettesHumaines): void {
            $sub->select(DB::raw('1'))
                ->from('company_tag')
                ->whereColumn('company_tag.company_id', 'companies.id')
                ->whereIn('company_tag.tag_id', $etiquettesHumaines);
        };

        // Les étapes « au-delà de nouveau », en LISTE FERMÉE plutôt qu'en
        // `!= 'nouveau'` : un `<>` ne se sert d'aucun index B-tree, une liste
        // `IN (…)` se sert de `idx_companies_workspace_lifecycle_stage`.
        // Strictement équivalent : la contrainte CHECK
        // `companies_lifecycle_stage_check` ferme la colonne sur cette même
        // taxonomie, et `NULL` est exclu des deux formes.
        $etapesActives = array_values(array_diff(Taxonomy::BUSINESS_LIFECYCLE_STAGES, ['nouveau']));

        if ($mode === 'froids') {
            // La masse froide, c'est 4,3 M de fiches sur 4,3 M : le parcours
            // de `idx_companies_ws_stage_updated_id` trouve ses 50 lignes tout
            // de suite (mesuré en prod : 28 ms).
            $query->where('lifecycle_stage', 'nouveau');
            if ($etiquettesHumaines !== []) {
                $query->whereNotExists($hasHumanSource);
            }

            return;
        }

        // ── 2026-10-02 : « la page Contacts ne charge jamais » ──────────────
        //
        // La forme précédente :
        //
        //     lifecycle_stage <> 'nouveau' OR EXISTS (… company_tag …)
        //     ORDER BY updated_at DESC, id DESC LIMIT 51
        //
        // 🔴 Un OU entre une colonne et un sous-select corrélé ne se sert
        // d'AUCUN index. Postgres parcourt alors `idx_companies_ws_updated_id`
        // dans l'ordre du tri en testant chaque fiche, en pariant sur la
        // moitié des lignes (estimation 2 173 603). En réalité UNE fiche sur
        // 4 346 269 est active : il parcourt TOUT l'index, et relit le tas
        // ligne à ligne. Mesuré en prod : plus de 100 s, sans limite de
        // durée, une requête de plus à chaque visite.
        //
        // ✅ Les actives sont PEU NOMBREUSES par définition (activité humaine) :
        // on les énumère d'abord — deux branches indexées en UNION — puis on
        // trie ce petit ensemble. Mesuré en prod (EXPLAIN ANALYZE, jit off) :
        // 2,7 ms.
        //
        //   branche 1 : étape au-delà de « nouveau »
        //               → `idx_companies_workspace_lifecycle_stage`
        //   branche 2 : provenance humaine
        //               → `idx_company_tag_tag` (Index Only Scan)
        //
        // Ne PAS revenir à un `OR` : la garde
        // `ContactsHubPerformanceTest` rougit.
        $query->whereIn('companies.id', function (\Illuminate\Database\Query\Builder $sub) use ($workspaceId, $etapesActives, $etiquettesHumaines): void {
            $sub->from('companies as actives')
                ->select('actives.id')
                ->where('actives.workspace_id', $workspaceId)
                ->whereNull('actives.deleted_at')
                ->whereIn('actives.lifecycle_stage', $etapesActives);

            if ($etiquettesHumaines !== []) {
                $sub->union(
                    DB::table('company_tag')
                        ->select('company_tag.company_id')
                        ->whereIn('company_tag.tag_id', $etiquettesHumaines),
                );
            }
        });
    }

    /**
     * Les identifiants des étiquettes de provenance NON-scraping du workspace.
     *
     * Une requête, sur une table de quelques dizaines de lignes, servie par
     * `idx_tags_workspace_namespace` — mesurée à 0,056 ms. C'est le prix à
     * payer pour retirer la jointure du sous-select corrélé, et il est sans
     * commune mesure avec ce qu'il fait économiser (cf. `applyTemperature`).
     *
     * @return list<int>
     */
    private function etiquettesDeProvenanceHumaine(string $workspaceId): array
    {
        $ids = DB::table('tags')
            ->where('workspace_id', $workspaceId)
            // `namespace` = partie avant le « : », NULL s'il n'y en a pas.
            // Strictement équivalent à `slug LIKE 'src:%'`, mais indexé.
            ->where('namespace', 'src')
            ->where('slug', 'not like', 'src:scraping-%')
            ->orderBy('id')
            ->pluck('id')
            ->all();

        // `array_values` : `pluck()` ne garantit pas des clés contiguës, et une
        // `list<int>` est ce que le type de retour promet.
        return array_values(array_map(static fn ($id): int => (int) $id, $ids));
    }

    /**
     * Recherche texte : dénomination, SIREN, ou personne rattachée.
     *
     * ── `G41-002`, ET LE COMMENTAIRE QUI MENTAIT ────────────────────────────
     *
     * Ce bloc portait jusqu'au 2026-08-20 la justification suivante :
     *
     *   « Volontairement un préfixe (`ILIKE 'x%'`) et non `%x%` : `denomination`
     *     porte un index B-tree (migration 2026_07_09_000004) et 4,29 M de
     *     lignes ne se scannent pas pour un caractère tapé. »
     *
     * 🔴 **Les deux moitiés sont fausses, et le schéma le dit.**
     *
     *   1. `denomination` NE PORTE AUCUN INDEX — vérifié à `\d companies` le
     *      2026-08-20. La migration 2026_07_09_000004 crée
     *      `idx_companies_denom_btree` sur `(workspace_id,
     *      denomination_normalized)` : une AUTRE colonne. C'est mot pour mot le
     *      patron de `G41-003`, « l'index censé le servir porte sur une autre
     *      colonne ».
     *   2. Même s'il existait, un B-tree ne servirait PAS un `ILIKE` : la
     *      comparaison insensible à la casse casse l'ordre sur lequel l'arbre
     *      est construit.
     *
     * Le préfixe ne rachetait donc rien. Mesuré sur 150 000 fiches :
     * `denomination ILIKE 'x%'` → **Parallel Seq Scan, 103 ms**, à chaque
     * caractère tapé. C'est le constat `G41-002`.
     *
     * ── CE QU'ON FAIT À LA PLACE ────────────────────────────────────────────
     *
     * On interroge `denomination_normalized`, couverte par l'index trigrammes
     * `idx_companies_denomination_trgm` depuis le 2026-05-16 — via
     * `RechercheDenomination`, PARTAGÉE avec le filtre `filter[denomination]`
     * qui souffrait du MÊME défaut (`G41-003`).
     *
     * On y gagne le `%x%` : la contrainte de préfixe n'était qu'une rustine
     * pour un index imaginaire, et personne ne saisit le premier mot d'une
     * raison sociale. « Martin » trouve désormais « Boulangerie Martin ». On y
     * gagne surtout la JUSTESSE : accents et articles, que `normalize_name()`
     * gomme des deux côtés (cf. `RechercheDenomination`).
     *
     * ── ⚠️ CE QUI N'EST **PAS** RÉGLÉ, ET IL FAUT LE SAVOIR ─────────────────
     *
     * Le constat `G41-002` n'est fermé QU'À MOITIÉ, et prétendre l'inverse
     * ferait croire le problème résolu.
     *
     * Cette recherche porte sur TROIS champs en OU (dénomination, SIREN, et un
     * `EXISTS` corrélé sur `contacts`). Postgres ne sait pas combiner un index
     * trigrammes avec un sous-select corrélé dans un `BitmapOr` : il retombe
     * sur un parcours de `idx_companies_ws_updated_id` avec filtre. Le plan est
     * donc **structurellement identique avant et après ce correctif** —
     * mesuré sur 150 000 fiches :
     *
     *     avant (denomination brute + OU contacts) ..... 354,3 ms
     *     après (colonne normalisée + OU contacts) ..... 157,7 ms
     *     branche dénomination SEULE ...................   2,0 ms
     *     terme sans aucun résultat, avec le OU ........ 531,7 ms
     *
     * Le gain 354 → 158 ms vient de ce qu'un `%x%` trouve ses 26 lignes plus
     * tôt qu'un préfixe, PAS d'un index.
     *
     * La piste mesurée : résoudre la branche `contacts` en amont, en une liste
     * d'identifiants littéraux — Postgres rend alors un vrai `BitmapOr`
     * (8,9 ms). Elle suppose un plafond sur cette liste (changement de
     * sémantique) ou un repli, et un index sur `lower(email)` qui n'existe pas.
     * Aucun constat de ce lot ne nomme `contacts` : arbitrage à Will.
     *
     * ⚠️ Les `contacts` restent donc en PRÉFIXE et en l'état, délibérément.
     *
     * Garde : `tests/Feature/Infra/VolumeDeProductionHubConsoleTest.php`, test
     * « G41-002 — RESTE OUVERT », marqué INCOMPLET et non vert.
     *
     * ── 2026-12-27 (recette F3, F4) : LE CHOIX PAR LES INDEX ────────────────
     *
     * Mesuré sur 4,4 M de fiches, vue « Tout » : un nom rare, un SIREN ou un terme introuvable dépassait 15 s (503). Les fiches
     * viennent maintenant de `fiches_recherche_ids` (`recherche()`), et la condition ci-dessous les REVÉRIFIE sous la sécurité par
     * espace. Terme fréquent (plus de `FICHES_CHOISIES`) : la condition est posée ici, `page()` choisit comment partir des fiches.
     *
     * @param  Builder<Company>  $query
     * @param  array{terme: string, mots: list<string>, ids: ?list<int>}|null  $recherche
     */
    private function applySearch(Builder $query, ?array $recherche): void
    {
        if ($recherche === null) {
            return;
        }
        ['terme' => $term, 'mots' => $mots, 'ids' => $ids] = $recherche;
        if ($ids !== null) {
            $query->whereRaw('companies.id = ANY(?::bigint[])', ['{' . implode(',', $ids) . '}']);
        }
        // Sans `contacts.view_pii`, une adresse ne se cherche pas : la deviner lettre par lettre serait la lire.
        $adresses = ! MasquageCoordonnees::requis();

        $query->where(function (Builder $inner) use ($term, $mots, $adresses): void {
            RechercheDenomination::et($inner, $term);

            if (preg_match('/^\d{3,9}$/', $term) === 1) {
                $inner->orWhere('siren', 'like', $term . '%');
            }

            $inner->orWhereHas('contacts', function (BuilderContract $c) use ($term, $mots, $adresses): void {
                $c->where(function (BuilderContract $p) use ($term, $mots, $adresses): void {
                    $p->where(fn (BuilderContract $n) => RecherchePersonne::appliquer($n, 'contacts', $mots, debut: true));
                    if ($adresses) {
                        $p->orWhere('email', 'ilike', addcslashes($term, '\\%_') . '%');
                    }
                });
                // `OFFSET 0` ne change aucune ligne : il fait lire les personnes de chaque fiche parcourue (index), au lieu de chercher
                // d'abord le mot dans les 1,3 million de contacts. Un mot courant en tête du tri trouve ses 50 fiches bien avant (cf. `page()`).
                $c->offset(0);
            });
        });
    }

    /**
     * Les personnes de la page qui répondent elles-mêmes à la recherche. L'écran n'en montre que trois par entreprise : elles passent
     * en tête. Lues parmi les personnes déjà chargées (clé primaire), et seulement si une entreprise de la page en a plus de trois.
     * Mêmes conditions que `applySearch()` : sans `contacts.view_pii`, une adresse ne compte pas (l'ordre la trahirait).
     *
     * @param  array<int, Company>  $fiches
     * @param  array{terme: string, mots: list<string>, ids: ?list<int>}|null  $recherche
     * @return array<int, true>
     */
    private function personnesTrouvees(string $workspaceId, array $fiches, ?array $recherche): array
    {
        $ids = array_merge([], ...array_map(
            static fn (Company $c): array => $c->contacts->count() > 3 ? $c->contacts->modelKeys() : [],
            array_values($fiches),
        ));
        if ($recherche === null || $ids === []) {
            return [];
        }
        $trouvees = DB::table('contacts')
            ->where('workspace_id', $workspaceId)
            ->whereNull('deleted_at')
            ->whereIntegerInRaw('id', $ids)
            ->where(function (\Illuminate\Database\Query\Builder $p) use ($recherche): void {
                $p->where(fn (\Illuminate\Database\Query\Builder $n) => RecherchePersonne::appliquer($n, 'contacts', $recherche['mots'], debut: true));
                if (! MasquageCoordonnees::requis()) {
                    $p->orWhere('email', 'ilike', addcslashes($recherche['terme'], '\\%_') . '%');
                }
            })
            ->pluck('id')
            ->all();

        return array_fill_keys(array_map(intval(...), $trouvees), true);
    }

    /**
     * Projection EXPLICITE. Renvoyer le modèle brut exposerait au fil de l'eau
     * toute colonne ajoutée par une migration future — y compris des colonnes
     * qui n'ont rien à faire dans une liste.
     *
     * @param  array<int, string>  $telephones  état d'appel de chaque contact
     * @param  array<int, true>  $trouvees  les personnes qui répondent à la recherche : en tête
     * @return array<string, mixed>
     */
    private function present(Company $company, bool $masquer, array $telephones, array $trouvees): array
    {
        return [
            'id' => $company->id,
            'siren' => $company->siren,
            'denomination' => $company->denomination,
            'relation_type' => $company->relation_type,
            'lifecycle_stage' => $company->lifecycle_stage,
            'legal_basis' => $company->legal_basis,
            'city_name' => $company->city_name ?? $company->city,
            'department_code' => $company->department_code,
            'size_category' => $company->size_category,
            'email_generic' => $masquer
                ? MasquageCoordonnees::email($company->email_generic)
                : $company->email_generic,
            'updated_at' => $company->updated_at === null ? null : Carbon::parse($company->updated_at),
            'tags' => $company->tags->pluck('slug')->values()->all(),
            // Le nom affiché : le code (`tags`) reste pour les filtres et les anciens écrans.
            'etiquettes' => $company->tags->map(static fn (Tag $t): array => ['slug' => $t->slug, 'name' => $t->name])->values()->all(),
            'contacts' => $company->contacts->sortBy(static fn (Contact $c): int => isset($trouvees[$c->id]) ? 0 : 1)->map(static fn (Contact $contact): array => [
                'id' => $contact->id,
                'first_name' => $contact->first_name,
                'last_name' => $contact->last_name,
                'email' => $masquer ? MasquageCoordonnees::email($contact->email) : $contact->email,
                'phone' => $masquer ? MasquageCoordonnees::telephone($contact->phone) : $contact->phone,
                'person_key' => $contact->person_key,
                'etat_telephone' => $telephones[$contact->id] ?? StatutTelephone::INCONNU,
            ])->values()->all(),
        ];
    }
}
