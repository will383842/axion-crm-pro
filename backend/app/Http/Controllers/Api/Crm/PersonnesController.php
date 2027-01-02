<?php

namespace App\Http\Controllers\Api\Crm;

use App\Crm\Campagnes\EligibiliteAdresse;
use App\Crm\Gestes\ContactPris;
use App\Crm\Ingest\ContactUpserter;
use App\Crm\Ingest\ContenusAccords;
use App\Crm\Ingest\OrigineDictionnaire;
use App\Crm\Ingest\PersonnesIngestService;
use App\Crm\Opposition\OppositionsExport;
use App\Crm\Opposition\StatutOpposition;
use App\Crm\Origines\RequetesOrigines;
use App\Crm\Personnes\Abonnements;
use App\Crm\ProvenanceTiers\ProvenanceTiers;
use App\Crm\Sites\QuarantaineSite;
use App\Crm\Taxonomy;
use App\Envoi\Campagnes\FiltreOrigine;
use App\Support\CelluleCsv;
use App\Support\EntreprisesFermees;
use App\Support\FichierCsv;
use App\Support\MasquageCoordonnees;
use App\Support\PlafondExport;
use App\Support\WorkspaceContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * « PERSONNES (LETTRE ET GUIDE) » — l'écran des personnes sans entreprise
 * (lot L4-C).
 *
 * Nommé ainsi, et pas « Audience », pour ne pas le confondre avec
 * `AudienceDetailPage` (les audiences d'entreprises). Une personne n'entre dans
 * le hub de contacts, les audiences et leurs exports qu'APRÈS rattachement à
 * une entreprise : `contacts.company_id` et `audience_members.company_id`
 * restent NOT NULL, et c'est voulu.
 *
 * Ce que Will peut faire d'une personne :
 *   - la retrouver par segment (source, statut de la lettre, nature de
 *     l'adresse, rattachée ou non) ;
 *   - ouvrir sa fiche 360° (même timeline que `PersonTimelineController`) ;
 *   - lui poser une tâche ou une relance (`activities.kind = 'task'`) ;
 *   - exporter le segment en CSV — coordonnées réservées à `contacts.view_pii` ;
 *   - la rattacher à une entreprise (par `ContactUpserter`, le MÊME code que
 *     l'ingestion et l'arbitrage).
 *
 * Business seulement : une personne de la lettre n'a rien à faire dans le
 * vivier, et l'y chercher vaut 403 (pas une liste vide).
 */
class PersonnesController extends ConsoleController
{
    private const MAX_TIMELINE = 200;

    public function __construct(private readonly ContactUpserter $contacts) {}

    public function index(Request $request): JsonResponse
    {
        $workspaceId = $this->businessWorkspace($request);
        $perPage = $this->perPage($request);
        $filtres = $this->filtres($request);

        return WorkspaceContext::run($workspaceId, function () use ($workspaceId, $filtres, $perPage): JsonResponse {
            $page = $this->requete($workspaceId, $filtres)
                ->orderByDesc('personnes.id')
                ->cursorPaginate($perPage);

            // Statut d'opposition (D14) : UNE lecture par source pour toute la page, jamais une par ligne.
            $lignes = [];
            foreach ($page->items() as $row) {
                /** @var \stdClass $row */
                $lignes[(int) $row->id] = ['email' => $this->texte($row->email ?? null), 'siren' => $this->texte($row->siren ?? null)];
            }
            $oppositions = (new StatutOpposition)->pourLignes($workspaceId, $lignes);

            $reseaux = FiltreOrigine::actif($workspaceId);
            $data = [];
            foreach ($page->items() as $row) {
                /** @var \stdClass $row */
                $data[] = $this->presenter($row, $oppositions[(int) $row->id] ?? null, $reseaux);
            }

            return $this->ok([
                'data' => MasquageCoordonnees::masquerTableauSiRequis($data),
                'meta' => [
                    'per_page' => $page->perPage(),
                    'next_cursor' => $page->nextCursor()?->encode(),
                    'prev_cursor' => $page->previousCursor()?->encode(),
                    'has_more' => $page->hasMorePages(),
                ],
            ]);
        });
    }

    /**
     * Les pastilles des segments. Comptées en base, jamais recopiées.
     */
    public function counts(Request $request): JsonResponse
    {
        $workspaceId = $this->businessWorkspace($request);

        $mode = EntreprisesFermees::mode($request->query('fermees'));

        return WorkspaceContext::run($workspaceId, function () use ($workspaceId, $mode): JsonResponse {
            // PAR DIFFÉRENCE (cf. `EntreprisesFermees`) : toutes les personnes
            // (plan inchangé) moins celles des fiches fermées (index partiel).
            $toutes = $this->mesures($workspaceId, false);
            $fermees = $mode === EntreprisesFermees::INCLURE ? null : $this->mesures($workspaceId, true);
            $m = match ($mode) {
                EntreprisesFermees::INCLURE => $toutes,
                EntreprisesFermees::SEULES => $fermees ?? $toutes,
                default => $this->soustraire($toutes, $fermees ?? $toutes),
            };

            $palmares = array_filter($m['source']);
            arsort($palmares);

            return $this->ok([
                'total' => $m['total'],
                'by_statut_lettre' => $m['statut'],
                'by_nature' => $m['nature'],
                'by_source' => array_slice($palmares, 0, 20, true),
                'rattachees' => $m['rattachees'],
                'non_rattachees' => $m['total'] - $m['rattachees'],
            ]);
        });
    }

    /**
     * Les mesures des pastilles, sur toutes les personnes de l'espace ou
     * seulement celles dont la fiche est fermée.
     *
     * @return array{total: int, statut: array<string, int>, nature: array<string, int>, source: array<string, int>, rattachees: int}
     */
    private function mesures(string $workspaceId, bool $seulementFermees): array
    {
        $base = function () use ($workspaceId, $seulementFermees): Builder {
            $q = DB::table('personnes')->where('personnes.workspace_id', $workspaceId);
            if ($seulementFermees) {
                $q->join('companies', 'companies.id', '=', 'personnes.company_id');
                EntreprisesFermees::appliquer($q, EntreprisesFermees::SEULES, 'companies');
            }

            return $q;
        };

        $statut = array_fill_keys(array_merge(Taxonomy::ABONNEMENT_STATUTS, ['aucun']), 0);
        $lignes = $base()
            ->leftJoin('abonnements', function ($join): void {
                $join->on('abonnements.personne_id', '=', 'personnes.id')
                    ->where('abonnements.canal', '=', 'lettre');
            })
            ->selectRaw("coalesce(abonnements.statut, 'aucun') AS statut, count(*) AS total")
            ->groupByRaw("coalesce(abonnements.statut, 'aucun')")
            ->get();
        foreach ($lignes as $ligne) {
            $statut[(string) $ligne->statut] = (int) $ligne->total;
        }

        $nature = array_fill_keys(Taxonomy::PERSONNE_EMAIL_NATURES, 0);
        foreach ($base()->selectRaw('personnes.email_nature, count(*) AS total')->groupBy('personnes.email_nature')->get() as $ligne) {
            $nature[(string) $ligne->email_nature] = (int) $ligne->total;
        }

        // Pas de `limit` ici : la différence se fait source par source, le
        // palmarès (20 premières) est coupé après la soustraction.
        $source = [];
        foreach ($base()->selectRaw('personnes.premiere_source, count(*) AS total')->groupBy('personnes.premiere_source')->get() as $ligne) {
            $source[(string) $ligne->premiere_source] = (int) $ligne->total;
        }

        return [
            'total' => $base()->count(),
            'statut' => $statut,
            'nature' => $nature,
            'source' => $source,
            'rattachees' => $base()->whereNotNull('personnes.contact_id')->count(),
        ];
    }

    /**
     * @param  array{total: int, statut: array<string, int>, nature: array<string, int>, source: array<string, int>, rattachees: int}  $a
     * @param  array{total: int, statut: array<string, int>, nature: array<string, int>, source: array<string, int>, rattachees: int}  $b
     * @return array{total: int, statut: array<string, int>, nature: array<string, int>, source: array<string, int>, rattachees: int}
     */
    private function soustraire(array $a, array $b): array
    {
        $diff = static function (array $x, array $y): array {
            $reste = [];
            foreach ($x as $cle => $n) {
                $reste[(string) $cle] = max(0, (int) $n - (int) ($y[$cle] ?? 0));
            }

            return $reste;
        };

        return [
            'total' => max(0, $a['total'] - $b['total']),
            'statut' => $diff($a['statut'], $b['statut']),
            'nature' => $diff($a['nature'], $b['nature']),
            'source' => $diff($a['source'], $b['source']),
            'rattachees' => max(0, $a['rattachees'] - $b['rattachees']),
        ];
    }

    /**
     * FICHE 360° de la personne : identité, abonnement, tâches et timeline
     * (par `person_key`, la même clé que `PersonTimelineController`).
     */
    public function show(Request $request, int $personneId): JsonResponse
    {
        $id = $personneId;

        $workspaceId = $this->businessWorkspace($request);

        return WorkspaceContext::run($workspaceId, function () use ($workspaceId, $id): JsonResponse {
            $personne = $this->personne($workspaceId, $id);

            $abonnement = DB::table('abonnements')
                ->where('workspace_id', $workspaceId)
                ->where('personne_id', $id)
                ->where('canal', 'lettre')
                ->first(['canal', 'statut', 'legal_basis', 'consent_version', 'consent_at', 'consent_text_ref', 'source_slug', 'abonne_at', 'desabonne_at', 'motif_desabonnement']);

            $timeline = DB::table('activities')
                ->where('workspace_id', $workspaceId)
                ->where('person_key', $personne->person_key)
                ->orderByDesc('occurred_at')
                ->orderByDesc('id')
                ->limit(self::MAX_TIMELINE)
                ->get(['id', 'kind', 'title', 'content', 'occurred_at', 'due_at', 'done_at', 'external_ref', DB::raw(ContactPris::SQL_ANNULE_LE)])
                ->map(static fn (object $row): array => [
                    'id' => (int) $row->id,
                    'kind' => $row->kind,
                    'title' => $row->title,
                    // Le texte libre n'est rendu que pour une TÂCHE (saisie ici) :
                    // les notes des autres activités peuvent porter des
                    // coordonnées, et la fiche 360° ne les expose pas non plus.
                    'content' => $row->kind === 'task' ? $row->content : null,
                    'occurred_at' => $row->occurred_at,
                    'due_at' => $row->due_at,
                    'done_at' => $row->done_at,
                    'annule_le' => $row->annule_le,
                    'external_ref' => $row->external_ref,
                ])
                ->all();

            $entreprise = $personne->company_id === null ? null : DB::table('companies')
                ->where('workspace_id', $workspaceId)
                ->where('id', $personne->company_id)
                ->whereNull('deleted_at')
                ->first(['id', 'denomination', 'siren']);

            $opposition = (new StatutOpposition)->pourLignes($workspaceId, [
                $id => ['email' => $this->texte($personne->email ?? null), 'siren' => $this->texte($personne->siren ?? null)],
            ])[$id];

            return $this->ok([
                'personne' => MasquageCoordonnees::masquerTableauSiRequis($this->presenter($personne, $opposition)),
                'abonnement' => $abonnement === null ? null : (array) $abonnement,
                // PV-6 : lecture seule. Colonnes absentes (migration pas encore
                // passée) ou vides : le bloc est simplement vide.
                'contenus_accords' => $this->contenusAccords($workspaceId, $id),
                // Contrat v3 : historique complet, lecture seule (absent si l'interrupteur est éteint).
                ...($this->origineV3Active() ? ['origines' => $this->origineHistorique($personne)] : []),
                'entreprise' => $entreprise === null ? null : (array) $entreprise,
                'taches' => array_values(array_filter($timeline, static fn (array $a): bool => $a['kind'] === 'task')),
                'timeline' => $timeline,
            ]);
        });
    }

    /**
     * TÂCHE ou RELANCE sur une personne — une ligne `activities` de nature
     * `task`, avec son échéance (`due_at`) : la colonne existe depuis le
     * premier schéma, il n'y avait rien à créer. Un double clic ne crée qu'une
     * ligne (empreinte du geste à la minute, comme sur la fiche presse).
     */
    public function storeTache(Request $request, int $personneId): JsonResponse
    {
        $id = $personneId;

        $workspaceId = $this->businessWorkspace($request);

        $data = $request->validate([
            'title' => ['required', 'string', 'min:3', 'max:300'],
            'content' => ['nullable', 'string', 'max:5000'],
            'due_at' => ['nullable', 'date'],
        ]);

        $userId = $this->currentUser($request)->getKey();

        return WorkspaceContext::run($workspaceId, function () use ($workspaceId, $id, $data, $userId): JsonResponse {
            $personne = $this->personne($workspaceId, $id);

            $ref = 'console:personne:' . $id . ':task:' . now()->format('Y-m-d\TH:i') . ':' . substr(sha1((string) $data['title']), 0, 12);

            $existante = DB::table('activities')
                ->where('workspace_id', $workspaceId)
                ->where('external_ref', $ref)
                ->value('id');

            if ($existante !== null) {
                return $this->ok(['activity_id' => (int) $existante, 'deja_consignee' => true]);
            }

            $activityId = (int) DB::table('activities')->insertGetId([
                'workspace_id' => $workspaceId,
                'user_id' => $userId,
                'contact_id' => $personne->contact_id,
                'type' => 'task',
                'kind' => 'task',
                'occurred_at' => now(),
                'due_at' => isset($data['due_at']) ? new \DateTimeImmutable((string) $data['due_at']) : null,
                'person_key' => $personne->person_key,
                'external_ref' => $ref,
                'subject_type' => 'personne',
                'subject_id' => $id,
                'title' => (string) $data['title'],
                'content' => isset($data['content']) ? (string) $data['content'] : null,
                'payload' => json_encode(['surface' => 'console:personnes', 'saisie' => 'manuelle'], JSON_THROW_ON_ERROR),
                'created_at' => now(),
            ]);

            return $this->ok(['activity_id' => $activityId, 'deja_consignee' => false], 201);
        });
    }

    public function terminerTache(Request $request, int $personneId, int $activityId): JsonResponse
    {
        $id = $personneId;

        $workspaceId = $this->businessWorkspace($request);

        return WorkspaceContext::run($workspaceId, function () use ($workspaceId, $id, $activityId): JsonResponse {
            $personne = $this->personne($workspaceId, $id);

            // Les tâches que la fiche montre : lues par `person_key`, elles comprennent les rappels posés sur sa fiche contact.
            $mises = DB::table('activities')
                ->where('workspace_id', $workspaceId)
                ->where('id', $activityId)
                ->where('person_key', $personne->person_key)
                ->where('kind', 'task')
                ->whereNull('done_at')
                ->update(['done_at' => now()]);

            if ($mises === 0) {
                abort(404, 'Tâche introuvable ou déjà terminée.');
            }

            return $this->ok(['activity_id' => $activityId, 'done' => true]);
        });
    }

    /**
     * « RATTACHER À UNE ENTREPRISE » — l'acte qui fait d'une personne un
     * contact du hub. Réutilise `ContactUpserter` : le même dédoublonnage que
     * l'ingestion et l'arbitrage, et le même rattachement automatique par
     * `person_key` (c'est lui qui remplit `personnes.contact_id`).
     *
     * Un NOM est exigé : `contacts.last_name` est NOT NULL, et on ne fabrique
     * jamais un patronyme depuis une adresse. S'il n'a pas été déclaré sur le
     * site, l'opérateur le saisit — il devient alors une valeur déclarée.
     */
    public function rattacher(Request $request, int $personneId): JsonResponse
    {
        $id = $personneId;

        $workspaceId = $this->businessWorkspace($request);

        $data = $request->validate([
            'company_id' => ['required', 'integer', 'min:1'],
            'first_name' => ['nullable', 'string', 'max:120'],
            'last_name' => ['nullable', 'string', 'max:120'],
        ]);

        $userId = (string) $this->currentUser($request)->getKey();

        return WorkspaceContext::run($workspaceId, function () use ($workspaceId, $id, $data, $userId): JsonResponse {
            return DB::transaction(function () use ($workspaceId, $id, $data, $userId): JsonResponse {
                $personne = DB::table('personnes')
                    ->where('workspace_id', $workspaceId)
                    ->where('id', $id)
                    ->lockForUpdate()
                    ->first();

                if ($personne === null) {
                    abort(404);
                }
                if ($personne->contact_id !== null) {
                    abort(409, 'Cette personne est déjà rattachée à une entreprise.');
                }

                $company = DB::table('companies')
                    ->where('workspace_id', $workspaceId)
                    ->where('id', (int) $data['company_id'])
                    ->whereNull('deleted_at')
                    ->first(['id']);
                if ($company === null) {
                    // 404 et non 403 : pas d'oracle d'existence inter-espaces.
                    abort(404, 'Entreprise introuvable dans cet univers.');
                }

                // Rattacher fait entrer la personne au hub et dans les
                // audiences, qui servent à la PROSPECTION : jamais une adresse
                // personnelle sans consentement (L.34-5 CPCE), ni une fiche sans
                // adresse connue.
                $statutLettre = DB::table('abonnements')
                    ->where('personne_id', $id)
                    ->where('canal', 'lettre')
                    ->value('statut');
                // Sans la base légale, exprès : rattacher une demande à son
                // entreprise est un geste humain qui répond à la demande.
                if (! Abonnements::prospectionAutorisee(
                    is_string($personne->email_nature ?? null) ? $personne->email_nature : null,
                    is_string($statutLettre) ? $statutLettre : null,
                )) {
                    abort(422, 'Rattachement refusé : adresse personnelle sans consentement, ou adresse inconnue. Aucune prospection n’est possible pour cette personne.');
                }

                $firstName = $this->texte($data['first_name'] ?? null) ?? $this->texte($personne->first_name);
                $lastName = $this->texte($data['last_name'] ?? null) ?? $this->texte($personne->last_name);
                if ($lastName === null) {
                    abort(422, 'Nom de famille requis pour créer la fiche contact : il n’a pas été déclaré sur le site.');
                }

                $abonnement = DB::table('abonnements')
                    ->where('personne_id', $id)
                    ->where('canal', 'lettre')
                    ->where('statut', 'abonne')
                    ->first(['consent_version', 'consent_at', 'consent_text_ref']);

                $upserted = $this->contacts->upsert(
                    workspaceId: $workspaceId,
                    companyId: (int) $company->id,
                    personKey: (string) $personne->person_key,
                    externalRef: null,
                    email: $this->texte($personne->email),
                    firstName: $firstName,
                    lastName: $lastName,
                    phone: null,
                    legalBasis: (string) $personne->legal_basis,
                    consentVersion: $abonnement === null ? null : $this->texte($abonnement->consent_version),
                    consentAt: $abonnement === null || $abonnement->consent_at === null ? null : new \DateTimeImmutable((string) $abonnement->consent_at),
                    consentTextRef: $abonnement === null ? null : $this->texte($abonnement->consent_text_ref),
                    discoverySource: 'site',
                );

                if ($upserted === null) {
                    throw new RuntimeException('ContactUpserter a refusé une fiche munie d’un nom : état incohérent.');
                }

                // Le rattachement automatique de `ContactUpserter` suit le
                // drapeau d'ingestion ; ce geste-ci est explicite, il lie
                // toujours (à l'entreprise EFFECTIVE du contact retrouvé).
                $this->contacts->lierPersonne(
                    $workspaceId,
                    (string) $personne->person_key,
                    $upserted[0],
                    (int) (DB::table('contacts')->where('id', $upserted[0])->whereNull('deleted_at')->value('company_id') ?? $company->id),
                );

                // Le nom saisi par l'opérateur devient la valeur déclarée de la
                // personne : les deux fiches disent désormais la même chose.
                DB::table('personnes')->where('id', $id)->update(array_filter([
                    'first_name' => $firstName,
                    'last_name' => $lastName,
                    'updated_at' => now(),
                ], static fn (mixed $v): bool => $v !== null));

                $relue = DB::table('personnes')->where('id', $id)->first(['contact_id', 'company_id']);

                DB::table('activities')->insert([
                    'workspace_id' => $workspaceId,
                    'user_id' => $userId,
                    'contact_id' => $upserted[0],
                    'type' => 'reclassified',
                    'kind' => 'reclassified',
                    'occurred_at' => now(),
                    'person_key' => $personne->person_key,
                    'subject_type' => 'personne',
                    'subject_id' => $id,
                    'title' => 'Rattachée à une entreprise',
                    'payload' => json_encode([
                        'surface' => 'console:personnes',
                        'company_id' => $relue?->company_id === null ? null : (int) $relue->company_id,
                        'contact_id' => $upserted[0],
                        'by' => $userId,
                    ], JSON_THROW_ON_ERROR),
                    'created_at' => now(),
                ]);

                return $this->ok([
                    'personne_id' => $id,
                    'contact_id' => $upserted[0],
                    // L'entreprise EFFECTIVE : si un contact de même clé existait
                    // déjà ailleurs, `ContactUpserter` l'a retrouvé — on le dit.
                    'company_id' => $relue?->company_id === null ? null : (int) $relue->company_id,
                    'contact_created' => $upserted[1] === 'created',
                ]);
            });
        });
    }

    /**
     * EXPORT CSV du segment filtré. Les coordonnées ne sortent en clair
     * qu'avec `contacts.view_pii` ; les personnes opposées ou à l'adresse
     * morte n'en sortent jamais (même règle que l'éligibilité).
     *
     * Entrepreneurs individuels (03/10/2026, confirmé par le fondateur) : une
     * personne rattachée à une fiche dont la catégorie juridique INSEE
     * commence par 1 (`EligibiliteAdresse::estEntrepriseIndividuelle`) n'est
     * jamais destinataire d'une campagne. Elle ne sort donc pas du fichier
     * par défaut ; avec `inclure_non_prospectables=oui`, elle sort avec
     * « Prospection autorisée » à non et la colonne « Entrepreneur
     * individuel » à oui.
     *
     * Quarantaine (lot N5) : une adresse venue d'un site deviné non vérifié
     * (`QuarantaineSite`) ne sort jamais, quelle que soit l'option.
     * Provenance tiers (N12) : une personne apportée par un tiers dont
     * l'information est insuffisante (`ProvenanceTiers`) ne sort JAMAIS,
     * quelle que soit l'option — c'est une interdiction, pas une préférence.
     */
    public function export(Request $request): StreamedResponse
    {
        $workspaceId = $this->businessWorkspace($request);
        $filtres = $this->filtres($request);
        $masquer = MasquageCoordonnees::requis();
        // Par défaut, l'export ne sort QUE les personnes qu'on peut prospecter
        // (`Abonnements::prospectionAutorisee`) : c'est le fichier type qu'on
        // réimporte un jour dans un outil d'envoi. Les autres ne sortent que
        // sur demande explicite, et la colonne le dit ligne par ligne.
        $choix = $request->validate([
            'inclure_non_prospectables' => ['nullable', 'string', 'in:oui,non'],
        ]);
        $tous = ($choix['inclure_non_prospectables'] ?? null) === 'oui';

        $entete = ['Adresse', 'Prénom', 'Nom', 'Nature', 'Source', 'Statut lettre', 'Base légale (lettre)', 'Consentement (version)', 'Consentement le', 'Prospection autorisée', 'Rattachée', 'SIREN', 'Dernière interaction', 'Entrepreneur individuel'];

        $ecrites = 0;
        $complet = false;
        $reponse = FichierCsv::preparer($workspaceId, 'personnes-lettre-guide-' . now()->format('Y-m-d') . '.csv', function ($out, OppositionsExport $oppositions) use ($workspaceId, $filtres, $masquer, $entete, $tous, &$ecrites, &$complet): void {
            fputcsv($out, $entete);

            $requete = Abonnements::exclureOpposees($this->requete($workspaceId, $filtres))
                ->addSelect('companies.legal_form');
            if (! $tous) {
                $requete = Abonnements::limiterAuxProspectables($requete);
                // Même règle qu'`EligibiliteAdresse::estEntrepriseIndividuelle`
                // (forme juridique, espaces retirés, commençant par 1), posée
                // sur la jointure déjà restreinte aux personnes de l'espace :
                // rien à indexer. Sans fiche (LEFT JOIN nul) : rien à exclure.
                $requete->whereRaw("COALESCE(btrim(companies.legal_form), '') NOT LIKE '1%'");
            }
            // 🔴 NON DIFFUSIBLE INSEE (lot N8, réserve S1 de #313) : la
            // personne d'une fiche opposée à la diffusion ne sort JAMAIS —
            // même avec `inclure_non_prospectables=oui` (non diffusible =
            // hors de TOUTE prospection, sans exception). Même jointure,
            // rien à indexer ; sans fiche (LEFT JOIN nul) : rien à exclure.
            // Rien n'est effacé.
            $requete->whereNull('companies.insee_non_diffusible_le');
            // 🔴 QUARANTAINE (lot N5, `QuarantaineSite`) : une adresse
            // venue d'un site deviné non vérifié ne sort JAMAIS — même
            // avec `inclure_non_prospectables=oui`. Posée sur la jointure
            // déjà restreinte aux personnes de l'espace (fiche par clé
            // primaire) : aucun balayage de `companies`. Rien n'est effacé.
            $requete->whereRaw('NOT ' . QuarantaineSite::personneLettreSql('personnes', 'companies'));
            // 🔴 PROVENANCE TIERS (N12) : la personne apportée sans
            // information suffisante ne sort JAMAIS — même avec
            // `inclure_non_prospectables=oui`. Une sous-requête indexée par
            // personne déjà restreinte à l'espace ; rien n'est effacé.
            $requete->whereRaw('NOT ' . ProvenanceTiers::informationInsuffisanteSql('personnes', 'contact_id'));
            // Le profil LinkedIn du contact relié, et la fiche : opposé, ou à l'adresse d'un collègue opposé, elle ne sort pas (`fermerLignes`).
            $requete->selectRaw('ct_relie.linkedin_url, personnes.company_id AS fiche_id, ct_relie.company_id AS fiche_liee')
                ->leftJoin('contacts as ct_relie', fn ($j) => $j->on('ct_relie.id', '=', 'personnes.contact_id')->on('ct_relie.workspace_id', '=', 'personnes.workspace_id'));

            // Même plafond que tous les exports du dépôt (G41-007), même
            // ligne témoin lue en plus pour distinguer « complet » de
            // « coupé ». `PlafondExport::parcourirParLots()` n'accepte qu'un
            // builder Eloquent ; `personnes` n'a pas de modèle — le
            // parcours est donc écrit ici, à l'identique.
            $plafond = PlafondExport::lignes();
            $lues = 0;
            $tronque = false;
            $ecrire = function (\stdClass $p) use ($out, $masquer, &$ecrites): void {
                $ecrites++;
                $ei = EligibiliteAdresse::estEntrepriseIndividuelle($p->legal_form ?? null);
                // Chaque cellule est NEUTRALISÉE : prénom, nom, source et
                // version viennent d'un formulaire public (injection de
                // formule à l'ouverture dans un tableur).
                fputcsv($out, CelluleCsv::ligne([
                    $masquer ? MasquageCoordonnees::email($p->email) : $p->email,
                    $p->first_name,
                    $p->last_name,
                    $p->email_nature,
                    $p->premiere_source,
                    $p->statut_lettre ?? 'aucun',
                    $p->base_lettre,
                    $p->consent_version,
                    $p->consent_at,
                    ! $ei && Abonnements::prospectionAutorisee(
                        is_string($p->email_nature) ? $p->email_nature : null,
                        is_string($p->statut_lettre) ? $p->statut_lettre : null,
                        is_string($p->legal_basis ?? null) ? $p->legal_basis : null,
                    ) ? 'oui' : 'non',
                    $p->contact_id === null ? 'non' : 'oui',
                    $p->siren,
                    $p->derniere_interaction_at,
                    $ei ? 'oui' : 'non',
                ]));
            };
            $requete->chunkById(min(OppositionsExport::LOT, $plafond + 1), function ($lot) use (&$lues, &$tronque, $plafond, $ecrire, $oppositions): bool {
                $tronque = $lues + $lot->count() > $plafond;
                // Registre (domaine, SIREN), « ne pas démarcher », demandes d'opposition : lus par lot.
                $oppositions->fermerLignes($lot->take($plafond - $lues))->each($ecrire);
                $lues += $lot->count();
                FichierCsv::respirer();

                return ! $tronque;
            }, 'personnes.id', 'id');
            if ($tronque) {
                PlafondExport::ecrireAvertissement($out, count($entete));
            }
            $complet = ! $tronque;
        }, PlafondExport::entetes());

        // Ce que l'écran doit dire : combien de personnes du filtre ne sont PAS dans le fichier. Inconnu (absent) si l'export est coupé,
        // ou assez long pour partir au fil de l'eau.
        if ($complet) {
            $duFiltre = WorkspaceContext::run($workspaceId, fn (): int => $this->requete($workspaceId, $filtres)->count());
            $reponse->headers->set('X-Personnes-Ecartees', (string) max(0, $duFiltre - $ecrites));
        }

        return $reponse;
    }

    // ── Internes ────────────────────────────────────────────────────────────

    /**
     * @return array{source: ?string, statut_lettre: ?string, nature: ?string, rattachee: ?string, q: ?string, fermees: string, origine_famille: ?string, origine_detail: ?string, origine_reseau: ?string}
     */
    private function filtres(Request $request): array
    {
        $v = $request->validate([
            'source' => ['nullable', 'string', 'max:80'],
            'statut_lettre' => ['nullable', 'string', 'in:abonne,desabonne,aucun'],
            'nature' => ['nullable', 'string', 'in:' . implode(',', Taxonomy::PERSONNE_EMAIL_NATURES)],
            'rattachee' => ['nullable', 'string', 'in:oui,non'],
            'q' => ['nullable', 'string', 'max:120'],
            // Contrat v3 de l'origine : filtre par famille / détail du dictionnaire
            // fermé. Plafond de 80 caractères SEULEMENT interrupteur allumé :
            // éteint, comportement historique inchangé.
            'origine_famille' => ['nullable', 'string', ...($this->origineV3Active() ? ['max:80'] : [])],
            'origine_detail' => ['nullable', 'string', ...($this->origineV3Active() ? ['max:80'] : [])],
            // PO-L : un seul réseau (jeton fermé). Un tableau est refusé par `string`.
            'origine_reseau' => ['nullable', 'string', 'regex:' . RequetesOrigines::JETON],
        ]);
        $origineReseau = $this->filtreReseau($v['origine_reseau'] ?? null, $this->businessWorkspace($request));

        [$origineFamille, $origineDetail] = $this->filtreOrigine($v['origine_famille'] ?? null, $v['origine_detail'] ?? null);

        return [
            'origine_famille' => $origineFamille,
            'origine_detail' => $origineDetail,
            'origine_reseau' => $origineReseau,
            'source' => $this->texte($v['source'] ?? null),
            'statut_lettre' => $this->texte($v['statut_lettre'] ?? null),
            'nature' => $this->texte($v['nature'] ?? null),
            'rattachee' => $this->texte($v['rattachee'] ?? null),
            'q' => $this->texte($v['q'] ?? null),
            'fermees' => EntreprisesFermees::mode($request->query('fermees')),
        ];
    }

    /**
     * Filtre d'origine (contrat v3). Interrupteur éteint : ignoré, comme si le
     * paramètre n'existait pas. Allumé : doit nommer une famille (et un détail
     * de CETTE famille) du dictionnaire, sinon 422.
     *
     * @return array{0: ?string, 1: ?string}
     */
    private function filtreOrigine(mixed $famille, mixed $detail): array
    {
        $famille = $this->texte(is_string($famille) ? $famille : null);
        $detail = $this->texte(is_string($detail) ? $detail : null);
        if (! $this->origineV3Active() || ($famille === null && $detail === null)) {
            return [null, null];
        }

        $valide = match (true) {
            $famille !== null && $detail !== null => OrigineDictionnaire::valide($famille, $detail),
            $famille !== null => OrigineDictionnaire::familleConnue($famille),
            default => false, // un détail seul est ambigu (« autre_non_classe » existe dans chaque famille)
        };
        if (! $valide) {
            throw ValidationException::withMessages(['origine_famille' => 'Famille ou détail d\'origine inconnu du dictionnaire.']);
        }

        return [$famille, $detail];
    }

    /**
     * PO-L : filtre « réseau ». Porte = `FiltreOrigine::actif()` (jamais le
     * drapeau lu directement). Porte fermée et paramètre présent : 422, jamais
     * une liste non filtrée présentée comme filtrée.
     */
    private function filtreReseau(mixed $reseau, string $workspaceId): ?string
    {
        $reseau = is_string($reseau) ? $this->texte($reseau) : null;
        if ($reseau === null) {
            return null;
        }
        if (str_contains($reseau, "\n") || ! FiltreOrigine::actif($workspaceId)) {
            throw ValidationException::withMessages(['origine_reseau' => str_contains($reseau, "\n") ? 'validation' : 'origine_lecture_inactive']);
        }

        return $reseau;
    }

    /** Contrat v3 : interrupteur allumé ET colonne présente (fenêtre de déploiement). */
    private function origineV3Active(): bool
    {
        return (bool) config('origines.v3_enabled') && Schema::hasColumn('personnes', 'origines');
    }

    /**
     * @param  array{source: ?string, statut_lettre: ?string, nature: ?string, rattachee: ?string, q: ?string, fermees: string, origine_famille?: ?string, origine_detail?: ?string, origine_reseau?: ?string}  $f
     */
    public function requete(string $workspaceId, array $f): Builder
    {
        $requete = DB::table('personnes')
            ->leftJoin('abonnements', function ($join): void {
                $join->on('abonnements.personne_id', '=', 'personnes.id')
                    ->where('abonnements.canal', '=', 'lettre');
            })
            ->leftJoin('companies', 'companies.id', '=', 'personnes.company_id')
            ->where('personnes.workspace_id', $workspaceId)
            ->select([
                'personnes.id',
                'personnes.person_key',
                'personnes.email',
                'personnes.first_name',
                'personnes.last_name',
                'personnes.email_nature',
                'personnes.locale',
                'personnes.premiere_source',
                'personnes.premiere_source_at',
                'personnes.derniere_interaction_at',
                'personnes.legal_basis',
                'personnes.contact_id',
                'personnes.company_id',
                'personnes.rattachee_at',
                'abonnements.statut AS statut_lettre',
                'abonnements.legal_basis AS base_lettre',
                'abonnements.consent_version',
                'abonnements.consent_at',
                'abonnements.source_slug AS placement',
                'companies.denomination',
                'companies.siren',
            ]);

        // Fiche demande : téléphone et entreprise DÉCLARÉS dans la demande.
        // Colonnes lues seulement si la migration est passée (le téléphone est
        // masqué comme tout `phone` par `MasquageCoordonnees`).
        if (PersonnesIngestService::colonnesDemandePresentes()) {
            $requete->addSelect(['personnes.phone', 'personnes.entreprise_declaree']);
        }

        // Contrat v3 : l'historique des origines, en LECTURE SEULE.
        if ($this->origineV3Active()) {
            $requete->addSelect('personnes.origines');
            if (($f['origine_famille'] ?? null) !== null) {
                $motif = ['famille' => $f['origine_famille']];
                if (($f['origine_detail'] ?? null) !== null) {
                    $motif['detail'] = $f['origine_detail'];
                }
                // Confinement jsonb (index GIN) : au moins une entrée de l'historique correspond.
                // Une entrée masquée (`masque_le`) ne compte pas : le préfiltre GIN reste,
                // puis on exige une entrée correspondante NON masquée.
                $requete->whereRaw('personnes.origines @> ?::jsonb', [json_encode([$motif], JSON_THROW_ON_ERROR)]);
                $requete->whereRaw(
                    'EXISTS (SELECT 1 FROM jsonb_array_elements(personnes.origines) AS e(v) WHERE e.v @> ?::jsonb AND (e.v -> \'masque_le\') IS NULL)',
                    [json_encode($motif, JSON_THROW_ON_ERROR)],
                );
            }
        }

        // PO-L : filtre « réseau ». Échec fermé : porte fermée ⇒ aucune ligne.
        if (($f['origine_reseau'] ?? null) !== null) {
            if (! FiltreOrigine::actif($workspaceId)) {
                $requete->whereRaw('1 = 0');
            } else {
                $motif = json_encode(['reseau' => $f['origine_reseau']], JSON_THROW_ON_ERROR);
                $requete->whereRaw('personnes.origines @> ?::jsonb', ['[' . $motif . ']']);
                $requete->whereRaw(
                    'EXISTS (SELECT 1 FROM jsonb_array_elements(personnes.origines) AS e(v) WHERE e.v @> ?::jsonb AND (e.v -> \'masque_le\') IS NULL)',
                    [$motif],
                );
            }
        }

        // FERMÉES INSEE (décision du 27/10/2026) : la personne d'une fiche
        // fermée n'apparaît ni dans la liste ni dans l'export par défaut ;
        // `fermees=inclure|seules` la remet. Sans fiche (LEFT JOIN nul), rien à exclure.
        EntreprisesFermees::appliquer($requete, $f['fermees'], 'companies');

        if ($f['source'] !== null) {
            $requete->where('personnes.premiere_source', $f['source']);
        }
        if ($f['statut_lettre'] === 'aucun') {
            $requete->whereNull('abonnements.id');
        } elseif ($f['statut_lettre'] !== null) {
            $requete->where('abonnements.statut', $f['statut_lettre']);
        }
        if ($f['nature'] !== null) {
            $requete->where('personnes.email_nature', $f['nature']);
        }
        if ($f['rattachee'] === 'oui') {
            $requete->whereNotNull('personnes.contact_id');
        } elseif ($f['rattachee'] === 'non') {
            $requete->whereNull('personnes.contact_id');
        }
        if ($f['q'] !== null) {
            // Les jokers `%` et `_` sont NEUTRALISÉS : sans cela, un compte qui
            // voit l'adresse masquée la reconstituerait lettre par lettre
            // (`q=a%`, `q=ab%`…). Et sans `contacts.view_pii`, on ne cherche
            // que dans les NOMS : chercher dans l'adresse serait le même oracle.
            $terme = addcslashes($f['q'], '%_\\');
            $dansAdresse = ! MasquageCoordonnees::requis();
            $requete->where(function (Builder $q) use ($terme, $dansAdresse): void {
                $q->where('personnes.last_name', 'ilike', $terme . '%')
                    ->orWhere('personnes.first_name', 'ilike', $terme . '%');
                if ($dansAdresse) {
                    $q->orWhere('personnes.email', 'ilike', $terme . '%');
                }
            });
        }

        return $requete;
    }

    /**
     * @param  array{opposee: bool, motifs: list<string>}|null  $opposition  statut D14 (lecture seule), lu par lot par l'appelant
     * @return array<string, mixed>
     */
    private function presenter(\stdClass $p, ?array $opposition = null, bool $reseaux = false): array
    {
        return [
            'opposition' => $opposition ?? ['opposee' => false, 'motifs' => []],
            'id' => (int) $p->id,
            'person_key' => $p->person_key,
            'email' => $p->email,
            'first_name' => $p->first_name,
            'last_name' => $p->last_name,
            'email_nature' => $p->email_nature,
            'locale' => $p->locale ?? null,
            'premiere_source' => $p->premiere_source,
            'premiere_source_at' => $p->premiere_source_at,
            'derniere_interaction_at' => $p->derniere_interaction_at,
            'legal_basis' => $p->legal_basis,
            'statut_lettre' => $p->statut_lettre ?? null,
            'base_lettre' => $p->base_lettre ?? null,
            // LA règle (`Abonnements::prospectionAutorisee`), calculée ici pour
            // que la console n'en écrive pas une seconde.
            'prospection_autorisee' => Abonnements::prospectionAutorisee(
                is_string($p->email_nature ?? null) ? $p->email_nature : null,
                is_string($p->statut_lettre ?? null) ? $p->statut_lettre : null,
                is_string($p->legal_basis ?? null) ? $p->legal_basis : null,
            ),
            'placement' => $p->placement ?? null,
            'rattachee' => $p->contact_id !== null,
            'contact_id' => $p->contact_id === null ? null : (int) $p->contact_id,
            'company_id' => $p->company_id === null ? null : (int) $p->company_id,
            'entreprise' => ($p->denomination ?? null) ?? ($p->siren ?? null),
            'phone' => $p->phone ?? null,
            'entreprise_declaree' => $p->entreprise_declaree ?? null,
            // L3c-0 (ADR contrat v3 § 6, I1) : AUCUNE PURGE. Clé conservée pour
            // les lecteurs existants, valeur toujours `null`.
            'purge_prevue_le' => null,
        ] + $this->origineLecture($p) + ($reseaux ? ['reseaux' => $this->reseauxDistincts($p)] : []);
    }

    /**
     * PO-L : réseaux distincts, triés, des entrées NON masquées (lecture seule).
     *
     * @return list<string>
     */
    private function reseauxDistincts(\stdClass $p): array
    {
        $brut = property_exists($p, 'origines') ? (is_string($p->origines) ? json_decode($p->origines, true) : $p->origines) : null;
        $reseaux = [];
        foreach (is_array($brut) ? $brut : [] as $o) {
            if (is_array($o) && ! ContenusAccords::estMasquee($o) && is_string($o['reseau'] ?? null) && $o['reseau'] !== '') {
                $reseaux[$o['reseau']] = true;
            }
        }
        $liste = array_map('strval', array_keys($reseaux));
        sort($liste, SORT_STRING);

        return $liste;
    }

    /**
     * Historique des origines (contrat v3), liste blanche de clés, du plus
     * ancien au plus récent. Vide si l'interrupteur est éteint.
     *
     * @return list<array<string, mixed>>
     */
    private function origineHistorique(\stdClass $p): array
    {
        if (! property_exists($p, 'origines')) {
            return [];
        }
        $brut = is_string($p->origines) ? json_decode($p->origines, true) : $p->origines;
        $droitLien = ! MasquageCoordonnees::requis();

        return is_array($brut)
            ? array_values(array_map(
                static fn (array $o): array => ContenusAccords::presenterOrigine($o, $droitLien),
                array_filter($brut, static fn (mixed $o): bool => is_array($o) && ! ContenusAccords::estMasquee($o)),
            ))
            : [];
    }

    /**
     * Champs d'origine (contrat v3), LECTURE SEULE : `origine` (la plus récente)
     * et `origines_nombre`. Absents tant que l'interrupteur est éteint.
     *
     * @return array<string, mixed>
     */
    private function origineLecture(\stdClass $p): array
    {
        if (! property_exists($p, 'origines')) {
            return [];
        }
        $liste = $this->origineHistorique($p);

        return ['origine' => $liste === [] ? null : $liste[array_key_last($liste)], 'origines_nombre' => count($liste)];
    }

    /** @return array<string, mixed> */
    private function contenusAccords(string $workspaceId, int $id): array
    {
        $ligne = Schema::hasColumn('personnes', 'accords_at')
            ? DB::table('personnes')->where('workspace_id', $workspaceId)->where('id', $id)
                ->first(['origine_contenu', 'guides_recus', 'consentements', 'opposition_at'])
            : null;

        return ContenusAccords::bloc(
            $ligne->origine_contenu ?? null,
            $ligne->guides_recus ?? null,
            $ligne->consentements ?? null,
            $ligne->opposition_at ?? null,
            ! MasquageCoordonnees::requis(), // lecture seule (sans contacts.view_pii) : pas de lien
        );
    }

    private function personne(string $workspaceId, int $id): \stdClass
    {
        $personne = $this->requete($workspaceId, ['source' => null, 'statut_lettre' => null, 'nature' => null, 'rattachee' => null, 'q' => null, 'fermees' => EntreprisesFermees::INCLURE])
            ->where('personnes.id', $id)
            ->first();

        if ($personne === null) {
            abort(404);
        }

        return $personne;
    }

    private function texte(mixed $valeur): ?string
    {
        return is_string($valeur) && trim($valeur) !== '' ? trim($valeur) : null;
    }
}
