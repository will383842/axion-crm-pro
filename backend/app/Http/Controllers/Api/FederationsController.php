<?php

namespace App\Http\Controllers\Api;

use App\Crm\Evenements\EvenementAVenir;
use App\Crm\Federations\EtiquettesFederation;
use App\Crm\Gestes\ContactPris;
use App\Crm\Joignabilite\Joignabilite;
use App\Crm\Referentiels\ReferentielSecteurs;
use App\Crm\Taxonomy;
use App\Http\Controllers\Concerns\VerrouOptimiste;
use App\Models\Company;
use App\Support\MasquageCoordonnees;
use App\Support\PageDeListe;
use App\Support\TotalListe;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * FÉDÉRATIONS ET ORGANISATIONS PROFESSIONNELLES — la liste, la fiche, la
 * démarche « partenariat » (chantier 3, 2026-09-29).
 *
 * Lecture de `federations` jointe à `companies` (RLS forcée sur les deux :
 * l'espace est posé par le middleware `workspace`, et chaque requête le filtre
 * AUSSI explicitement). La liste ne rend aucune coordonnée ; la fiche rend
 * celles de l'organisme et de ses contacts, MASQUÉES pour un compte sans
 * `contacts.view_pii` (`MasquageCoordonnees`).
 *
 * Faire avancer le partenariat écrit l'état courant sur `federations` ET une
 * ligne d'historique datée dans `activities` (`subject_type = 'company'`) —
 * même patron que la démarche d'un événement.
 */
class FederationsController extends ApiController
{
    use VerrouOptimiste;

    private const PAR_PAGE_MAX = 100;

    private const ANTENNES_MAX = 500;

    private const CHAMPS_SAISIS = ['partenariat', 'partenariat_relance_at', 'partenariat_note'];

    public function index(Request $request): JsonResponse
    {
        $workspaceId = $this->espace();
        if ($workspaceId === null) {
            return $this->ok(['error' => 'workspace required'], 422);
        }

        $filtres = $request->validate([
            'famille' => ['nullable', Rule::in(array_keys(Taxonomy::FEDERATION_FAMILLES))],
            'niveau' => ['nullable', Rule::in(array_keys(Taxonomy::FEDERATION_NIVEAUX))],
            'secteur' => ['nullable', Rule::in(array_diff(array_keys(ReferentielSecteurs::liste()), [Taxonomy::SECTEUR_NON_CLASSE]))],
            'taille_adherents' => ['nullable', Rule::in(array_keys(Taxonomy::TAILLES))],
            'pertinence' => ['nullable', Rule::in(array_keys(Taxonomy::FEDERATION_PERTINENCES))],
            'contactabilite' => ['nullable', Rule::in(array_keys(Taxonomy::FEDERATION_CONTACTABILITES))],
            'partenariat' => ['nullable', Rule::in(array_keys(Taxonomy::FEDERATION_PARTENARIATS))],
            'region' => ['nullable', Rule::in(array_map(static fn (int|string $c): string => (string) $c, array_keys(Taxonomy::REGIONS)))],
            'departement' => ['nullable', 'string', 'regex:/^(\d{2,3}|2[AB])$/i'],
            'evenement_a_venir' => ['nullable', 'boolean'],
            'tete' => ['nullable', 'integer', 'min:1'],
            'q' => ['nullable', 'string', 'max:120'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:' . self::PAR_PAGE_MAX],
        ]);

        $requete = $this->base($workspaceId);
        $this->filtrer($requete, $filtres);

        // Lot 3 (2026-10-02) — « /federations : 5,4 s ». Le décompte joint
        // 36 241 fédérations à leurs fiches `companies` une par une (1,3 s à
        // chaud, plusieurs secondes à froid) ; la page, elle, en lit 50. Le
        // total est servi depuis le cache de `TotalListe`, comme la liste
        // Entreprises.
        $compte = TotalListe::date($requete, $workspaceId);
        $parPage = (int) ($filtres['per_page'] ?? 50);
        $page = (int) ($filtres['page'] ?? 1);

        // Une fiche de plus que la page : dit s'il y a une suite quand le total n'est pas encore connu.
        $lues = $this->lignesTriees($requete, $workspaceId, ($page - 1) * $parPage, $parPage + 1, array_diff_key($filtres, ['page' => 1, 'per_page' => 1]) === []);
        $meta = PageDeListe::meta($compte, $page, $parPage, $lues->count());
        if ($meta['total'] === null && $compte['total'] !== null) {
            TotalListe::recompterApres($requete, $workspaceId);
        }
        $lignes = $lues->take($parPage);

        $ids = array_values($lignes->pluck('id')->map(fn ($id): int => (int) $id)->all());
        $antennes = $this->compterAntennes($workspaceId, $ids);
        $avenir = $this->avecEvenementAVenir($workspaceId, $ids);
        $emails = $this->etatsEmail($workspaceId, $ids);

        return $this->ok([
            'data' => $lignes->map(fn (\stdClass $l): array => ['etat_email' => $emails[(int) $l->id] ?? null] + $this->resume($l, $antennes[(int) $l->id] ?? 0, isset($avenir[(int) $l->id])))->values(),
            'meta' => ['total' => $meta['total'], 'page' => $page, 'per_page' => $parPage, 'suite' => $meta['suite'], 'calcule_le' => $meta['calcule_le'], 'a_relire' => $meta['a_relire']],
        ]);
    }

    /** Le total de la liste sans filtre, pour le réchauffage : même requête et même clé que `index()`. */
    public static function rechaufferTotal(string $workspaceId): bool
    {
        return TotalListe::rechauffer((new self)->base($workspaceId), $workspaceId);
    }

    public function show(int $federation): JsonResponse
    {
        $workspaceId = $this->espace();
        if ($workspaceId === null) {
            return $this->ok(['error' => 'workspace required'], 422);
        }

        $ligne = $this->ligne($workspaceId, $federation);
        if ($ligne === null) {
            abort(404);
        }

        return $this->ok($this->fiche($workspaceId, $ligne));
    }

    public function updateDemarche(Request $request, int $federation): JsonResponse
    {
        $workspaceId = $this->espace();
        if ($workspaceId === null) {
            return $this->ok(['error' => 'workspace required'], 422);
        }

        $data = $request->validate([
            'partenariat' => ['sometimes', Rule::in(array_keys(Taxonomy::FEDERATION_PARTENARIATS))],
            'partenariat_relance_at' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'partenariat_note' => ['sometimes', 'nullable', 'string', 'max:5000'],
        ]);

        $company = $federation;
        $fiche = DB::transaction(function () use ($workspaceId, $company, $data, $request): ?array {
            $actuelle = DB::table('federations')
                ->where('workspace_id', $workspaceId)
                ->where('company_id', $company)
                ->lockForUpdate()
                ->first();
            if ($actuelle === null) {
                return null;
            }

            // Ligne verrouillée : deux enregistrements simultanés ne passent pas tous les deux.
            $this->refuserSiVersionPerimee($request, $this->etatSaisi((array) $actuelle));

            // La note est RETIRÉE à qui ne voit pas les coordonnées (elle peut
            // en contenir) : ce compte-là reçoit `null`, et son formulaire
            // renverrait `null` — il effacerait une note qu'il n'a jamais lue.
            // Qui ne peut pas la lire ne peut donc pas l'écrire.
            $champs = ['partenariat', 'partenariat_relance_at'];
            if (! MasquageCoordonnees::requis()) {
                $champs[] = 'partenariat_note';
            }
            $changements = [];
            foreach ($champs as $champ) {
                if (array_key_exists($champ, $data)) {
                    $changements[$champ] = $data[$champ];
                }
            }

            if ($changements !== []) {
                DB::table('federations')
                    ->where('workspace_id', $workspaceId)
                    ->where('company_id', $company)
                    ->update($changements + ['updated_at' => now()]);

                // Une ligne d'historique par ÉTAPE franchie (pas pour la note
                // ni la date de relance, qui ne sont pas des étapes).
                $apres = $changements['partenariat'] ?? null;
                if ($apres !== null && $apres !== $actuelle->partenariat && $apres !== 'aucun') {
                    $kind = 'partenariat_' . $apres;
                    $nom = DB::table('companies')->where('workspace_id', $workspaceId)->where('id', $company)
                        ->whereNull('deleted_at')->value('denomination');
                    DB::table('activities')->insert([
                        'workspace_id' => $workspaceId,
                        'user_id' => optional($request->user())->id,
                        'type' => $kind,
                        'kind' => $kind,
                        'occurred_at' => now(),
                        'external_ref' => 'console:federation:' . $company . ':' . $kind . ':' . now()->format('Y-m-d\TH:i:s.u'),
                        'subject_type' => 'company',
                        'subject_id' => $company,
                        'title' => is_string($nom) ? $nom : null,
                        'payload' => json_encode(['avant' => $actuelle->partenariat, 'apres' => $apres], JSON_THROW_ON_ERROR),
                        'created_at' => now(),
                    ]);
                }
            }

            $ligne = $this->ligne($workspaceId, $company);

            return $ligne === null ? null : $this->fiche($workspaceId, $ligne);
        });

        if ($fiche === null) {
            abort(404);
        }

        return $this->ok($fiche);
    }

    // ── Construction ────────────────────────────────────────────────────────

    /**
     * Les lignes dans l'ordre d'affichage : pertinence, niveau, nom, identifiant.
     *
     * Le nom vit sur `companies` : trier TOUTES les fédérations obligeait à lire leurs dizaines de milliers de fiches une
     * par une, pour en montrer 50. Or les deux premiers critères sont sur `federations` seule : sans filtre, on ne joint
     * que les premiers groupes, assez pour remplir la page. S'il en manque (fiches à la corbeille), on relit tout.
     *
     * @return Collection<int, \stdClass>
     */
    private function lignesTriees(Builder $requete, string $workspaceId, int $debut, int $nombre, bool $sansFiltre): Collection
    {
        $rang = "(CASE f.pertinence WHEN 'haute' THEN 0 WHEN 'moyenne' THEN 1 ELSE 2 END) * 4
            + (CASE f.niveau WHEN 'national' THEN 0 WHEN 'regional' THEN 1 WHEN 'departemental' THEN 2 ELSE 3 END)";
        $lire = static fn (?int $dernierRang): Collection => (clone $requete)
            ->when($dernierRang !== null, static fn (Builder $q): Builder => $q->whereRaw("({$rang}) <= ?", [$dernierRang]))
            // Les plus utiles d'abord : pertinence, puis niveau (national avant local), puis le nom.
            ->orderByRaw($rang)
            ->orderBy('c.denomination')
            ->orderBy('c.id')
            ->offset($debut)
            ->limit($nombre)
            ->get([
                'c.id', 'c.denomination', 'c.city', 'c.department_code', 'c.region_code', 'c.entity_nature',
                'f.sigle', 'f.famille', 'f.niveau', 'f.secteurs', 'f.tailles_adherents', 'f.pertinence',
                'f.contactabilite', 'f.certitude', 'f.partenariat', 'f.partenariat_relance_at',
                'f.parent_company_id', 't.denomination AS tete_denomination',
            ]);

        if ($sansFiltre) {
            // Le groupe de la dernière ligne voulue, lu sans rien compter ni toucher aux fiches.
            $dernier = DB::table('federations as f')->where('f.workspace_id', $workspaceId)
                ->selectRaw("({$rang}) AS rang")->orderByRaw($rang)->offset($debut + $nombre - 1)->limit(1)->value('rang');
            if (is_numeric($dernier)) {
                $lignes = $lire((int) $dernier);
                if ($lignes->count() === $nombre) {
                    return $lignes;
                }
            }
        }

        return $lire(null);
    }

    private function base(string $workspaceId): Builder
    {
        return DB::table('federations as f')
            ->join('companies as c', 'c.id', '=', 'f.company_id')
            ->leftJoin('companies as t', function ($j) use ($workspaceId): void {
                $j->on('t.id', '=', 'f.parent_company_id')
                    ->where('t.workspace_id', '=', $workspaceId)
                    ->whereNull('t.deleted_at');
            })
            ->where('f.workspace_id', $workspaceId)
            ->where('c.workspace_id', $workspaceId)
            ->whereNull('c.deleted_at');
    }

    private function ligne(string $workspaceId, int $companyId): ?\stdClass
    {
        $ligne = $this->base($workspaceId)
            ->where('c.id', $companyId)
            ->first([
                'c.id', 'c.siren', 'c.foreign_id', 'c.denomination', 'c.entity_nature', 'c.naf', 'c.legal_form',
                'c.effectif_range', 'c.address', 'c.postcode', 'c.city', 'c.department_code', 'c.region_code',
                'c.sector_main', 'c.website', 'c.linkedin_url', 'c.phone', 'c.email_generic', 'c.signals',
                'f.sigle', 'f.nom_developpe', 'f.date_creation', 'f.nb_etablissements',
                'f.famille', 'f.niveau', 'f.secteurs', 'f.tailles_adherents', 'f.pertinence',
                'f.contactabilite', 'f.certitude', 'f.origine_classement',
                'f.partenariat', 'f.partenariat_relance_at', 'f.partenariat_note',
                'f.parent_company_id', 't.denomination AS tete_denomination',
            ]);

        return $ligne instanceof \stdClass ? $ligne : null;
    }

    /** @param  array<string, mixed>  $filtres */
    private function filtrer(Builder $requete, array $filtres): void
    {
        foreach (['famille', 'niveau', 'pertinence', 'contactabilite', 'partenariat'] as $champ) {
            if (($filtres[$champ] ?? null) !== null && $filtres[$champ] !== '') {
                $requete->where('f.' . $champ, $filtres[$champ]);
            }
        }
        // `= ANY(tableau)` : le secteur est l'un des secteurs REPRÉSENTÉS.
        if (($filtres['secteur'] ?? null) !== null && $filtres['secteur'] !== '') {
            $requete->whereRaw('? = ANY(f.secteurs)', [$filtres['secteur']]);
        }
        if (($filtres['taille_adherents'] ?? null) !== null && $filtres['taille_adherents'] !== '') {
            $requete->whereRaw('? = ANY(f.tailles_adherents)', [$filtres['taille_adherents']]);
        }
        if (($filtres['region'] ?? null) !== null && $filtres['region'] !== '') {
            $requete->where('c.region_code', $filtres['region']);
        }
        if (($filtres['departement'] ?? null) !== null && $filtres['departement'] !== '') {
            $requete->where('c.department_code', strtoupper((string) $filtres['departement']));
        }
        if (($filtres['tete'] ?? null) !== null) {
            $requete->where('f.parent_company_id', (int) $filtres['tete']);
        }
        if (array_key_exists('evenement_a_venir', $filtres) && $filtres['evenement_a_venir'] !== null) {
            $clause = function (Builder $q): void {
                $q->selectRaw('1')
                    ->from('event_organizers as eo')
                    ->join('events as e', 'e.id', '=', 'eo.event_id')
                    ->whereColumn('eo.company_id', 'c.id')
                    ->whereColumn('e.workspace_id', 'c.workspace_id')
                    ->whereRaw(EvenementAVenir::conditionSql('e'));
            };
            if ((bool) $filtres['evenement_a_venir']) {
                $requete->whereExists($clause);
            } else {
                $requete->whereNotExists($clause);
            }
        }

        $q = trim((string) ($filtres['q'] ?? ''));
        if ($q !== '') {
            $motif = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
            $requete->where(function (Builder $w) use ($motif): void {
                $w->where('c.denomination', 'ILIKE', $motif)
                    ->orWhere('f.sigle', 'ILIKE', $motif)
                    ->orWhere('f.nom_developpe', 'ILIKE', $motif)
                    ->orWhere('c.city', 'ILIKE', $motif);
            });
        }
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, int>
     */
    private function compterAntennes(string $workspaceId, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return DB::table('federations')
            ->where('workspace_id', $workspaceId)
            ->whereIn('parent_company_id', $ids)
            ->groupBy('parent_company_id')
            ->selectRaw('parent_company_id, count(*) AS n')
            ->get()
            ->mapWithKeys(fn (\stdClass $r): array => [(int) $r->parent_company_id => (int) $r->n])
            ->all();
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, bool>
     */
    private function avecEvenementAVenir(string $workspaceId, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return DB::table('event_organizers as eo')
            ->join('events as e', 'e.id', '=', 'eo.event_id')
            ->where('eo.workspace_id', $workspaceId)
            ->where('e.workspace_id', $workspaceId)
            ->whereIn('eo.company_id', $ids)
            ->whereRaw(EvenementAVenir::conditionSql('e'))
            ->distinct()
            ->pluck('eo.company_id')
            ->mapWithKeys(fn ($id): array => [(int) $id => true])
            ->all();
    }

    /**
     * « E-mail vérifié » vient de l'import : les oppositions arrivées depuis sont relues, pour la page entière.
     *
     * @param  list<int>  $ids
     * @return array<int, 'ouvert'|'oppose'|'inconnu'>
     */
    private function etatsEmail(string $workspaceId, array $ids): array
    {
        return Joignabilite::etatsEmail($workspaceId, Company::query()->where('workspace_id', $workspaceId)->whereIn('id', $ids)->with('contacts')->get(['id', 'siren', 'email_generic']));
    }

    /** @return array<string, mixed> */
    private function resume(\stdClass $l, int $antennes, bool $evenementAVenir): array
    {
        return [
            'id' => (int) $l->id,
            'denomination' => $l->denomination,
            'sigle' => $l->sigle,
            'entity_nature' => $l->entity_nature,
            'city' => $l->city,
            'department_code' => $l->department_code,
            'region_code' => $l->region_code,
            'famille' => $l->famille,
            'niveau' => $l->niveau,
            'secteurs' => EtiquettesFederation::tableau($l->secteurs),
            'tailles_adherents' => EtiquettesFederation::tableau($l->tailles_adherents),
            'pertinence' => $l->pertinence,
            'contactabilite' => $l->contactabilite,
            'certitude' => $l->certitude,
            'partenariat' => $l->partenariat,
            'partenariat_relance_at' => $l->partenariat_relance_at,
            'tete' => $l->parent_company_id !== null && $l->tete_denomination !== null
                ? ['id' => (int) $l->parent_company_id, 'denomination' => $l->tete_denomination]
                : null,
            'nb_antennes' => $antennes,
            'evenement_a_venir' => $evenementAVenir,
        ];
    }

    /** @return array<string, mixed> */
    private function fiche(string $workspaceId, \stdClass $l): array
    {
        $companyId = (int) $l->id;

        // L'arborescence : les têtes successives jusqu'à la racine (la garde
        // anti-cycle de la base garantit que la remontée se termine).
        $ascendants = [];
        $courant = $l->parent_company_id !== null ? (int) $l->parent_company_id : null;
        while ($courant !== null && count($ascendants) < 64) {
            $parent = DB::table('companies as c')
                ->leftJoin('federations as f', 'f.company_id', '=', 'c.id')
                ->where('c.workspace_id', $workspaceId)
                ->where('c.id', $courant)
                ->whereNull('c.deleted_at')
                ->first(['c.id', 'c.denomination', 'f.niveau', 'f.parent_company_id']);
            if ($parent === null) {
                break;
            }
            $ascendants[] = ['id' => (int) $parent->id, 'denomination' => $parent->denomination, 'niveau' => $parent->niveau];
            $courant = $parent->parent_company_id !== null ? (int) $parent->parent_company_id : null;
        }

        $antennesRequete = DB::table('federations as f')
            ->join('companies as c', 'c.id', '=', 'f.company_id')
            ->where('f.workspace_id', $workspaceId)
            ->where('c.workspace_id', $workspaceId)
            ->whereNull('c.deleted_at')
            ->where('f.parent_company_id', $companyId);
        $nbAntennes = (clone $antennesRequete)->count();
        $antennes = $antennesRequete
            ->orderByRaw("CASE f.niveau WHEN 'national' THEN 0 WHEN 'regional' THEN 1 WHEN 'departemental' THEN 2 ELSE 3 END")
            ->orderBy('c.denomination')
            ->limit(self::ANTENNES_MAX)
            ->get(['c.id', 'c.denomination', 'c.city', 'c.department_code', 'f.niveau'])
            ->map(fn (\stdClass $a): array => [
                'id' => (int) $a->id,
                'denomination' => $a->denomination,
                'city' => $a->city,
                'department_code' => $a->department_code,
                'niveau' => $a->niveau,
            ])
            ->values()
            ->all();

        $contacts = DB::table('contacts')
            ->where('workspace_id', $workspaceId)
            ->where('company_id', $companyId)
            ->whereNull('deleted_at')
            ->orderBy('last_name')
            ->limit(200)
            ->get(['id', 'first_name', 'last_name', 'role', 'email', 'phone', 'linkedin_url', 'first_info_at'])
            ->map(fn (\stdClass $c): array => [
                'id' => (int) $c->id,
                'first_name' => $c->first_name,
                'last_name' => $c->last_name,
                'role' => $c->role,
                'email' => $c->email,
                'phone' => $c->phone,
                'linkedin_url' => $c->linkedin_url,
                // Art. 14 : a-t-il reçu la mention d'information ?
                'informe' => $c->first_info_at !== null,
            ])
            ->values()
            ->all();

        $evenements = DB::table('events')
            ->join('event_organizers', 'event_organizers.event_id', '=', 'events.id')
            ->where('event_organizers.company_id', $companyId)
            ->where('events.workspace_id', $workspaceId)
            ->orderByRaw('events.date_debut IS NULL, events.date_debut ASC, events.id ASC')
            ->limit(200)
            ->get(['events.id', 'events.nom', 'events.type', 'events.date_debut', 'events.date_fin',
                'events.recurrence', 'events.ville', 'events.participation', 'events.intervention'])
            ->map(fn (\stdClass $e): array => [
                'id' => (int) $e->id,
                'nom' => $e->nom,
                'type' => $e->type,
                'date_debut' => $e->date_debut,
                'date_fin' => $e->date_fin,
                'recurrence' => $e->recurrence,
                'ville' => $e->ville,
                'participation' => $e->participation,
                'intervention' => $e->intervention,
            ])
            ->values()
            ->all();

        $historique = DB::table('activities')
            ->where('workspace_id', $workspaceId)
            ->where('subject_type', 'company')
            ->where('subject_id', $companyId)
            ->where(fn (Builder $q) => $q->where('kind', 'like', 'partenariat\_%')->orWhere('kind', 'contact_pris'))
            ->orderByDesc('occurred_at')
            ->limit(100)
            ->get(['id', 'kind', 'occurred_at', DB::raw(ContactPris::SQL_ANNULE_LE)])
            ->map(fn (\stdClass $a): array => ['id' => (int) $a->id, 'kind' => $a->kind, 'occurred_at' => $a->occurred_at, 'annule_le' => $a->annule_le])
            ->values()
            ->all();

        $signals = json_decode(is_string($l->signals) ? $l->signals : '{}', true);
        $signals = is_array($signals) ? $signals : [];
        $canaux = is_array($signals['contact_channels'] ?? null) ? $signals['contact_channels'] : [];
        $details = is_array($canaux['details'] ?? null) ? $canaux['details'] : [];
        // Les canaux en LISTE D'OBJETS sous les clés `email` et `phone` : c'est
        // ce qui les fait passer par le masquage (qui masque par nom de clé).
        $canauxEmails = [];
        foreach (is_array($canaux['emails'] ?? null) ? $canaux['emails'] : [] as $e) {
            if (! is_string($e)) {
                continue;
            }
            $d = $details[mb_strtolower(trim($e))] ?? [];
            $canauxEmails[] = [
                'email' => $e,
                'type' => is_array($d) ? ($d['type'] ?? null) : null,
                'domaine_verifie' => is_array($d) ? ($d['domaine_verifie'] ?? null) : null,
                'verifie_le' => is_array($d) ? ($d['verifie_le'] ?? null) : null,
            ];
        }
        $canauxTelephones = array_map(
            static fn (mixed $t): array => ['phone' => (string) $t],
            is_array($canaux['phones'] ?? null) ? array_values($canaux['phones']) : [],
        );
        $verification = is_array($signals['email_generic_verification'] ?? null) ? $signals['email_generic_verification'] : null;

        $fiche = array_merge($this->resume($l, $nbAntennes, false), [
            'etat_email' => $this->etatsEmail($workspaceId, [$companyId])[$companyId] ?? null,
            // t3 bis : à renvoyer en `If-Match` avec une modification ; lue avec les valeurs.
            'version' => $this->jetonDeVersion($this->etatSaisi((array) $l)),
            'siren' => $l->siren,
            // Organisme SANS SIREN (section, conseil départemental d'ordre) :
            // son identifiant stable, clé de rattachement de l'import.
            'identifiant' => $l->siren === null ? $l->foreign_id : null,
            'naf' => $l->naf,
            'legal_form' => $l->legal_form,
            'effectif_range' => $l->effectif_range,
            'address' => $l->address,
            'postcode' => $l->postcode,
            'sector_main' => $l->sector_main,
            'website' => $l->website,
            'linkedin_url' => $l->linkedin_url,
            'phone' => $l->phone,
            'email_generic' => $l->email_generic,
            'contact_form_url' => is_string($signals['contact_form_url'] ?? null) ? $signals['contact_form_url'] : null,
            'email_generic_verification' => $verification,
            'canaux' => [
                'emails' => $canauxEmails,
                'telephones' => $canauxTelephones,
                'sites' => array_values(array_filter(is_array($canaux['sites'] ?? null) ? $canaux['sites'] : [], 'is_string')),
                'linkedin' => array_values(array_filter(is_array($canaux['linkedin'] ?? null) ? $canaux['linkedin'] : [], 'is_string')),
            ],
            'nom_developpe' => $l->nom_developpe,
            'date_creation' => $l->date_creation,
            'nb_etablissements' => $l->nb_etablissements !== null ? (int) $l->nb_etablissements : null,
            'origine_classement' => $l->origine_classement,
            // Texte libre de Will : il peut contenir un nom ou un numéro malgré
            // la consigne. Retiré, comme une coordonnée, pour qui n'a pas le
            // droit de voir les coordonnées.
            'partenariat_note' => MasquageCoordonnees::requis() ? null : $l->partenariat_note,
            'partenariat_note_masquee' => MasquageCoordonnees::requis(),
            'partenariat_note_presente' => trim((string) $l->partenariat_note) !== '',
            'ascendants' => $ascendants,
            'antennes' => $antennes,
            'contacts' => $contacts,
            'evenements' => $evenements,
            'evenement_a_venir' => $this->avecEvenementAVenir($workspaceId, [$companyId]) !== [],
            'historique' => $historique,
        ]);

        /** @var array<string, mixed> $masquee */
        $masquee = MasquageCoordonnees::masquerTableauSiRequis($fiche);

        // Relecture sécurité R5 : au-delà des e-mails et téléphones, un compte
        // en lecture seule ne reçoit pas l'adresse postale de la fiche (souvent
        // le domicile du président d'une petite association). Le LinkedIn des
        // personnes est déjà masqué ci-dessus, comme partout.
        if (MasquageCoordonnees::requis()) {
            $masquee['address'] = null;
            $masquee['postcode'] = null;
            $masquee['canaux'] = self::masquerCanaux(is_array($masquee['canaux'] ?? null) ? $masquee['canaux'] : []);
        }

        return $masquee;
    }

    /**
     * Les canaux d'une fiche, pour un compte en lecture seule — masqués par
     * TYPE de donnée, pas par nom de clé (relecture S2) : toute adresse
     * (nominative ou générique) et tout téléphone sont masqués. Le lien d'une
     * PERSONNE, déjà masqué par la règle commune, est retiré ; les sites et
     * les pages d'organisation restent.
     *
     * @param  array<mixed>  $canaux
     * @return array<string, list<mixed>>
     */
    private static function masquerCanaux(array $canaux): array
    {
        $emails = [];
        foreach (is_array($canaux['emails'] ?? null) ? $canaux['emails'] : [] as $e) {
            if (is_array($e)) {
                $e['email'] = MasquageCoordonnees::email(is_string($e['email'] ?? null) ? $e['email'] : null);
                $emails[] = $e;
            }
        }
        $telephones = [];
        foreach (is_array($canaux['telephones'] ?? null) ? $canaux['telephones'] : [] as $t) {
            if (is_array($t)) {
                $telephones[] = ['phone' => MasquageCoordonnees::telephone(is_string($t['phone'] ?? null) ? $t['phone'] : null)];
            }
        }
        $liens = static fn (string $canal): array => array_values(array_filter(
            is_array($canaux[$canal] ?? null) ? $canaux[$canal] : [],
            static fn (mixed $u): bool => is_string($u) && ! str_contains($u, MasquageCoordonnees::PROFIL_MASQUE),
        ));

        return [
            'emails' => $emails,
            'telephones' => $telephones,
            'sites' => $liens('sites'),
            'linkedin' => $liens('linkedin'),
        ];
    }

    /**
     * t3 bis — les seuls champs que l'écran enregistre portent la version : une écriture sur le reste de la ligne ne refuse personne.
     *
     * @param  array<string, mixed>  $ligne
     */
    private function etatSaisi(array $ligne): Model
    {
        return (new class extends Model {})->setRawAttributes(array_intersect_key($ligne, array_flip(self::CHAMPS_SAISIS)));
    }

    private function espace(): ?string
    {
        $id = app()->bound('workspace.id') ? app('workspace.id') : null;

        return is_string($id) && $id !== '' ? $id : null;
    }
}
