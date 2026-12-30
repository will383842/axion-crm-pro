<?php

namespace App\Http\Controllers\Api;

use App\Crm\Joignabilite\Joignabilite;
use App\Crm\NePasDemarcher\NePasDemarcher;
use App\Crm\Opposition\StatutOpposition;
use App\Crm\Opposition\StatutTelephone;
use App\Crm\Sollicitations\DernierMessage;
use App\Crm\Sollicitations\EnsembleSollicite;
use App\Crm\Sollicitations\FiltresSollicitation;
use App\Crm\Telephone\EtatAppel;
use App\Http\Controllers\Api\Crm\ContactsGestesController;
use App\Http\Controllers\Concerns\VerrouOptimiste;
use App\Models\Contact;
use App\Support\ContactQueryFilters;
use App\Support\DelaiRequeteSql;
use App\Support\EntreprisesFermees;
use App\Support\LectureParIndex;
use App\Support\MasquageCoordonnees;
use App\Support\PageDeListe;
use App\Support\PanneSansCoordonnee;
use App\Support\RecherchePersonne;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Spatie\QueryBuilder\QueryBuilder;

class ContactsController extends ApiController
{
    use VerrouOptimiste;

    /**
     * @OA\Get(path="/contacts", tags={"Contacts"}, summary="Liste paginée des contacts",
     *     security={{"sanctumCookie":{}}},
     *
     *     @OA\Response(response=200, description="OK"))
     *
     * ⚠️ Cette méthode a longtemps renvoyé `['data' => [], 'meta' => ['total' => 0]]`
     * EN DUR. La page « Contacts » de la console était donc vide pour tout le
     * monde, alors que la base en compte 1,3 M — et personne ne l'a vu, parce
     * que les deux seuls tests qui touchaient cette route vérifiaient qu'elle
     * répondait 200 et qu'elle ne renvoyait pas 500. Un bouchon vide satisfait
     * les deux. Les tests de `ContactsIndexTest` vérifient désormais le
     * CONTENU, seule chose qu'un bouchon ne peut pas imiter.
     */
    public function index(Request $r): JsonResponse
    {
        $perPage = min(100, max(1, (int) $r->query('per_page', 25)));
        $workspaceId = app()->bound('workspace.id') ? app('workspace.id') : null;

        // Table absente (environnement frais) ou pas de workspace résolu →
        // liste vide plutôt qu'une 500, et SURTOUT jamais de fuite entre
        // tenants : sans workspace, on ne montre rien.
        if (! Schema::hasTable('contacts') || $workspaceId === null) {
            return $this->ok(['data' => [], 'meta' => $this->meta(0, $perPage, 1, 1)]);
        }

        $masquer = MasquageCoordonnees::requis();
        $brutPage = $r->query('page');
        $numero = is_numeric($brutPage) ? min(1_000_000, max(1, (int) $brutPage)) : 1;

        $refus = FiltresSollicitation::refus($r, (string) $workspaceId);
        if ($refus !== null) {
            return $this->ok(FiltresSollicitation::reponse($refus, $perPage));
        }

        try {
            $base = Contact::query()
                // Scope EXPLICITE en plus de la RLS : la défense en
                // profondeur du lot L0 vaut pour les deux couches.
                ->where('workspace_id', $workspaceId)
                ->whereNull('deleted_at');
            $qb = QueryBuilder::for($base)
                ->allowedFilters(...ContactQueryFilters::allowed($personnes, $vaste))
                ->allowedSorts(...['last_name', 'email_score', 'created_at'])
                // Tri par défaut sur `id` DÉCROISSANT, adossé à l'index
                // `(workspace_id, id DESC)` : un tri sur `last_name` aurait
                // imposé un tri sur disque de 1,3 M de lignes pour en afficher
                // 50 — le défaut mesuré à 6,4 s sur la liste entreprises.
                ->defaultSort('-id');
            // Des milliers de contacts ont le même nom, la même note ou la même date d'import : sans départage, une ligne pouvait
            // revenir ou manquer d'une page à l'autre.
            if ($r->filled('sort')) {
                $qb->orderByDesc('contacts.id');
            }

            // Fermées INSEE (27/10/2026) : le contact d'une fiche fermée est masqué par défaut (`fermees=inclure|seules`).
            // Le total est compté PAR DIFFÉRENCE, avant de poser la condition, DATÉ, et `null` tant qu'il n'est pas connu : la
            // première ouverture ne l'attend plus. Les LIGNES sont toujours lues et font foi (`PageDeListe`).
            $fermees = EntreprisesFermees::mode($r->query('fermees'));
            $baseTotal = $qb->toBase();
            $compte = EntreprisesFermees::totalContactsDate($baseTotal, $fermees, $workspaceId, ($personnes ?? 0) <= RecherchePersonne::COMPTEES_TOUT_DE_SUITE && $vaste !== true);

            // Les identifiants de la page d'abord (index couvrant : l'OFFSET ne saute que des identifiants), en suivant l'index
            // quand il sert l'ordre demandé ; puis ces seules lignes, remises dans le même ordre.
            $debut = ($numero - 1) * $perPage;
            $parIndex = ! $r->filled('filter') && ! $r->filled('sort') && $fermees !== EntreprisesFermees::SEULES;
            EntreprisesFermees::appliquerAPageDeContacts($qb, $fermees, $parIndex ? $debut + $perPage : null);
            $qb->offset($debut)->limit($perPage + 1);
            $lire = static fn (): array => $qb->get(['contacts.id'])->map(static fn (Contact $c): int => $c->id)->values()->all();
            // Recherche trop large pour être choisie (« ma »), sans autre filtre ni tri : l'ordre de l'index remplit vite la page.
            $large = $personnes === RecherchePersonne::NON_CHOISIES && RecherchePersonne::disponible() && ! $r->filled('sort')
                && array_keys((array) $r->query('filter')) === ['nom'] && $fermees !== EntreprisesFermees::SEULES;
            $lues = $parIndex || $large ? LectureParIndex::suivre($lire) : EnsembleSollicite::lirePage($vaste === true, static fn (): array => LectureParIndex::avecEnsemble($lire));
            $meta = PageDeListe::meta($compte, $numero, $perPage, count($lues));
            if ($meta['total'] === null && $compte['total'] !== null) {
                EntreprisesFermees::recompterContactsApres($baseTotal, $fermees, $workspaceId);
            }
            $ids = array_slice($lues, 0, $perPage);
            $parId = Contact::query()
                ->where('workspace_id', $workspaceId)
                ->whereNull('deleted_at')
                ->with('company:id,denomination,siren')
                ->whereIn('id', $ids)
                ->get()
                ->keyBy('id');
            $contacts = [];
            foreach ($ids as $id) {
                $contact = $parId->get($id);
                if ($contact !== null) {
                    $contacts[] = $contact;
                }
            }

            // Statut d'opposition (D14) : lu par lot pour la page entière, AVANT tout masquage de l'adresse.
            $lignes = [];
            foreach ($contacts as $c) {
                $lignes[$c->id] = ['email' => is_string($c->email) ? $c->email : null, 'siren' => $c->company?->siren];
            }
            $oppositions = (new StatutOpposition)->pourLignes($workspaceId, $lignes);
            // « Ne pas démarcher » et profil LinkedIn opposé ferment aussi l'adresse : la joignabilité le dit, le lien `mailto:` est coupé.
            $npd = NePasDemarcher::exclues($workspaceId, array_map(static fn (array $l): string => (string) $l['siren'], array_values($lignes)));
            $profils = (new StatutOpposition)->liensRefuses($workspaceId, array_column(array_map(static fn (Contact $c): array => ['id' => $c->id, 'lien' => $c->linkedin_url], $contacts), 'lien', 'id'));
            $interdits = array_fill_keys(array_keys(array_filter($lignes, static fn (array $l, int $id): bool => $oppositions[$id]['opposee'] || isset($npd[(string) $l['siren']]) || isset($profils[$id]), ARRAY_FILTER_USE_BOTH)), true);

            // V4-15 : pas de lien d'appel vers une personne qui refuse d'être appelée. Lu par lot, sur toutes ses fiches.
            $telephones = (new EtatAppel)->pourContacts($workspaceId, array_map(static fn (Contact $c): int => $c->id, $contacts));

            $messages = DernierMessage::contacts($workspaceId, array_map(static fn (Contact $c): int => $c->id, $contacts));

            return $this->ok([
                'data' => array_map(fn (Contact $c): array => $this->present($c, $masquer, $oppositions[$c->id] ?? null, isset($interdits[$c->id])) + ['etat_telephone' => $telephones[$c->id] ?? StatutTelephone::INCONNU, 'dernier_message' => $messages[$c->id] ?? null], $contacts),
                'meta' => $meta + ($messages === null ? ['sollicitations_illisibles' => true] : []),
            ]);
        } catch (\Throwable $e) {
            if (($vaste ?? null) === true && DelaiRequeteSql::estDepassement($e)) {
                return $this->ok(FiltresSollicitation::reponse(EnsembleSollicite::LISTE_TROP_LONGUE, $perPage));
            }
            PanneSansCoordonnee::journaliser('contacts.index failed', $e);

            return $this->ok([
                'data' => [],
                // Lecture impossible : le total est inconnu, pas nul, et la page reste celle demandée.
                'meta' => ['total' => null, 'per_page' => $perPage, 'current_page' => $numero, 'last_page' => null, 'degraded' => true],
            ]);
        }
    }

    /**
     * @return array{total: int, per_page: int, current_page: int, last_page: int}
     */
    private function meta(int $total, int $perPage, int $currentPage, int $lastPage): array
    {
        return ['total' => $total, 'per_page' => $perPage, 'current_page' => $currentPage, 'last_page' => $lastPage];
    }

    /**
     * Projection EXPLICITE : renvoyer le modèle brut exposerait au fil de l'eau
     * toute colonne ajoutée par une migration future — y compris des colonnes
     * qui n'ont rien à faire dans une liste (`normalized_hash`, `metadata`…).
     *
     * @param  array{opposee: bool, motifs: list<string>}|null  $opposition
     * @param  bool  $interdit  adresse fermée, quel qu'en soit le motif
     * @return array<string, mixed>
     */
    private function present(Contact $c, bool $masquer, ?array $opposition = null, bool $interdit = false): array
    {
        return [
            'opposition' => $opposition ?? ['opposee' => false, 'motifs' => []],
            'id' => $c->id,
            'first_name' => $c->first_name,
            'last_name' => $c->last_name,
            'role' => $c->role,
            // Coordonnées masquées pour les comptes en lecture seule (§2.10).
            // Le masquage est décidé UNE fois par requête, pas par ligne : sur
            // 50 lignes, cinquante vérifications de permission identiques.
            'email' => $masquer ? MasquageCoordonnees::email($c->email) : $c->email,
            'email_status' => $c->email_status,
            // Chantier D — l'état calculé (`Joignabilite`), null tant que
            // `crm:joignabilite:calculer` n'est pas passé.
            // Opposée depuis le calcul : dite interdite, comme sur la fiche de son entreprise.
            'joignabilite' => $interdit && trim((string) $c->email) !== '' ? Joignabilite::EMAIL_INTERDIT : $c->getAttribute('joignabilite'),
            'email_score' => $c->email_score,
            'phone' => $masquer ? MasquageCoordonnees::telephone($c->phone) : $c->phone,
            ...MasquageCoordonnees::lienDePersonne($c->linkedin_url, $masquer),
            'discovery_source' => $c->discovery_source,
            'company_id' => $c->company_id,
            'company' => $c->company === null ? null : [
                'id' => $c->company->id,
                'denomination' => $c->company->denomination,
            ],
        ];
    }

    /**
     * @OA\Get(path="/contacts/{contact}", tags={"Contacts"}, summary="Détail contact",
     *     security={{"sanctumCookie":{}}},
     *
     *     @OA\Parameter(name="contact", in="path", required=true, @OA\Schema(type="integer")),
     *
     *     @OA\Response(response=200, description="OK"))
     */
    public function show(Contact $contact): JsonResponse
    {
        // Sans ce refus, un compte d'un autre espace lisait la fiche en devinant
        // l'identifiant — et ce sont des entiers consecutifs (F36-005, S0).
        $this->refuserHorsEspace($contact);

        // 🔴 SITE JUMEAU de B12-002 / F36-006, que l'audit ne nomme pas.
        // La LISTE des contacts masque depuis le 2026-08-15, via `present()`
        // (ligne 103). Sa FICHE rendait le modele brut. Comme pour les
        // entreprises, la route ne porte aucune permission au-dela du groupe
        // (routes/api.php:157) : un `viewer` la lit. Le defaut caracteristique
        // de ce depot -- le correctif existe et n'a pas ete porte au site
        // jumeau -- s'appliquait deux fois au meme constat.
        //
        // On masque le MODELE plutot que de rendre `present()` : `show()` sert
        // aussi les colonnes que la projection de liste ne porte pas, et une
        // fiche detaillee amputee serait une refonte d'API deguisee en garde.
        return $this->ok(MasquageCoordonnees::masquerSiRequis($contact));
    }

    /**
     * @OA\Put(path="/contacts/{contact}", tags={"Contacts"}, summary="Update contact (Sprint 5)",
     *     security={{"sanctumCookie":{}}},
     *
     *     @OA\Parameter(name="contact", in="path", required=true, @OA\Schema(type="integer")),
     *
     *     @OA\Response(response=200, description="OK"))
     */
    public function update(Request $r, Contact $contact): JsonResponse
    {
        // Constat B12-001 / F36-005 : la resolution de route rendait
        // l'enregistrement sans aucun filtre d'espace. 404, jamais 403 :
        // « interdit » confirmerait son existence.
        $this->refuserHorsEspace($contact);

        // Deux saisies concurrentes ne s'écrasent pas en silence (`If-Match` ou `updated_at`, G43-005).
        $this->refuserSiVersionPerimee($r, $contact);

        // G1-A : même geste que `PATCH /crm/contacts/{id}` (droits, espace et corbeille revérifiés par le service).
        return app(ContactsGestesController::class)->modifier($r, $contact->id);
    }

    /**
     * @OA\Delete(path="/contacts/{contact}", tags={"Contacts"}, summary="Delete contact (Sprint 5)",
     *     security={{"sanctumCookie":{}}},
     *
     *     @OA\Parameter(name="contact", in="path", required=true, @OA\Schema(type="integer")),
     *
     *     @OA\Response(response=204, description="Retiré (corbeille douce, restaurable)"))
     */
    public function destroy(Request $r, Contact $contact): JsonResponse
    {
        // Constat B12-001 / F36-005 : la resolution de route rendait
        // l'enregistrement sans aucun filtre d'espace. 404, jamais 403 :
        // « interdit » confirmerait son existence.
        $this->refuserHorsEspace($contact);

        // G1-B : corbeille DOUCE (restaurable), jamais d'effacement. Droits et espace revérifiés par le geste.
        $rep = app(ContactsGestesController::class)->retirer($r, $contact->id);

        return $rep->isSuccessful() ? response()->json(null, 204) : $rep;
    }
}
