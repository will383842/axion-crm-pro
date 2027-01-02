<?php

namespace App\Http\Controllers\Api\Crm;

use App\Crm\Ingest\AnnulerLotEnrichissement;
use App\Crm\Ingest\AppliquerEnrichissement;
use App\Crm\Ingest\EnrichissementRefuse;
use App\Crm\Ingest\EtatDuTransmetteur;
use App\Crm\Ingest\NomApporteur;
use App\Crm\Ingest\RefuserEnrichissement;
use App\Crm\Ingest\ReseauEnrichissementIngest;
use App\Crm\Ingest\SituationEnrichissement;
use App\Crm\ProvenanceTiers\ProvenanceTiers;
use App\Support\PanneSansCoordonnee;
use App\Support\WorkspaceContext;
use Closure;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * MC-06 — « À valider » : les contacts transmis par les apporteurs, décidés par un humain. Rôle OWNER sur chaque route (403 sinon, avant toute
 * lecture) ; les POST exigent en plus `companies.update`. ÉTEINT : 503 partout tant que la réception est fermée.
 *
 * Listes de paramètres FERMÉES : tout filtre ou tri par apporteur, comme tout paramètre inconnu, est un 422 (garde MC-09).
 * Refus : 404 hors de l'espace ; 409 `situation_changee`, `opposee`, `doublon_certain`, `fiche_a_la_corbeille`,
 * `entreprise_opposee`, `lot_deja_annule` ; 410 `lot_trop_ancien` ; 422 le reste.
 */
class ReseauAValiderController extends ConsoleController
{
    private const PAGE = ['page' => ['nullable', 'integer', 'min:1'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:200']];

    /** Une adresse ou un numéro corrigé : les mêmes règles pour demander s'il sera écrit et pour l'écrire. */
    private const COORDONNEES = ['valeurs_modifiees.personne.email' => ['nullable', 'email', 'max:254'], 'valeurs_modifiees.personne.telephone' => ['nullable', 'string', 'max:30']];

    /** Motif interne => [code HTTP, erreur rendue]. Les autres : 422, sous leur propre nom. */
    private const REFUS = [
        EnrichissementRefuse::FERME => [503, 'canal_ferme'],
        EnrichissementRefuse::INTROUVABLE => [404, 'introuvable'],
        EnrichissementRefuse::DEJA_DECIDEE => [409, 'situation_changee'],
        EnrichissementRefuse::SITUATION_CHANGEE => [409, 'situation_changee'],
        EnrichissementRefuse::FICHE_A_LA_CORBEILLE => [409, 'fiche_a_la_corbeille'],
        EnrichissementRefuse::OPPOSEE => [409, 'opposee'],
        EnrichissementRefuse::CREATION_INTERDITE => [409, 'doublon_certain'],
        EnrichissementRefuse::CONFLIT_IDENTIFIANT => [409, 'doublon_certain'],
        EnrichissementRefuse::EFFACEMENT_DANS_LE_CARNET => [409, 'effacement_dans_le_carnet'],
        EnrichissementRefuse::LOT_DEJA_ANNULE => [409, 'lot_deja_annule'],
        EnrichissementRefuse::LOT_TROP_ANCIEN => [410, 'lot_trop_ancien'],
    ];

    private const MESSAGES = [
        'canal_ferme' => 'La réception des contacts transmis par les apporteurs est fermée.',
        'introuvable' => 'Introuvable dans cet espace.',
        'situation_changee' => 'La situation a changé depuis l\'affichage : rechargez avant de décider.',
        'opposee' => 'Cette personne ou cette entreprise s\'est opposée : la transmission est écartée, rien n\'a été écrit.',
        'doublon_certain' => 'Une fiche existe déjà : même identifiant, même adresse, même nom dans cette entreprise, ou personne déjà transmise par le même carnet. Mettez-la à jour si elle est proposée, sinon refusez la transmission. Rien n\'a été écrit.',
        'doublon_certain_mise_a_jour' => 'Une autre fiche existe déjà : même identifiant, même adresse, même nom dans cette entreprise, ou personne déjà transmise par le même carnet ; ou la fiche choisie porte un autre identifiant ou une autre adresse. Choisissez l\'autre fiche si elle est proposée, retirez l\'adresse en conflit, sinon refusez la transmission. Rien n\'a été écrit.',
        'fiche_a_la_corbeille' => 'Une fiche proche est à la corbeille : restaurez-la, ou refusez la transmission. Rien n\'a été écrit.',
        'entreprise_opposee' => 'Une entreprise proche refuse toute prospection : rien n\'a été écrit.',
        'effacement_dans_le_carnet' => 'Une personne de ce carnet a demandé l\'effacement de ses données. Vérifiez que celle-ci est une autre personne, puis confirmez-le ; sinon refusez la transmission. Rien n\'a été écrit.',
        'lot_deja_annule' => 'Ce lot est déjà annulé.',
        'lot_trop_ancien' => 'Ce lot a plus de 90 jours : il ne s\'annule plus.',
        'arbitrage_requis' => 'Plusieurs fiches possibles : choisissez la cible.',
        'cible_inconnue' => 'La cible choisie n\'est pas une fiche candidate.',
        'aucune_candidate' => 'Aucune fiche à mettre à jour pour cette transmission : rien n\'a été écrit.',
        'hors_perimetre' => 'Cette transmission ne peut être que refusée.',
        'siren_requis' => 'Une entreprise ne se crée pas sans SIREN ni SIRET : rattachez la personne à une fiche existante, ou refusez la transmission. Rien n\'a été écrit.',
        'personne_absente' => 'Aucune personne n\'a été transmise.',
        'champ_sans_conflit' => 'Un champ accepté n\'est pas en conflit.',
        'lot_invalide' => 'Ce lot ne peut plus recevoir de validation.',
        'parametre_inconnu' => 'Paramètre inconnu ou interdit.',
    ];

    public function __construct(private readonly SituationEnrichissement $situation) {}

    /**
     * Toutes les routes : une panne ne met ni nom ni coordonnée au journal technique.
     *
     * @param  string  $method
     * @param  array<array-key, mixed>  $parameters
     */
    public function callAction($method, $parameters): mixed
    {
        try {
            return parent::callAction($method, $parameters);
        } catch (Throwable $e) {
            return PanneSansCoordonnee::repondre($e, 'reseau.a-valider en erreur');
        }
    }

    public function index(Request $request): JsonResponse
    {
        $espace = $this->ouvrir($request);
        $v = $this->fermer($request, self::PAGE + [
            'statut' => ['nullable', 'in:' . implode(',', SituationEnrichissement::STATUTS)],
            'type' => ['nullable', 'in:' . implode(',', SituationEnrichissement::TYPES)],
            'q' => ['nullable', 'string', 'max:64'],
            'vue' => ['nullable', 'in:fiches'],
        ]);
        $page = max(1, (int) ($v['page'] ?? 1));

        return WorkspaceContext::run($espace, function () use ($espace, $v, $page, $request): JsonResponse {
            $file = $this->situation->file(
                $espace,
                isset($v['statut']) ? [(string) $v['statut']] : SituationEnrichissement::EN_ATTENTE,
                isset($v['type']) ? (string) $v['type'] : null,
                $page,
                $this->perPage($request),
                trim((string) ($v['q'] ?? '')),
            );

            // `par_statut` compte ce qui est enregistré : la comparaison refaite pour la page n'écrit rien.
            return $this->rendrePage($file, $page, $this->perPage($request), isset($v['vue']) ? ['par_statut' => $this->situation->parStatut($espace)] : []);
        });
    }

    public function journal(Request $request): JsonResponse
    {
        $espace = $this->ouvrir($request);
        $page = max(1, (int) ($this->fermer($request, self::PAGE)['page'] ?? 1));

        return $this->rendrePage(WorkspaceContext::run($espace, fn (): array => $this->situation->journal($espace, $page, $this->perPage($request))), $page, $this->perPage($request));
    }

    public function show(Request $request, int $id, NomApporteur $nom, EtatDuTransmetteur $etat): JsonResponse
    {
        $espace = $this->ouvrir($request);
        $this->fermer($request, []);
        $detail = WorkspaceContext::run($espace, fn (): ?array => $this->situation->detail($espace, $id));
        if ($detail === null) {
            return $this->refus('introuvable', 404);
        }

        return $this->ok(['data' => $detail + ['transmis_par' => $nom->pour($this->currentUser($request)), 'apporteur' => $etat->pour($this->currentUser($request), $espace, $id)]]);
    }

    public function valider(Request $request, int $id, AppliquerEnrichissement $appliquer): JsonResponse
    {
        $espace = $this->ouvrir($request);
        $creer = $request->input('action') === 'creer';
        $rattacher = $request->input('action') === 'rattacher';
        $acceptables = array_filter(SituationEnrichissement::ACCEPTABLES, static fn (string $c): bool => ! $creer && ! ($rattacher && str_starts_with($c, 'entreprise.')));
        $v = $this->fermer($request, [
            'action' => ['required', 'in:creer,mettre_a_jour,rattacher'],
            'empreinte' => ['required', 'string', 'size:64'],
            'cible_entreprise_id' => [$creer ? 'prohibited' : ($rattacher ? 'required' : 'nullable'), 'integer', 'min:1'],
            'cible_contact_id' => [$creer ? 'prohibited' : 'nullable', 'integer', 'min:1'],
            'champs_conflit_acceptes' => ['nullable', 'array', 'list'],
            'champs_conflit_acceptes.*' => ['string', 'distinct', 'in:' . implode(',', $acceptables)],
            // Ni SIREN ni SIRET : ils ont servi à retrouver les candidates. `null` : cette valeur n'est pas reprise.
            'valeurs_modifiees' => ['nullable', 'array:entreprise,personne'],
            'valeurs_modifiees.entreprise' => ['sometimes', 'array:denomination,code_postal,ville,site_web'],
            'valeurs_modifiees.entreprise.denomination' => ['sometimes', 'required', 'string', 'max:200'],
            'valeurs_modifiees.entreprise.code_postal' => ['nullable', 'string', 'max:10'],
            'valeurs_modifiees.entreprise.ville' => ['nullable', 'string', 'max:100'],
            'valeurs_modifiees.entreprise.site_web' => ['nullable', 'string', 'max:300', 'regex:#^https?://#i'],
            'valeurs_modifiees.personne' => ['sometimes', 'array:prenom,nom,fonction,email,telephone'],
            'valeurs_modifiees.personne.prenom' => ['nullable', 'string', 'max:100'],
            'valeurs_modifiees.personne.nom' => ['sometimes', 'required', 'string', 'max:100'],
            'valeurs_modifiees.personne.fonction' => ['nullable', 'string', 'max:100'],
            'confirme_autre_personne' => ['sometimes', 'boolean'],
            'lot_id' => ['nullable', 'uuid'],
        ] + self::COORDONNEES);

        $choix = ['empreinte' => (string) $v['empreinte'], 'lot' => isset($v['lot_id']) ? strtolower((string) $v['lot_id']) : null, 'creer_nouvelle' => $creer || ($rattacher && ! isset($v['cible_contact_id'])),
            'confirme_autre_personne' => (bool) ($v['confirme_autre_personne'] ?? false), 'sans_completer' => $rattacher, 'mettre_a_jour' => ! $creer && ! $rattacher, 'valeurs' => $v['valeurs_modifiees'] ?? [], 'conflits_acceptes' => self::parColonne($v['champs_conflit_acceptes'] ?? [])];
        foreach (['cible_entreprise_id' => 'entreprise_id', 'cible_contact_id' => 'contact_id'] as $cle => $cible) {
            if (isset($v[$cle])) {
                $choix[$cible] = (int) $v[$cle];
            }
        }

        return $this->decider(fn (): array => ['id' => $id, 'statut' => 'validee', 'lot_id' => $appliquer->appliquer($espace, $id, (string) $this->currentUser($request)->id, $choix)], enMiseAJour: ! $creer && (! $rattacher || isset($v['cible_contact_id'])));
    }

    /**
     * MC-07 — l'adresse ou le numéro, reçu ou corrigé, sera-t-il écrit ? À demander avant de créer. POST et non GET : une coordonnée ne passe jamais dans
     * une adresse. N'écrit rien, et ne dit ni qui ni pourquoi.
     */
    public function coordonnees(Request $request, int $id): JsonResponse
    {
        $espace = $this->ouvrir($request);
        $v = $this->fermer($request, [
            'cible_entreprise_id' => ['nullable', 'integer', 'min:1'],
            'valeurs_modifiees' => ['nullable', 'array:personne'],
            'valeurs_modifiees.personne' => ['sometimes', 'array:email,telephone'],
        ] + self::COORDONNEES);

        return $this->decider(fn (): array => ['data' => ['fermees' => WorkspaceContext::run($espace, fn (): array => $this->situation->coordonneesFermees(
            $espace,
            $id,
            $v['valeurs_modifiees']['personne'] ?? [],
            isset($v['cible_entreprise_id']) ? (int) $v['cible_entreprise_id'] : null,
        ))]]);
    }

    public function refuser(Request $request, int $id, RefuserEnrichissement $refuser): JsonResponse
    {
        $espace = $this->ouvrir($request);
        $this->fermer($request, []);

        return $this->decider(function () use ($espace, $id, $refuser, $request): array {
            $refuser->refuser($espace, $id, (string) $this->currentUser($request)->id);

            return ['id' => $id, 'statut' => 'refusee'];
        });
    }

    /** `apercu` est obligatoire : un aperçu oublié n'annule jamais rien. */
    public function annuler(Request $request, string $lot, AnnulerLotEnrichissement $annuler): JsonResponse
    {
        $espace = $this->ouvrir($request);
        $apercu = (bool) $this->fermer($request, ['apercu' => ['required', 'boolean']])['apercu'];

        return $this->decider(function () use ($espace, $lot, $annuler, $apercu, $request): array {
            $r = $annuler->annuler($espace, strtolower($lot), $this->currentUser($request), $apercu);
            foreach ($r['remises'] as $i => $x) {
                foreach (['valeur_actuelle', 'valeur_remise'] as $cle) {
                    $r['remises'][$i][$cle] = SituationEnrichissement::masquerColonne($x['champ'], $x[$cle]);
                }
            }
            $par = static fn (string $entite): array => array_column(array_filter([...$r['remises'], ...$r['laissees'], ...$r['corbeille']], static fn (array $x): bool => $x['entite'] === $entite), 'entite_id');
            $noms = WorkspaceContext::run($espace, fn (): array => SituationEnrichissement::noms($espace, $par('entreprise'), $par('personne')));
            foreach (['remises', 'laissees', 'corbeille'] as $liste) {
                $r[$liste] = array_map(static fn (array $x): array => $x + ['nom' => $noms[$x['entite']][$x['entite_id']] ?? null], $r[$liste]);
            }

            return $r;
        });
    }

    // ── Les portes, dans l'ordre : rôle, espace, interrupteur, paramètres ───

    private function ouvrir(Request $request): string
    {
        if (! ProvenanceTiers::lisiblePar($this->currentUser($request))) {
            abort(403, 'Réservé au rôle owner.');
        }
        $espace = $this->businessWorkspace($request);
        if (! ReseauEnrichissementIngest::ouverte()) {
            throw new HttpResponseException($this->refus('canal_ferme', 503));
        }

        return $espace;
    }

    /**
     * @param  array<string, list<string>>  $regles
     * @return array<string, mixed>
     */
    private function fermer(Request $request, array $regles): array
    {
        if (array_diff(array_keys($request->all()), array_keys($regles)) !== []) {
            throw new HttpResponseException($this->refus('parametre_inconnu', 422));
        }

        return $request->validate($regles);
    }

    /**
     * @param  Closure(): array<string, mixed>  $geste
     * @param  bool  $enMiseAJour  une fiche est déjà choisie : lui conseiller « mettez-la à jour » n'aiderait pas
     */
    private function decider(Closure $geste, bool $enMiseAJour = false): JsonResponse
    {
        try {
            $fait = $geste();
            ATraiterController::oublier((string) $this->espaceCourantOuNull()); // la pastille du menu suit l'écran

            return $this->ok($fait);
        } catch (EnrichissementRefuse $e) {
            [$code, $erreur] = $e->precision === null ? (self::REFUS[$e->motif] ?? [422, $e->motif]) : [409, $e->precision];

            return $this->refus($erreur, $code, $enMiseAJour && $erreur === 'doublon_certain' ? 'doublon_certain_mise_a_jour' : $erreur);
        }
    }

    private function refus(string $erreur, int $code, ?string $message = null): JsonResponse
    {
        return response()->json(['erreur' => $erreur, 'message' => self::MESSAGES[$message ?? $erreur] ?? $erreur], $code);
    }

    /**
     * @param  array{data: list<array<string, mixed>>, total: int}  $r
     * @param  array<string, mixed>  $plus
     */
    private function rendrePage(array $r, int $page, int $parPage, array $plus = []): JsonResponse
    {
        return $this->ok(['data' => $r['data'], 'meta' => ['total' => $r['total'], 'per_page' => $parPage, 'page' => $page] + $plus]);
    }

    /**
     * « entreprise.ville » => la colonne de la fiche, rangée par type de fiche.
     *
     * @param  list<string>  $champs
     * @return array<string, list<string>>
     */
    private static function parColonne(array $champs): array
    {
        $rangees = [];
        foreach ($champs as $champ) {
            [$entite, $cle] = explode('.', $champ);
            $rangees[$entite][] = SituationEnrichissement::COLONNES[$entite][$cle];
        }

        return $rangees;
    }
}
