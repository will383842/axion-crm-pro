<?php

namespace App\Http\Controllers\Api;

use App\Crm\Doublons\FichesVues;
use App\Crm\Doublons\VerrousContacts;
use App\Crm\Joignabilite\RecalculCible;
use App\Crm\Outbound\OppositionSortante;
use App\Crm\Rgpd\ApporteursDuDemandeur;
use App\Crm\Rgpd\EffacementCoordonneesFiches;
use App\Crm\Rgpd\SignalementDemandeEffacement;
use App\Crm\Rgpd\TransmissionsDuDemandeur;
use App\Http\Controllers\Api\Crm\ATraiterController;
use App\Models\RgpdRequest;
use App\Services\Auth\EspaceSansProprietaire;
use App\Services\Dedup\DeduplicationService;
use App\Services\Rgpd\FicheHorsDemande;
use App\Services\Rgpd\FichesDuDemandeur;
use App\Services\Rgpd\GdprErasureService;
use App\Services\Rgpd\GdprPortabilityService;
use App\Socle\Produits\ProduitsEspace;
use App\Support\DelaiRequeteSql;
use App\Support\MasquageCoordonnees;
use App\Support\UnSeulGeste;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use LogicException;
use Throwable;

class RgpdRequestsController extends ApiController
{
    /**
     * VOCABULAIRE FERME DES DEMANDES, aligne mot pour mot sur la contrainte
     * `CHECK (type IN (...))` de `rgpd_requests` (migration
     * `2026_05_16_000006_create_coverage_rgpd_aiact_schema`).
     *
     * La garde `AccuseDeReceptionRgpdNeMentPasTest` ne RECOPIE PAS cette liste :
     * elle la relit dans `pg_constraint` et exige que chaque valeur du
     * CATALOGUE soit reellement executee ici. Une sixieme valeur ajoutee en base
     * fera rougir la garde au lieu de tomber dans un `default` muet.
     */
    public const TYPES = ['access', 'portability', 'erasure', 'rectification', 'opposition'];

    /** Filtre `statut` de la liste (L5) : calculé, jamais stocké. */
    public const STATUTS_FILTRE_VERS_BASE = [
        'ouverte' => ['pending', 'processing'],
        'traitee' => ['done', 'rejected', 'expired'],
        'toutes' => null,
    ];

    /** Les fiches, ou les comptes du CRM (`comptes:uuid`), désignés comme ceux du demandeur, `table:id` ; `FichesDuDemandeur` vérifie qu'elles portent bien son adresse. */
    private const FICHES = ['fiches' => ['sometimes', 'array', 'max:500'], 'fiches.*' => ['string', 'distinct', 'regex:/^(?:[a-z_]{1,30}:[1-9][0-9]{0,17}|comptes:[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12})$/D'],
        'empreinte' => ['sometimes', 'string', 'regex:/^[0-9a-f]{64}$/D']];

    private const STATUTS_FILTRE = ['ouverte', 'traitee', 'toutes'];

    public function __construct(
        private readonly GdprErasureService $erasure,
        private readonly GdprPortabilityService $portability,
        private readonly DeduplicationService $dedup,
    ) {}

    /**
     * @OA\Get(path="/rgpd/requests", tags={"RGPD"}, summary="Liste demandes RGPD (art. 15-22)",
     *     security={{"sanctumCookie":{}}},
     *
     *     @OA\Parameter(name="status", in="query", @OA\Schema(type="string", enum={"pending","done","rejected"})),
     *
     *     @OA\Response(response=200, description="OK"))
     */
    public function index(Request $r): JsonResponse
    {
        // Sprint 18.9 — defensive : tables RGPD peuvent ne pas exister en env partielle
        if (! Schema::hasTable('rgpd_requests')) {
            return $this->ok(['data' => [], 'meta' => ['total' => 0]]);
        }

        // 🔴 CONSTAT P6-API-002 (S0). Cette liste rendait les demandes RGPD de
        // TOUS les espaces, `subject_email` EN CLAIR, a tout compte
        // authentifie. Le controleur voisin `AuditLogsController` porte, ecrit
        // noir sur blanc, le raisonnement qui manquait ici -- « une permission
        // separe les ROLES, jamais les CLIENTS » -- et cette route-ci n'avait
        // recu que la permission.
        //
        // Une fuite par la LISTE est pire qu'une fuite par la fiche : la fiche
        // demande de deviner un identifiant, la liste les donne tous.
        $espaceCourant = $this->espaceCourantOuNull();

        // L5 : filtre CALCULÉ (aucune valeur stockée `ouverte`) — `ouverte` = en
        // attente de la décision du fondateur (pending + processing).
        $statut = $r->query('statut');
        if ($statut !== null && ! in_array($statut, self::STATUTS_FILTRE, true)) {
            return response()->json(['error' => 'statut_invalide', 'valeurs' => array_keys(self::STATUTS_FILTRE_VERS_BASE)], 422);
        }
        $type = $r->query('type');
        if ($type !== null && ! in_array($type, self::TYPES, true)) {
            return response()->json(['error' => 'type_invalide'], 422);
        }
        $statutsBase = self::STATUTS_FILTRE_VERS_BASE[$statut] ?? null;
        // La demande désignée par une notification (`?demande=N`), qui n'est pas forcément sur la première page. Illisible : ignorée.
        $demande = $r->query('demande');
        $demande = is_string($demande) && preg_match('/^[1-9]\d{0,17}$/', $demande) === 1 ? (int) $demande : null;
        // Ligne RGPD d'effacement : masquée pour TOUT rôle sauf owner/admin (`rgpd.view_pii`).
        // `contacts.view_pii` ne convient pas : operator le possède et verrait adresse, note et jeton.
        $masquer = ! (auth()->user()?->can('rgpd.view_pii') ?? false);

        try {
            $rows = RgpdRequest::query()
                ->when(
                    $espaceCourant !== null,
                    fn ($q) => $q->where('workspace_id', $espaceCourant),
                    // Sans contexte d'espace, on ne rend RIEN : sur des donnees
                    // nominatives, le doute se tranche en faveur du silence.
                    fn ($q) => $q->whereRaw('1 = 0'),
                )
                ->when($r->query('status'), fn ($q, $s) => $q->where('status', $s))
                ->when($statutsBase !== null, fn ($q) => $q->whereIn('status', $statutsBase))
                ->when($type !== null, fn ($q) => $q->where('type', $type))
                ->when($demande !== null, fn ($q) => $q->where('id', $demande))
                // Les demandes ouvertes : la plus ancienne d'abord (elle attend depuis le plus longtemps).
                ->when($statut === 'ouverte', fn ($q) => $q->orderBy('requested_at')->orderBy('id'), fn ($q) => $q->orderByDesc('requested_at')->orderByDesc('id'))
                ->paginate(25);

            if ($masquer) {
                $rows->getCollection()->transform(function ($ligne) {
                    $ligne->setAttribute('subject_email', MasquageCoordonnees::email($ligne->subject_email));
                    // Toute la ligne : `metadata` porte la note libre de l'opérateur et le bilan du
                    // traitement (texte libre, parfois nominatif). On n'en laisse que trois drapeaux sans PII.
                    $ligne->setAttribute('metadata', array_intersect_key((array) $ligne->metadata, ['mise_a_l_ecart' => 1, 'verification' => 1, 'prospection_arretee_le' => 1]));
                    $ligne->setAttribute('export_token', null);

                    return $ligne;
                });
            }

            return $this->ok($rows->toArray() + ['export_oppositions' => $this->peutExporterOppositions($r)]);
        } catch (Throwable $e) {
            // Jamais `getMessage()` : un message SQL peut citer `subject_email` (PII dans les journaux).
            // Pas de `report($e)` non plus : il journalise le message complet. Seule la classe sort.
            Log::error('rgpd.requests.index failed', ['exception' => $e::class]);

            return $this->ok(['data' => [], 'meta' => ['total' => 0], 'degraded' => true]);
        }
    }

    /**
     * L'écran ne propose « Exporter le registre des oppositions » que si `GET /envoi/opposition/export` servirait ce compte : mêmes
     * conditions que la route (produit Envoi actif, `workspaces.manage` ET `data.export`), qui reste l'autorité.
     */
    private function peutExporterOppositions(Request $r): bool
    {
        $user = $r->user();
        $espace = $user?->current_workspace_id;

        return $user !== null && is_string($espace) && ProduitsEspace::etat($espace, 'envoi') === 'actif'
            && $user->can('workspaces.manage') && $user->can('data.export');
    }

    /**
     * @OA\Post(path="/rgpd/requests", tags={"RGPD"}, summary="Crée une demande RGPD",
     *     security={{"sanctumCookie":{}}},
     *
     *     @OA\RequestBody(required=true, @OA\JsonContent(
     *         required={"type","subject_email"},
     *
     *         @OA\Property(property="type", type="string", enum={"access","portability","erasure","rectification","opposition"}),
     *         @OA\Property(property="subject_email", type="string", format="email"),
     *         @OA\Property(property="metadata", type="object"))),
     *
     *     @OA\Response(response=201, description="Créée"))
     */
    public function store(Request $r): JsonResponse
    {
        $validated = $r->validate([
            'type' => ['required', Rule::in(self::TYPES)],
            'subject_email' => ['required', 'email', 'max:254'],
            'metadata' => ['nullable', 'array'],
        ]);

        // Un double clic n'enregistre qu'une demande : le second appel rend la première.
        $espace = app()->bound('workspace.id') ? app('workspace.id') : null;

        return UnSeulGeste::executer($r, 'rgpd.creer', (string) $espace, function () use ($validated): array {
            $req = $this->enregistrer($validated);

            return [$this->ok($req, 201), (string) $req->id];
        }, fn (string $id): JsonResponse => $this->ok(RgpdRequest::query()->where('workspace_id', $espace)->findOrFail((int) $id), 201));
    }

    /** @param  array<string, mixed>  $validated */
    private function enregistrer(array $validated): RgpdRequest
    {
        $req = RgpdRequest::create([
            'workspace_id' => app()->bound('workspace.id') ? app('workspace.id') : null,
            'type' => $validated['type'],
            'status' => 'pending',
            'subject_email' => mb_strtolower(trim($validated['subject_email'])), // comparée partout ainsi ; la base, elle, distingue « É » de « é »
            'requested_at' => now(),
            'metadata' => $validated['metadata'] ?? [],
        ]);

        if ($validated['type'] === 'opposition') {
            RecalculCible::adresses([$req->subject_email]); // une demande ouverte ferme déjà l'adresse
        }

        // L3c-0 : une demande d'effacement venue de la console est SIGNALÉE à
        // le fondateur (notification + pastille « Demandes RGPD »), qui décide.
        if ($validated['type'] === 'erasure' && $req->workspace_id !== null) {
            SignalementDemandeEffacement::signalerApresReponse((string) $req->workspace_id, 'console');
        }

        return $req;
    }

    /**
     * @OA\Post(path="/rgpd/requests/{req}/process", tags={"RGPD"}, summary="Traite une demande (erasure / portability)",
     *     security={{"sanctumCookie":{}}},
     *
     *     @OA\Parameter(name="req", in="path", required=true, @OA\Schema(type="integer")),
     *
     *     @OA\Response(response=200, description="Traité"),
     *     @OA\Response(response=409, description="Déjà traité"))
     */
    public function process(Request $r, RgpdRequest $req): JsonResponse
    {
        // Constat B12-001 / F36-005 : la resolution de route rendait
        // l'enregistrement sans aucun filtre d'espace. 404, jamais 403 :
        // « interdit » confirmerait son existence.
        $this->refuserHorsEspace($req);

        if ($req->status === 'done') {
            return response()->json(['error' => 'already_processed'], 409);
        }

        // 🔴 CONSTAT B14-002 / E31-001 (S0) — « L'ACCUSE DE RECEPTION QUI MENT ».
        //
        // Le constat vise l'effacement, et sur l'effacement il est FAUX cote CRM :
        // mesure du 2026-08-21 sur `axion_crm_test_lot7`, une demande `erasure`
        // traitee ici supprime reellement la fiche (`contacts_restants=0`),
        // inscrit l'opposition dans les DEUX univers (`opt_out=2`) et met le
        // signal en file vers le site. Sa moitie vraie vit dans le depot du site
        // (`crm-sync/inbound.ts:243-261`), qui repond « applied » apres un simple
        // desabonnement. Rien a reparer ici pour `erasure` — la garde le REPROUVE.
        //
        // MAIS LA MEME MESURE A TROUVE LE DEFAUT, INTACT, SUR TROIS DES CINQ
        // TYPES QUE CE POINT D'ENTREE ACCEPTE :
        //
        //   type            HTTP  status  ce qui a ete fait
        //   access          200   done    RIEN  (`{"noop":true}`)  ← art. 15
        //   rectification   200   done    RIEN  (`{"noop":true}`)  ← art. 16
        //   opposition      200   done    RIEN  (`{"noop":true}`)  ← art. 21
        //
        // `opposition` porte exactement la consequence de B14-002 : la personne
        // est inscrite « traitee » au REGISTRE — la piece que le CRM opposerait a
        // un controle — et reste parfaitement joignable, aucune ligne `opt_out`,
        // la porte des campagnes grande ouverte. `access` produisait, lui, un
        // droit d'acces sans le moindre export.
        //
        // Le `default => ['noop' => true]` etait le mecanisme : il ACCUEILLAIT en
        // silence tout type non cable. Il disparait — le `match` est desormais
        // exhaustif sur le CATALOGUE, et un type inconnu leve au lieu de mentir.
        $valide = $r->validate([
            // La console POSTe deja `note` (`RgpdRequestsPage.tsx`, champ
            // « Action effectuee, donnees purgees, motif de rejet… ») et ce
            // controleur la jetait sans la lire : l'operateur ecrivait la trace
            // de son geste dans le vide. Elle est desormais VALIDEE et ARCHIVEE.
            'note' => ['nullable', 'string', 'max:2000'],
        ] + self::FICHES);
        $note = trim((string) ($valide['note'] ?? ''));

        // ── ARTICLE 16 : LE SEUL DROIT QUE CE CRM NE SAIT PAS EXECUTER ───────
        //
        // Rectifier suppose de savoir QUOI corriger et PAR QUOI ; ni la demande
        // ni ce point d'entree ne portent cette information, et aucun service du
        // depot ne la traite. On ne fabrique donc pas un automatisme : on refuse
        // d'estampiller « traitee » une demande dont personne n'a dit ce qu'il en
        // avait fait. Le geste reste manuel — il doit seulement etre DECLARE.
        if ($req->type === 'rectification' && $note === '') {
            return response()->json([
                'error' => 'manual_act_required',
                'message' => 'Une rectification (art. 16) n\'a aucun traitement automatique dans le CRM. '
                    . 'La note est obligatoire : écrivez ce qui a été corrigé, sur quelle fiche. '
                    . 'Sans elle, la demande reste « à traiter » plutôt que d\'être inscrite au registre comme traitée.',
            ], 422);
        }

        if (in_array($req->type, GdprPortabilityService::TYPES_AVEC_EXPORT, true)) {
            return $this->remettreDossier($r, $req, $note, $valide);
        }

        // STOP-T4-CRM (anti-boucle) : une demande créée par le SITE
        // (`SiteGdprService`, `metadata.origin = 'site-sync-gdpr'`) puis traitée
        // ici ne repart JAMAIS vers le site.
        $demandeDuSite = (((array) $req->metadata)['origin'] ?? null) === 'site-sync-gdpr';

        $result = match (true) {
            // L3c-0 : « traiter » met la personne à l'écart, ne supprime rien. L'opposition
            // (`consent_optout`, jamais `erasure`) part vers le site DANS la transaction de l'effacement,
            // sauf si la demande vient du site.
            $req->type === 'erasure' => $this->effacer($req, $demandeDuSite),

            $req->type === 'opposition' => $this->executerOpposition($req->subject_email, $demandeDuSite),

            // Acte MANUEL, declare ci-dessus. On l'inscrit comme tel : le
            // registre ne dira jamais d'une rectification qu'un automatisme l'a
            // appliquee.
            $req->type === 'rectification' => ['executed_automatically' => false, 'article' => 16, 'acte' => 'manuel_declare'],

            default => throw new LogicException(
                'Type de demande RGPD sans traitement : ' . $req->type . '. Le catalogue '
                . '(CHECK sur rgpd_requests.type) a gagne une valeur que ce point d\'entree ne sait pas '
                . 'executer ; il vaut mieux echouer bruyamment que repondre « traitee » sans rien faire.',
            ),
        };

        // Les numéros PERSONNELS relevés par un effacement ne sont ni archivés
        // ni rendus (ce sont des numéros en clair).
        $telephones = $result['telephones'] ?? null;
        unset($result['personnels'], $result['telephones']);
        // MC-07 — les transmissions à vérifier, pour y aller directement : celles de l'espace de la demande. Ailleurs, il y en a, sans dire où.
        if (isset($result['a_verifier'])) {
            $result['transmissions_a_verifier_ids'] = $result['a_verifier'][(string) $req->workspace_id] ?? [];
            unset($result['a_verifier']);
        }

        // Apporteur du réseau : dit seulement à l'espace principal ou à celui du réseau. Ailleurs, la réponse est celle d'une personne inconnue.
        $apporteurs = $result['apporteurs'] ?? null;
        unset($result['apporteurs']);
        if ($apporteurs !== null && ApporteursDuDemandeur::lisibleDepuis((string) $req->workspace_id)) {
            $result['apporteurs'] = $apporteurs;
            if ($apporteurs['a_verifier'] > 0 && ($note === '' || ! isset($req->metadata['apporteurs_a_verifier_le']))) {
                return $this->laisserOuverte($req, $result, $telephones ?? []);
            }
            if ($apporteurs['a_verifier'] > 0) {
                ApporteursDuDemandeur::verifiees($req->subject_email);
            }
        }

        $archive = ['result' => $result] + ($note === '' ? [] : ['note' => $note]);

        // L3c-0 : rien n'est supprimé, donc aucune preuve différée à attendre.
        if ($req->type === 'erasure') {
            $archive['verification'] = 'aucune';
            $archive['mise_a_l_ecart'] = true;
        }

        // D'abord close, « recherche non faite » : ce qui suit n'est qu'une information, et son échec ne rouvre rien.
        if ($telephones !== null) {
            $archive['result']['fiches_entreprise'] = null;
        }
        $this->fermer($r, $req, $archive);
        if ($telephones !== null) {
            $result['fiches_entreprise'] = self::fichesEntreprise($req, $telephones);
            $archive['result'] = $result;
            rescue(fn () => $req->update(['metadata' => array_merge((array) $req->metadata, $archive)]), report: false); // sinon la demande garde « non faite »
        }

        $reponse = ['request' => $req->fresh(), 'result' => $result];
        if ($req->type === 'erasure') {
            // L5 : dit noir sur blanc que rien n'est supprimé.
            $reponse['mise_a_l_ecart'] = [
                'personnes' => (int) ($result['deleted']['personnes'] ?? 0),
                'abonnements' => (int) ($result['deleted']['abonnements'] ?? 0),
            ];
            $reponse['supprime'] = 0;
        }

        return $this->ok($reponse);
    }

    /**
     * Plusieurs apporteurs partagent l'adresse : tout le reste est fait, prospection arrêtée comprise, mais aucun de leurs noms n'est vidé. La demande reste
     * ouverte ; un second passage AVEC une note, après vérification dans la console du site, la ferme.
     *
     * @param  array<string, mixed>  $result
     * @param  list<string>  $telephones
     */
    private function laisserOuverte(RgpdRequest $req, array $result, array $telephones): JsonResponse
    {
        $req->update(['metadata' => array_merge((array) $req->metadata, ['apporteurs_a_verifier_le' => now()->toIso8601String(), 'result' => $result])]);

        return response()->json([
            'message' => 'La prospection est arrêtée pour cette personne. Plusieurs apporteurs partagent son adresse : aucun de leurs noms n’a été effacé. '
                . 'Retirez le bon nom dans la console du site, puis traitez de nouveau cette demande avec une note.',
            'prospection_arretee' => true,
            'apporteurs_a_verifier' => $result['apporteurs']['a_verifier'],
            'fiches_entreprise' => self::fichesEntreprise($req, $telephones),
        ], 422);
    }

    /** @param  array<string, mixed>  $archive */
    private function fermer(Request $r, RgpdRequest $req, array $archive): void
    {
        $req->update([
            'status' => 'done',
            'processed_at' => now(),
            'processed_by' => $r->user()?->id,
            'metadata' => array_merge((array) $req->metadata, $archive),
        ]);

        if ($req->workspace_id !== null) {
            ATraiterController::oublier((string) $req->workspace_id); // la pastille suit
        }
    }

    /**
     * @OA\Post(path="/rgpd/requests/{req}/lien", tags={"RGPD"}, summary="Refait le lien d'un dossier déjà remis (perdu ou expiré) ; l'ancien cesse de marcher",
     *     security={{"sanctumCookie":{}}},
     *
     *     @OA\Parameter(name="req", in="path", required=true, @OA\Schema(type="integer")),
     *
     *     @OA\Response(response=200, description="Nouveau lien, rendu une seule fois"),
     *     @OA\Response(response=409, description="Demande pas encore traitée, ou sans dossier"),
     *     @OA\Response(response=503, description="Dossier non fabriqué ; l'ancien lien reste valable"))
     */
    public function lien(Request $r, RgpdRequest $req): JsonResponse
    {
        $this->refuserHorsEspace($req);
        if (! in_array($req->type, GdprPortabilityService::TYPES_AVEC_EXPORT, true)) {
            return response()->json(['error' => 'demande_sans_dossier'], 409);
        }

        return $this->remettreDossier($r, $req, null, $r->validate(self::FICHES));
    }

    /**
     * @OA\Get(path="/rgpd/requests/{req}/fiches", tags={"RGPD"}, summary="Avant la remise : les fiches à départager si plusieurs noms partagent l'adresse",
     *     security={{"sanctumCookie":{}}},
     *
     *     @OA\Parameter(name="req", in="path", required=true, @OA\Schema(type="integer")),
     *
     *     @OA\Response(response=200, description="Fiches à désigner ; liste vide si l'adresse n'a qu'un nom"),
     *     @OA\Response(response=409, description="Demande sans dossier"))
     */
    public function fiches(RgpdRequest $req): JsonResponse
    {
        $this->refuserHorsEspace($req);
        if (! in_array($req->type, GdprPortabilityService::TYPES_AVEC_EXPORT, true)) {
            return response()->json(['error' => 'demande_sans_dossier'], 409);
        }
        $lues = FichesDuDemandeur::lire($req->subject_email, (string) $req->workspace_id);
        $fiches = $lues->aDesigner();
        $dernier = last((array) ($req->metadata['designations'] ?? [])) ?: [];

        return $this->ok(['partagee' => $lues->partagee(), 'fiches' => $fiches,
            'designees' => array_values(array_intersect((array) ($dernier['designees'] ?? []), array_column($fiches, 'ref'))), 'empreinte' => $lues->empreinte()])->header('Cache-Control', 'no-store, private');
    }

    /**
     * Art. 15 et 20 : fabrique le dossier et rend son lien, une seule fois. Tout ou rien : la demande est verrouillée (deux clics ne font qu'un dossier) et
     * ne passe à « traitée » qu'avec son dossier écrit. Le jeton en clair ne va ni en base ni dans les journaux (B15-013) ; le CRM n'envoie rien.
     *
     * @param  ?string  $note  null : la demande est déjà traitée, on refait seulement son lien
     * @param  array{fiches?: list<string>, empreinte?: string}  $choix  les fiches du demandeur, si plusieurs noms partagent l'adresse, et l'empreinte de ce que l'écran a lu
     */
    private function remettreDossier(Request $r, RgpdRequest $req, ?string $note, array $choix): JsonResponse
    {
        $fiches = $choix['fiches'] ?? [];
        // Ici, et non sur la route : les autres types de demande n'ont pas à payer ce réglage. Avant la transaction, qui l'annulerait.
        DelaiRequeteSql::poser(300_000);
        try {
            $reponse = DB::transaction(function () use ($r, $req, $note, $fiches, $choix): ?array {
                $demande = RgpdRequest::query()->whereKey($req->id)->lockForUpdate()->firstOrFail();
                if (($demande->status === 'done') !== ($note === null)) {
                    return null;
                }
                $dossier = $this->portability->export($demande->subject_email, $demande, $fiches, $choix['empreinte'] ?? null);
                if ($fiches !== [] || $dossier['a_verifier']['fiches'] > 0) {
                    // Qui a désigné quoi, et quand : ajouté à la demande, jamais remplacé. Le journal des actions garde le geste lui-même.
                    $meta = (array) $demande->metadata;
                    $meta['designations'][] = ['par' => $r->user()?->id, 'le' => now()->toIso8601String(), 'designees' => $fiches, 'retenues' => $dossier['a_verifier']['fiches']];
                    $demande->update(['metadata' => $meta]);
                }
                if ($note !== null) {
                    $this->fermer($r, $demande, ['result' => array_diff_key($dossier, ['token' => 1])] + ($note === '' ? [] : ['note' => $note]));
                }

                return ['request' => $demande->fresh(), 'result' => $dossier];
            });
        } catch (FicheHorsDemande) {
            return response()->json(['error' => 'fiche_hors_demande', 'message' => 'Les fiches de cette adresse ont changé. Vérifiez votre choix, puis recommencez.'], 422);
        } catch (Throwable $e) {
            // Jamais le message : une erreur SQL cite l'adresse.
            Log::error('rgpd.dossier non fabrique', ['exception' => $e::class]);

            return response()->json([
                'error' => 'dossier_non_fabrique',
                'message' => $note === null
                    ? 'Le nouveau lien n’a pas pu être fabriqué. L’ancien n’a pas changé. Réessayez dans un instant.'
                    : 'Le dossier n’a pas pu être fabriqué. La demande reste ouverte. Réessayez dans un instant.',
            ], 503);
        }
        if ($reponse === null) {
            return response()->json(['error' => $note === null ? 'demande_non_traitee' : 'already_processed'], 409);
        }

        return $this->ok($reponse)->header('Cache-Control', 'no-store, private');
    }

    /**
     * Art. 17. Dernier propriétaire d'un espace : l'effacement est annulé en entier, opposition comprise. Elle est alors enregistrée à part, la demande
     * reste à traiter et la réponse (422) dit les deux.
     *
     * @return array<string, mixed>
     */
    private function effacer(RgpdRequest $req, bool $demandeDuSite): array
    {
        try {
            return $this->erasure->erase($req->subject_email, null, 'gdpr_art17', ['motif' => 'rgpd_art17', 'canal' => 'console_rgpd'], $demandeDuSite);
        } catch (EspaceSansProprietaire $e) {
            $telephones = $this->arreterLaProspection($req, $demandeDuSite);
            if ($telephones === null) {
                // Second essai : ses numéros ne sont plus là. La liste relevée au premier est gardée (fiches seules, aucun numéro).
                $fiches = $req->fresh()?->metadata['opposition']['fiches_entreprise'] ?? null;
            } else {
                $fiches = self::fichesEntreprise($req, $telephones);
                rescue(function () use ($req, $fiches): void {
                    $metadata = (array) $req->fresh()?->metadata;
                    $metadata['opposition']['fiches_entreprise'] = $fiches; // `opposition` : retiré de la copie remise à la personne
                    $req->update(['metadata' => $metadata]);
                }, report: false);
            }

            throw new HttpResponseException(response()->json([
                'message' => 'La prospection est arrêtée pour cette personne. L’effacement, lui, reste à faire. ' . $e->getMessage(),
                'errors' => $e->errors(),
                'prospection_arretee' => true,
                'fiches_entreprise' => $fiches,
            ], 422));
        }
    }

    /**
     * Les fiches entreprise de l'espace de la demande qui portent encore un numéro de la personne : l'opérateur décide, rien n'y est effacé. Une simple
     * information : à appeler une fois l'opposition VALIDÉE, hors de toute transaction. Null : la recherche n'a pas abouti, ce qui n'est pas « aucune ».
     *
     * @param  list<string>  $telephones
     * @return ?array{total: int, coupee: bool, lignes: list<array{id: int, nom: ?string}>}
     */
    private static function fichesEntreprise(RgpdRequest $req, array $telephones): ?array
    {
        try {
            return $req->workspace_id === null ? null : EffacementCoordonneesFiches::entreprisesAuxNumeros($req->subject_email, $telephones, (string) $req->workspace_id);
        } catch (Throwable $e) { // jamais le message : il cite l'adresse et les numéros
            Log::error('rgpd.fiches_entreprise non cherchées', ['demande' => $req->id, 'exception' => $e::class]);

            return null;
        }
    }

    /**
     * L'effacement attend un autre propriétaire, la prospection non : même geste qu'une demande d'opposition, une seule fois par demande (deux
     * clics compris : la demande est verrouillée). La marque et l'opposition sont validées ensemble, ou pas du tout.
     *
     * @return ?list<string> ses numéros, jamais archivés ni rendus ; null : déjà arrêtée avant
     */
    private function arreterLaProspection(RgpdRequest $req, bool $demandeDuSite): ?array
    {
        return VerrousContacts::rejouer(fn (): ?array => DB::transaction(function () use ($req, $demandeDuSite): ?array {
            $demande = RgpdRequest::query()->whereKey($req->id)->lockForUpdate()->firstOrFail();
            if (isset($demande->metadata['prospection_arretee_le'])) {
                return null;
            }
            $bilan = $this->executerOpposition($demande->subject_email, $demandeDuSite);
            $telephones = $bilan['telephones'];
            unset($bilan['telephones']);
            $demande->update(['metadata' => array_merge((array) $demande->metadata, ['prospection_arretee_le' => now()->toIso8601String(), 'opposition' => $bilan])]);

            return $telephones;
        }));
    }

    /**
     * Art. 21 — OPPOSITION, et elle n'existe que si elle FERME les portes.
     *
     * On ne reinvente rien : c'est exactement le geste par lequel
     * `GdprErasureService::erase()` solde un effacement — `addOptOut()` sur
     * `DeduplicationService::UNIVERS_OPPOSITION`, c'est-a-dire les deux univers
     * a la fois. Le constat B15-001 a montre ce que coute d'en oublier un :
     * opposee en `business` seulement, la personne revenait au vivier a la
     * candidature suivante. La liste des univers est prise a la CONSTANTE, jamais
     * reecrite ici.
     *
     * Puis le signal part vers le site, par la meme mini-outbox que l'effacement
     * (contrat : `ConsentOutboundRecorder`, via `OppositionSortante` ; type `consent_optout`,
     * jamais `erasure`).
     * `consent_optout` et non `erasure` : la personne s'oppose au traitement, elle
     * ne demande pas l'effacement — dire au site autre chose que ce qui a ete
     * decide serait, encore, un accuse qui ment.
     *
     * @return array{opt_out_added: bool, opt_out_scopes: list<string>, article: int, adresses_liees: int, transmissions_a_verifier: int, telephones: list<string>} `telephones` : en clair, jamais archivés ni rendus
     */
    private function executerOpposition(string $email, bool $demandeDuSite): array
    {
        // Opposition + signal vers le site DANS la même transaction. Demande venue du site : source
        // « demande_site » (hors liste blanche CRM) → rien n'est émis, ni à chaud ni par le rattrapage.
        // Annulée par un interblocage, elle est rejouée entière : jamais perdue, un seul avis.
        $vues = new FichesVues;
        $transmissions = new TransmissionsDuDemandeur(opposition: true);
        $transmises = VerrousContacts::rejouer(fn (): array => DB::transaction(function () use ($email, $demandeDuSite, $vues, $transmissions): array {
            $source = $demandeDuSite ? OppositionSortante::SOURCE_DEMANDE_SITE : 'gdpr_art21_console';
            // Les verrous d'abord, comme pour un effacement ou une opposition reçue du site ; le registre ensuite, dans la même transaction : tout ou rien.
            $transmises = $this->erasure->opposerAuTelephone($email, $source, 'gdpr_art21', $vues, $transmissions);
            $this->dedup->addOptOut(
                $email,
                null,
                source: $source,
                reason: 'gdpr_art21',
                scopes: DeduplicationService::UNIVERS_OPPOSITION,
            );

            if ($demandeDuSite) {
                return $transmises;
            }
            $sortante = new OppositionSortante;
            foreach (DeduplicationService::UNIVERS_OPPOSITION as $portee) {
                $sortante->signalerAdresseSansBloquer($email, $portee, 'rgpd_art21', 'console_rgpd');
            }

            return $transmises;
        }));

        return [
            'opt_out_added' => true,
            'opt_out_scopes' => DeduplicationService::UNIVERS_OPPOSITION,
            'article' => 21,
        ] + $transmises;
    }

    /**
     * @OA\Get(path="/rgpd/export/{token}", tags={"RGPD"}, summary="Télécharge l'export RGPD via token signé",
     *
     *     @OA\Parameter(name="token", in="path", required=true, @OA\Schema(type="string", maxLength=200)),
     *
     *     @OA\Response(response=200, description="JSON export"),
     *     @OA\Response(response=404, description="Token invalide/expiré"))
     */
    public function export(string $token): JsonResponse
    {
        // Une seule réponse pour tout échec, panne comprise : elle n'apprend rien à qui essaie des liens.
        try {
            $json = $this->portability->retrieve($token);
        } catch (Throwable $e) {
            Log::error('rgpd.dossier illisible', ['exception' => $e::class]);
            $json = null;
        }
        if ($json === null) {
            return response()->json(['error' => 'invalid_or_expired_token'], 404);
        }

        return response()->json(json_decode($json, true), 200, [
            'Content-Disposition' => 'attachment; filename="gdpr-export.json"',
            'Cache-Control' => 'no-store, private',
            'X-Robots-Tag' => 'noindex',
        ]);
    }
}
