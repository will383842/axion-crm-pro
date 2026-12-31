<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\VerrouOptimiste;
use App\Http\Resources\TagResource;
use App\Models\Tag;
use App\Support\ChiffreLent;
use App\Support\PanneSansCoordonnee;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class TagsController extends ApiController
{
    use VerrouOptimiste;

    /** Borne de la liste demandée sans pagination. */
    public const LIMITE_LISTE = 5000;

    public const PAR_PAGE_MAX = 200;

    /** Fraîcheur du nombre de fiches par étiquette. */
    public const COMPTES_FRAIS_S = 600;

    public static function cleComptes(string $espace): string
    {
        return 'crm:tags:comptes:v2:' . $espace;
    }

    /**
     * Nombre de fiches par étiquette de l'espace, mis en cache : frais 10 min, servi ancien pendant qu'UN recalcul part
     * après la réponse. `null` : pas encore compté (cf. `ChiffreLent`).
     *
     * @return array{comptes: array<int, int>, computed_at: ?string}|null
     */
    public static function comptesParEtiquette(string $espace): ?array
    {
        $charge = ChiffreLent::lire(self::cleComptes($espace), $espace, self::COMPTES_FRAIS_S, self::calculComptes($espace));
        if (! is_array($charge) || ! is_array($charge['comptes'] ?? null)) {
            return null;
        }

        // Valeur relue du cache (`mixed`) : on la remet en forme, typée.
        $comptes = [];
        foreach ($charge['comptes'] as $id => $n) {
            $comptes[(int) $id] = (int) $n;
        }

        return [
            'comptes' => $comptes,
            'computed_at' => is_string($charge['computed_at'] ?? null) ? $charge['computed_at'] : null,
        ];
    }

    /**
     * On compte `company_tag` SEULE, puis on garde les étiquettes de l'espace. La jointure d'avant se faisait étiquette
     * par étiquette : la règle de cloisonnement fait croire au planificateur qu'il y en a une trentaine.
     *
     * @return Closure(): array{comptes: array<int, int>, computed_at: string}
     */
    public static function calculComptes(string $espace): Closure
    {
        return static function () use ($espace): array {
            // En transaction : un comptage coupé par le délai n'abîme pas celle de l'appelant.
            $comptes = DB::transaction(static fn (): array => DB::query()
                ->fromSub(DB::table('company_tag')->groupBy('tag_id')->selectRaw('tag_id, count(*) AS c'), 'ct')
                ->whereIn('ct.tag_id', DB::table('tags')->where('workspace_id', $espace)->select('id'))
                ->pluck('c', 'tag_id')
                ->mapWithKeys(static fn ($c, $id): array => [(int) $id => (int) $c])
                ->all());

            return ['comptes' => $comptes, 'computed_at' => now()->utc()->toIso8601ZuluString()];
        };
    }

    /**
     * Oublie les comptes de l'espace : appelé après un étiquetage en masse,
     * pour que la page Étiquettes ne montre pas un compte périmé de 10 min.
     */
    public static function oublierComptes(string $espace): void
    {
        ChiffreLent::oublier(self::cleComptes($espace));
    }

    /**
     * @OA\Get(path="/tags", tags={"Tags"}, summary="Liste des tags du workspace",
     *     security={{"sanctumCookie":{}}},
     *
     *     @OA\Response(response=200, description="OK"))
     */
    public function index(Request $r): JsonResponse
    {
        if (! Schema::hasTable('tags')) {
            return $this->ok(['data' => []]);
        }

        try {
            $workspaceId = app()->bound('workspace.id') ? app('workspace.id') : null;
            $q = Tag::query()->orderBy('category')->orderBy('name')->orderBy('id');
            if ($workspaceId) {
                $q->where('workspace_id', $workspaceId);
            }

            // Les vrais nombres de TOUT l'espace, par nature et par rubrique :
            // l'écran les déduisait des lignes reçues, donc plafonnées et mal
            // réparties. Quelques milliers de lignes : compté à chaque fois.
            $parNature = ['auto' => 0, 'manual' => 0, 'llm' => 0];
            $parRubrique = [];
            foreach ((clone $q)->reorder()->toBase()->groupBy('kind', 'category')->selectRaw('kind, category, count(*) AS n')->get() as $groupe) {
                $parNature[(string) $groupe->kind] = ($parNature[(string) $groupe->kind] ?? 0) + (int) $groupe->n;
                $parRubrique[(string) $groupe->category] = ($parRubrique[(string) $groupe->category] ?? 0) + (int) $groupe->n;
            }

            $category = $r->query('category');
            if (is_string($category) && $category !== '') {
                $q->where('category', $category);
            }
            $kind = $r->query('kind');
            if (is_string($kind) && $kind !== '') {
                $q->where('kind', $kind);
            }
            // Recherche par nom (index trigramme `idx_tags_name_trgm`) : jokers
            // de l'utilisateur échappés.
            $recherche = $r->query('q');
            if (is_string($recherche) && trim($recherche) !== '') {
                $q->where('name', 'ILIKE', '%' . addcslashes(mb_substr(trim($recherche), 0, 120), '\\%_') . '%');
            }
            // Celles qu'on peut poser à la main sur une fiche : ni verrouillées, ni de provenance (`src:`).
            if ($r->boolean('posables')) {
                $q->where('is_locked', false)->where('slug', 'not like', 'src:%');
            }

            $total = $q->toBase()->getCountForPagination();
            // Sans `page` ni `per_page`, la liste entière (bornée) : contrat d'origine.
            $pagine = $r->has('page') || $r->has('per_page');
            $brutParPage = $r->query('per_page', '100');
            $parPage = $pagine ? min(self::PAR_PAGE_MAX, max(1, is_numeric($brutParPage) ? (int) $brutParPage : 100)) : self::LIMITE_LISTE;
            $brutPage = $r->query('page', '1');
            $page = $pagine && is_numeric($brutPage) ? max(1, min(100000, (int) $brutPage)) : 1;
            $tags = $q->offset(($page - 1) * $parPage)->limit($parPage)->get();

            // `sans_comptes` : la recherche de la fiche n'affiche pas le nombre
            // de fiches, elle ne le demande pas.
            $comptes = $workspaceId && ! $r->boolean('sans_comptes') ? self::comptesParEtiquette((string) $workspaceId) : null;

            return $this->ok([
                'data' => TagResource::collection($tags->map(static function (Tag $t) use ($comptes): Tag {
                    // `companies_count` n'est pas une colonne : c'est l'attribut
                    // que `withCount('companies')` produirait. `null` : le nombre
                    // de fiches n'est pas encore connu, ce n'est pas zéro.
                    $t->setAttribute('companies_count', $comptes === null ? null : ($comptes['comptes'][$t->id] ?? 0));

                    return $t;
                })),
                'meta' => [
                    'total' => $total,
                    'per_page' => $parPage,
                    'current_page' => $page,
                    'last_page' => max(1, (int) ceil($total / $parPage)),
                    'tronquee' => ! $pagine && $total > self::LIMITE_LISTE,
                    'par_nature' => $parNature,
                    'par_rubrique' => (object) $parRubrique,
                    'comptes_calcules_le' => $comptes['computed_at'] ?? null,
                ],
            ]);
        } catch (\Throwable $e) {
            PanneSansCoordonnee::journaliser('tags.index failed', $e);

            return $this->ok(['data' => [], 'degraded' => true]);
        }
    }

    /**
     * @OA\Post(path="/tags", tags={"Tags"}, summary="Crée un tag manuel",
     *     security={{"sanctumCookie":{}}},
     *
     *     @OA\Response(response=201, description="Created"))
     */
    public function store(Request $r): JsonResponse
    {
        $workspaceId = app()->bound('workspace.id') ? app('workspace.id') : null;
        if (! $workspaceId) {
            return $this->ok(['error' => 'workspace required'], 422);
        }

        $data = $r->validate([
            'slug' => ['nullable', 'string', 'max:64', 'regex:/^[a-z0-9\-]+$/'],
            'name' => ['required', 'string', 'max:120'],
            'color' => ['nullable', 'string', 'max:20'],
            'category' => ['nullable', 'string', 'in:geo,sector,size,intent,custom'],
            'description' => ['nullable', 'string', 'max:500'],
        ]);

        $slug = $data['slug'] ?? Str::slug($data['name'], '-');
        $existing = Tag::where('workspace_id', $workspaceId)->where('slug', $slug)->first();
        if ($existing) {
            return $this->ok(['error' => 'slug already exists', 'tag' => new TagResource($existing)], 409);
        }

        $tag = Tag::create([
            'workspace_id' => $workspaceId,
            'slug' => $slug,
            'name' => $data['name'],
            'color' => $data['color'] ?? 'slate',
            'category' => $data['category'] ?? 'custom',
            'kind' => 'manual',
            'description' => $data['description'] ?? null,
            'rules' => [],
        ]);

        return $this->ok(['data' => new TagResource($tag)], 201);
    }

    /**
     * @OA\Put(path="/tags/{tag}", tags={"Tags"}, summary="Update tag",
     *     security={{"sanctumCookie":{}}},
     *
     *     @OA\Response(response=200, description="OK"))
     */
    public function update(Request $r, Tag $tag): JsonResponse
    {
        // Constat B12-001 : `if ($workspaceId && ...)` ne refusait rien quand le
        // contexte d'espace manquait, et rendait un 404 dans une enveloppe 200
        // (`$this->ok(..., 404)` positionne bien le code HTTP, mais le corps
        // annonce une reussite). La garde durcie de `ApiController` refuse
        // franchement -- et refuse aussi quand elle ne sait pas.
        $this->refuserHorsEspace($tag);
        // Garde-fou : on ne modifie pas les tags auto/llm (générés par le système)
        if ($tag->kind !== 'manual') {
            return $this->ok(['error' => 'cannot update auto/llm tag'], 403);
        }

        // ── VERROU OPTIMISTE (G43-005) ───────────────────────────────────
        //
        // Deux personnes ouvrent la meme fiche, la modifient, enregistrent :
        // la seconde ecrasait la premiere, et les DEUX recevaient « succes ».
        // Rien ne le disait a personne. La saisie perdue ne laisse aucune trace.
        //
        // Le mecanisme n'est pas invente ici : `CompaniesController` le porte
        // depuis le lot G43-005, par le trait partage. Il reste OPTIONNEL —
        // sans en-tete `If-Match`, le comportement historique ne change pas, ce
        // qui evite de casser les clients existants. Mais le client qui l'envoie
        // est desormais protege ICI AUSSI.
        $this->refuserSiVersionPerimee($r, $tag);

        $data = $r->validate([
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'color' => ['sometimes', 'nullable', 'string', 'max:20'],
            'category' => ['sometimes', 'nullable', 'string', 'in:geo,sector,size,intent,custom,ia'],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);

        $tag->update($data);

        // ⚠️ L'EN-TETE `ETag` PORTE LE JETON DE L'ETAT D'APRES.
        //
        // Sans lui, aucun client ne peut obtenir de jeton, et le verrou pose
        // au-dessus serait du DECOR : `refuserSiVersionPerimee()` ne se declenche
        // que si le client annonce un etat, et il ne peut l'annoncer que s'il l'a
        // recu. Le CORPS de la reponse n'est pas modifie d'un octet.
        //
        // Ce controleur n'expose pas de `show()` : la reponse du PUT est le SEUL
        // endroit ou le jeton peut etre remis.
        // `refresh()` et non `fresh()` : `fresh()` peut rendre `null` (PHPStan le
        // signale a juste titre — la ligne peut avoir disparu entre l'ecriture et
        // la relecture), et il partait ici DEUX fois en base, une pour le corps
        // et une pour le jeton. `refresh()` recharge l'instance en place et rend
        // `$this` : un seul aller-retour, et un modele non nul.
        $tag->refresh();

        return $this->avecJetonDeVersion(
            $this->ok(['data' => new TagResource($tag)]),
            $tag,
        );
    }

    /**
     * @OA\Delete(path="/tags/{tag}", tags={"Tags"}, summary="Delete tag",
     *     security={{"sanctumCookie":{}}},
     *
     *     @OA\Response(response=200, description="OK"))
     */
    public function destroy(Tag $tag): JsonResponse
    {
        // Constat B12-001 : `if ($workspaceId && ...)` ne refusait rien quand le
        // contexte d'espace manquait, et rendait un 404 dans une enveloppe 200
        // (`$this->ok(..., 404)` positionne bien le code HTTP, mais le corps
        // annonce une reussite). La garde durcie de `ApiController` refuse
        // franchement -- et refuse aussi quand elle ne sait pas.
        $this->refuserHorsEspace($tag);
        if ($tag->kind !== 'manual') {
            return $this->ok(['error' => 'cannot delete auto/llm tag (will be re-created by AutoTagger)'], 403);
        }
        $tag->delete();

        return $this->ok(['ok' => true]);
    }
}
