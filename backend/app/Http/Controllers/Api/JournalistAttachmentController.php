<?php

namespace App\Http\Controllers\Api;

use App\Crm\Presse\ClassementRattachement;
use App\Jobs\ClasserRattachementPresse;
use App\Models\Journalist;
use App\Services\Audit\AuditHashChain;
use App\Support\MasquageCoordonnees;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * RATTACHEMENT des contacts presse à un média.
 *
 * ── Le problème, chiffré ──────────────────────────────────────────────────
 * Le fichier presse apporte **373 chaînes `media_raw` distinctes** pour 412
 * contacts (11 groupes seulement en partagent une). En face, `media` compte
 * **55 830 lignes** — et ce n'est pas un annuaire de rédactions : surtout des
 * entités juridiques SIRENE, des émissions Wikidata, et quelques marques. Une
 * recherche « TF1 » y rend **22 candidats dont 2** sont la rédaction visée.
 *
 * Un rapprochement automatique se tromperait donc environ 9 fois sur 10, et un
 * `media_id` faux est pire qu'un `media_id` vide : il fait disparaître la
 * question au lieu de la poser. **Cet écran propose, l'humain tranche.**
 *
 * ── Trois piles, parce que 373 lignes identiques feraient abandonner ──────
 * Traiter les 373 cas de la même façon, c'est s'arrêter au centième. Le tri est
 * automatique et sépare trois natures de travail :
 *
 *   - **Pile A — aucun média dans la chaîne.** « Journaliste » (25 contacts à
 *     lui seul), « Rédacteur en chef », « Journaliste tech & droit ». Il n'y a
 *     rien à rattacher : la chaîne ne nomme aucun média. Ces fiches ne sont pas
 *     un arbitrage, c'est de la RECHERCHE — les mêler aux autres ferait perdre
 *     du temps à chaque écran.
 *   - **Pile B — une évidence.** Un seul candidat au-dessus du seuil. Validable
 *     en lot.
 *   - **Pile C — plusieurs candidats, ou aucun.** Le vrai travail d'arbitrage.
 *
 * ⚠️ Le classement en pile A est une HEURISTIQUE (la chaîne ne contient que des
 * mots de métier). Elle se trompera. L'écran doit donc permettre de chercher un
 * média à la main sur n'importe quelle ligne, y compris en pile A : une pile
 * est une aide au tri, jamais un verdict.
 *
 * La recherche des candidats et le classement en piles vivent dans {@see ClassementRattachement}.
 */
class JournalistAttachmentController extends ApiController
{
    /** Portée écrite dans le fichier => zone de diffusion du média. */
    private const ZONES = ['National' => 'national', 'AURA' => 'régional', 'Régional' => 'régional'];

    public function __construct(private readonly AuditHashChain $audit) {}

    /**
     * Les groupes `media_raw` restant à rattacher, avec leurs candidats.
     *
     * C10 (audit vitesse) : la recherche de médias ressemblants (0,3 s par groupe) n'est faite en direct que pour les groupes AFFICHÉS.
     * La pile des autres vient du classement gardé par espace ({@see ClassementRattachement}), daté, recalculé en tâche de fond ; un
     * groupe pas encore classé reste visible dans « tous » et se compte dans `classement.a_classer`, jamais dans une pile devinée.
     */
    public function index(Request $request, ?ClassementRattachement $classement = null): JsonResponse
    {
        $classement ??= app(ClassementRattachement::class);
        $workspaceId = app()->bound('workspace.id') ? app('workspace.id') : null;
        if (! $workspaceId || ! Schema::hasTable('journalists')) {
            return $this->ok(['data' => [], 'meta' => ['total' => 0]]);
        }

        $pileVoulue = $request->query('pile');
        $perPage = min(50, max(1, (int) $request->query('per_page', 25)));
        $page = max(1, (int) $request->query('page', 1));

        $groupes = $classement->groupes($workspaceId);
        $garde = $classement->lire($workspaceId);
        $piles = [];
        foreach ($groupes as $groupe) {
            $raw = (string) $groupe->media_raw;
            $piles[$raw] = $classement->sansMedia($raw) ? 'a' : ($garde['piles'][ClassementRattachement::empreinte($raw)] ?? null);
        }

        $frais = $classement->estFrais($garde, $piles);
        if (! $frais) {
            dispatch((new ClasserRattachementPresse)->pourEspace($workspaceId));
        }

        $filtrees = $pileVoulue === null || $pileVoulue === 'all'
            ? $piles
            : array_filter($piles, static fn (?string $p): bool => $p === $pileVoulue);
        $total = count($filtrees);
        $affichees = array_slice(array_keys($filtrees), ($page - 1) * $perPage, $perPage);

        $nombres = $groupes->pluck('nb', 'media_raw');
        $resultats = [];
        $revues = [];
        foreach ($affichees as $raw) {
            $raw = (string) $raw;
            $candidats = $piles[$raw] === 'a' ? [] : $classement->candidats($workspaceId, $raw);
            $pile = $piles[$raw] === 'a' ? 'a' : $classement->pile($candidats);
            if ($pile !== $piles[$raw]) {
                $piles[$raw] = $pile;
                $revues[$raw] = $pile;
            }
            if ($pileVoulue !== null && $pileVoulue !== 'all' && $pile !== $pileVoulue) {
                continue;
            }
            $resultats[] = [
                'media_raw' => $raw,
                'nb_contacts' => (int) $nombres[$raw],
                'pile' => $pile,
                'contacts' => $this->contacts($workspaceId, $raw),
                'candidats' => $candidats,
            ];
        }
        $classement->corriger($workspaceId, $revues);

        $volumes = ['a' => 0, 'b' => 0, 'c' => 0];
        $aClasser = 0;
        foreach ($piles as $pile) {
            $pile === null ? $aClasser++ : $volumes[$pile]++;
        }

        return $this->ok([
            'data' => MasquageCoordonnees::masquerTableauSiRequis($resultats),
            'meta' => [
                'total' => $total,
                'per_page' => $perPage,
                'current_page' => $page,
                'last_page' => max(1, (int) ceil($total / $perPage)),
                // Les trois volumes, toujours renvoyés : c'est ce qui permet à
                // l'écran d'annoncer « il reste 37 arbitrages » plutôt qu'une
                // barre de progression qui ne dit pas ce qu'elle mesure.
                'piles' => $volumes,
                'classement' => [
                    'date' => $garde['date'],
                    'a_jour' => $frais,
                    'en_cours' => ! $frais,
                    'a_classer' => $aClasser,
                ],
            ],
        ]);
    }

    /**
     * Rattache toutes les fiches d'un groupe à un média.
     *
     * ⚠️ LE POINT DÉLICAT. Renseigner `media_id` CHANGE la clé `dedup_key`
     * (elle bascule de `nom@media_raw` à `nom@media_id`). Deux fiches jusque-là
     * distinctes peuvent donc devenir identiques au moment même du
     * rattachement. C'est voulu — c'est là que le doublon se révèle — mais ça
     * doit se présenter comme UNE FUSION À CONFIRMER, jamais comme une erreur
     * technique : l'utilisateur vient de faire le bon geste, il ne doit pas
     * recevoir une 500 en récompense.
     */
    public function store(Request $request): JsonResponse
    {
        $workspaceId = app()->bound('workspace.id') ? app('workspace.id') : null;
        if (! $workspaceId) {
            return $this->ok(['error' => 'workspace required'], 422);
        }

        $data = $request->validate([
            'media_raw' => ['required', 'string', 'max:500'],
            'media_id' => ['required', 'integer', 'exists:media,id'],
        ]);

        $collisions = $this->collisions($workspaceId, $data['media_raw'], (int) $data['media_id']);
        if ($collisions !== [] && ! $request->boolean('force')) {
            return $this->ok([
                'error' => 'fusion_requise',
                'message' => 'Ce rattachement rend certaines fiches identiques. '
                    . 'Vérifiez : ce sont soit des doublons à fusionner, soit de vrais homonymes.',
                'collisions' => $collisions,
                'force_param' => 'force=1',
            ], 409);
        }

        $mediaId = (int) $data['media_id'];
        $annulation = (string) Str::uuid();
        $dejaRattachees = $this->rattachees($workspaceId, $mediaId);
        [$ids, $zone] = DB::transaction(function () use ($request, $workspaceId, $data, $mediaId, $annulation): array {
            $ids = Journalist::query()
                ->where('workspace_id', $workspaceId)
                ->whereNull('deleted_at')
                ->whereNull('media_id')
                ->where('media_raw', $data['media_raw'])
                ->lockForUpdate()->pluck('id')->map(static fn ($id): int => (int) $id)->all();
            Journalist::query()->where('workspace_id', $workspaceId)->whereNull('deleted_at')->whereIn('id', $ids)->update(['media_id' => $mediaId]);

            $zone = $this->promouvoirVersLeMedia($workspaceId, $mediaId, $data['media_raw']);
            if ($ids !== []) {
                $this->tracer($request, 'PRESSE_RATTACHEMENT', $workspaceId, $mediaId, $annulation, count($ids));
            }

            return [$ids, $zone];
        });

        // Ce que CE geste a changé, et rien d'autre : c'est ce que « Annuler » défera.
        if ($ids === []) {
            $annulation = null;
        } else {
            Cache::put(self::cleAnnulation($workspaceId, $annulation), ['ids' => $ids, 'media_id' => $mediaId, 'zone' => $zone, 'deja' => $dejaRattachees], self::ANNULABLE_SECONDES);
        }

        return $this->ok([
            'fiches_rattachees' => count($ids),
            'restant' => $this->restant($workspaceId),
            'annulation' => $annulation,
        ]);
    }

    /** Un rattachement se défait pendant une heure. */
    private const ANNULABLE_SECONDES = 3600;

    private static function cleAnnulation(string $workspaceId, string $jeton): string
    {
        return 'crm:presse:rattachement:annuler:' . $workspaceId . ':' . $jeton;
    }

    /**
     * Défait un rattachement : ses fiches reviennent « à rattacher », sauf celles déplacées depuis vers un autre média. Le jeton est propre à
     * l'espace et ne sert qu'une fois ; ce qu'il désigne est gardé par le serveur, jamais reçu de l'écran.
     */
    public function annuler(Request $request): JsonResponse
    {
        $workspaceId = app()->bound('workspace.id') ? app('workspace.id') : null;
        abort_if(! $workspaceId, 403, 'Aucun espace de travail courant.');
        $data = $request->validate(['annulation' => ['required', 'uuid']]);
        $cle = self::cleAnnulation($workspaceId, $data['annulation']);
        // Deux clics : un seul défait. Le jeton n'est oublié qu'APRÈS le succès : une panne laisse la possibilité de recommencer.
        $verrou = Cache::lock($cle . ':verrou', 60);
        if (! $verrou->get()) {
            return response()->json(['message' => 'Cette annulation est déjà en cours.'], 409);
        }
        try {
            return $this->defaire($request, $workspaceId, $cle, $data['annulation']);
        } finally {
            $verrou->release();
        }
    }

    private function defaire(Request $request, string $workspaceId, string $cle, string $jeton): JsonResponse
    {
        $geste = Cache::get($cle);
        if (! is_array($geste)) {
            return response()->json(['message' => 'Ce rattachement ne peut plus être annulé d’ici : le délai d’une heure est passé, ou il l’est déjà.'], 410);
        }

        $n = DB::transaction(function () use ($request, $workspaceId, $geste, $jeton): int {
            $n = Journalist::query()->where('workspace_id', $workspaceId)->whereNull('deleted_at')
                ->whereIn('id', $geste['ids'])->where('media_id', $geste['media_id'])->update(['media_id' => null]);
            // Posée par ce geste, la zone s'en va avec lui, sauf si un rattachement fait DEPUIS la justifie à son tour.
            if ($geste['zone'] !== null && ! $this->zoneJustifieeDepuis($workspaceId, $geste)) {
                DB::table('media')->where('workspace_id', $workspaceId)->where('id', $geste['media_id'])->whereNull('deleted_at')
                    ->where('diffusion_zone', $geste['zone'])->update(['diffusion_zone' => null]);
            }
            $this->tracer($request, 'PRESSE_RATTACHEMENT_ANNULE', $workspaceId, (int) $geste['media_id'], $jeton, $n);

            return $n;
        });

        Cache::forget($cle);

        return $this->ok(['fiches_detachees' => $n, 'restant' => $this->restant($workspaceId)]);
    }

    /** @return list<int> les fiches de ce média */
    private function rattachees(string $workspaceId, int $mediaId): array
    {
        return array_values(Journalist::query()->where('workspace_id', $workspaceId)->whereNull('deleted_at')->where('media_id', $mediaId)
            ->pluck('id')->map(static fn ($id): int => (int) $id)->all());
    }

    /** @param  array<string, mixed>  $geste */
    private function zoneJustifieeDepuis(string $workspaceId, array $geste): bool
    {
        $portees = array_keys(self::ZONES, $geste['zone'], true);

        return Journalist::query()->where('workspace_id', $workspaceId)->whereNull('deleted_at')->where('media_id', $geste['media_id'])
            ->whereNotIn('id', [...$geste['ids'], ...($geste['deja'] ?? [])])->whereIn('media_portee_raw', $portees)->exists();
    }

    /** Au journal des actions, sans nom de personne ni de média : des numéros suffisent à retrouver le geste. */
    private function tracer(Request $request, string $evenement, string $workspaceId, int $mediaId, string $jeton, int $fiches): void
    {
        $this->audit->record([
            'workspace_id' => $workspaceId, 'user_id' => $request->user()?->getAuthIdentifier(), 'method' => $evenement, 'status' => 200,
            'path' => "journalists/rattachement | média {$mediaId}, {$fiches} fiche(s), geste {$jeton}", 'payload_hash' => hash('sha256', $jeton),
        ]);
    }

    /**
     * Fiches devenant identiques à une autre une fois rattachées.
     *
     * On calcule la clé FUTURE (`nom@media_id`) et on cherche qui la porte déjà.
     * Le calcul est délégué à Postgres, comme partout ailleurs : réimplémenter
     * `normalize_name` en PHP créerait une seconde vérité, et le jour où les
     * deux divergent, ce contrôle laisse passer ce qu'il devait arrêter.
     *
     * @return array<int, \stdClass>
     */
    private function collisions(string $workspaceId, string $raw, int $mediaId): array
    {
        if (! Schema::hasColumn('journalists', 'dedup_key')) {
            return [];
        }

        return DB::select("
            WITH futur AS (
                SELECT j.id,
                       coalesce(j.first_name, '') || ' ' || coalesce(j.last_name, '') AS nom,
                       encode(digest(
                           normalize_name(coalesce(j.first_name,'') || '_' || coalesce(j.last_name,''))
                           || '@' || ?::TEXT,
                           'sha256'
                       ), 'hex') AS cle
                FROM journalists j
                WHERE j.workspace_id = ?
                  AND j.deleted_at IS NULL
                  AND j.media_id IS NULL
                  AND j.media_raw = ?
            )
            SELECT f.id AS fiche_id, f.nom AS fiche_nom,
                   e.id AS existant_id,
                   coalesce(e.first_name,'') || ' ' || coalesce(e.last_name,'') AS existant_nom
            FROM futur f
            JOIN journalists e
              ON e.workspace_id = ?
             AND e.deleted_at IS NULL
             AND e.id <> f.id
             AND e.dedup_key = f.cle
        ", [$mediaId, $workspaceId, $raw, $workspaceId]);
    }

    /**
     * Promeut vers le média ce que la fiche portait en transit — SANS écraser.
     *
     * `media_portee_raw` / `media_support_raw` viennent d'un fichier LinkedIn ;
     * `media.diffusion_zone` / `media.media_type` viennent, quand ils existent,
     * du CPPAP, de l'ARCOM ou de l'INSEE. Écraser les seconds par les premiers
     * remplacerait une donnée officielle par une déduction — d'où le
     * `WHERE ... IS NULL` : on ne comble qu'un vide. Rend la zone posée, ou null si rien n'a changé.
     */
    private function promouvoirVersLeMedia(string $workspaceId, int $mediaId, string $raw): ?string
    {
        // `whereNull('deleted_at')` (garde B10-016) : une fiche effacée ne doit
        // pas servir de source pour déduire la portée d'une rédaction — sinon
        // une donnée qu'on s'est engagé à oublier continue d'agir sur la base.
        $source = DB::table('journalists')
            ->where('workspace_id', $workspaceId)
            ->where('media_raw', $raw)
            ->whereNull('deleted_at')
            ->whereNotNull('media_portee_raw')
            ->first(['media_portee_raw']);

        $zone = self::ZONES[$source->media_portee_raw ?? ''] ?? null;

        $posee = $zone !== null && DB::table('media')
            ->where('id', $mediaId)
            ->whereNull('deleted_at')
            ->whereNull('diffusion_zone')
            ->update(['diffusion_zone' => $zone]) > 0;

        return $posee ? $zone : null;
    }

    /** @return array<int, \stdClass> */
    private function contacts(string $workspaceId, string $raw): array
    {
        return DB::table('journalists')
            ->where('workspace_id', $workspaceId)
            ->whereNull('deleted_at')
            ->whereNull('media_id')
            ->where('media_raw', $raw)
            ->orderBy('priorite')
            ->limit(20)
            ->get(['id', 'first_name', 'last_name', 'role', 'beat', 'acces', 'priorite'])
            ->all();
    }

    private function restant(string $workspaceId): int
    {
        return DB::table('journalists')
            ->where('workspace_id', $workspaceId)
            ->whereNull('deleted_at')
            ->whereNull('media_id')
            ->whereNotNull('media_raw')
            ->distinct()
            ->count('media_raw');
    }
}
