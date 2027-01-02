<?php

namespace App\Http\Controllers\Api;

use App\Crm\Collecte\DecisionRefusee;
use App\Crm\Collecte\EcritureProspect;
use App\Crm\Collecte\OppositionParCanal;
use App\Crm\Collecte\OriginesCommerciaux;
use App\Crm\Collecte\PropositionsCommerciaux;
use App\Crm\Opposition\OppositionsExport;
use App\Crm\Telephone\NormaliseurTelephone;
use App\Http\Controllers\Concerns\VerrouOptimiste;
use App\Services\Audit\AuditHashChain;
use App\Support\FichierCsv;
use App\Support\MasquageCoordonnees;
use App\Support\RechercheNumero;
use App\Support\UnSeulGeste;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * V2-07 — API des prospects apporteurs d'affaires (table `commerciaux_collectes`, alimentée par la collecte).
 *
 *   - Liste (par site de collecte), fiche, corriger, rattacher, exporter. Chaque route porte une permission (`routes/api.php`).
 *   - Cloisonnement : toute requête filtre sur l'espace courant ; une fiche d'un autre espace est « introuvable » (404).
 *   - Rien n'est jamais effacé : « rattacher » pose `fusionnee_dans` sur le doublon et recopie ses sources sur la fiche
 *     principale ; la fiche rattachée disparaît seulement des listes. Corriger ne touche ni la page, ni la provenance.
 *   - Une fiche opposée (`oppose_le`) ou effacée (`efface_le`) n'est ni listée, ni exportée, ni modifiable, ni rattachable (404) : jamais contactable.
 *   - Hypothèse (fiche V2-07 absente de docs/) : « rattacher » = rattacher un doublon à une autre fiche du même espace.
 */
class ProspectsApporteursController extends ApiController
{
    use VerrouOptimiste;

    private const LIMITE_MAX = 100;

    private const COLONNES = ['id', 'site_id', 'url', 'nom', 'telephone', 'code_postal', 'departement', 'region', 'region_methode', 'moteur', 'absente_depuis', 'first_info_at', 'cree_le', 'modifie_le', 'modifie_le as updated_at'];

    public function __construct(private readonly AuditHashChain $audit) {}

    public function index(Request $r): JsonResponse
    {
        $espace = $this->espaceOu403();
        $q = $this->actifs($espace);
        if (is_string($site = $r->query('site_id')) && Str::isUuid($site)) {
            $q->where('site_id', $site);
        }
        if (is_string($mot = $r->query('q')) && trim($mot) !== '') {
            $motif = '%' . addcslashes(mb_substr(trim($mot), 0, 100), '\\%_') . '%';
            $voir = ! MasquageCoordonnees::requis(); // ce qui est masqué ne se cherche pas : ni téléphone, ni lien de personne
            $q->where(fn ($w) => $w->where('nom', 'ilike', $motif)
                ->orWhere(fn ($x) => $x->where('url', 'ilike', $motif)->when(! $voir, fn ($y) => $y->where('url', '!~*', MasquageCoordonnees::HOTES_PROFIL)))
                ->when($voir, fn ($x) => RechercheNumero::ou($x->orWhere('telephone', 'ilike', $motif), 'telephone', $mot)));
        }
        // Les nombres des cases suivent le site et la recherche, jamais la case choisie.
        $cases = $r->query('vue') === 'fiches' ? clone $q : null;
        // V3-10 : « plus sur le site » (`absent`) ou fiche non signalée absente (`present`), jamais revue comprise.
        if (in_array($presence = $r->query('presence'), ['absent', 'present'], true)) {
            $presence === 'absent' ? $q->whereNotNull('absente_depuis') : $q->whereNull('absente_depuis');
        }
        $limite = max(1, min(self::LIMITE_MAX, (int) $r->query('limite', 50)));
        $page = max(1, (int) $r->query('page', 1));
        $total = (clone $q)->count();
        $lignes = $q->orderBy('nom')->orderBy('id')->offset(($page - 1) * $limite)->limit($limite)->get(self::COLONNES)->map(fn ($l) => $this->masque($l))->all();

        // Liste par site de collecte : les sites de l'espace qui portent au moins une fiche, avec leur effectif.
        $sites = DB::table('commerciaux_collectes as c')->join('collecte_sites as s', fn ($j) => $j->on('s.id', '=', 'c.site_id')->on('s.workspace_id', '=', 'c.workspace_id'))
            ->where('c.workspace_id', $espace)->whereNull('c.fusionnee_dans')->whereNull('c.oppose_le')->whereNull('c.efface_le')->groupBy('s.id', 's.domaine')->orderBy('s.domaine')
            ->get(['s.id', 's.domaine', DB::raw('count(*) as total')]);

        $nombres = $cases === null ? [] : [
            'presents' => (clone $cases)->whereNull('absente_depuis')->count(),
            'absents' => (clone $cases)->whereNotNull('absente_depuis')->count(),
        ];

        return response()->json(['data' => $lignes, 'sites' => $sites, 'page' => $page, 'limite' => $limite, 'total' => $total,
            'a_decider' => PropositionsCommerciaux::enAttente($espace)->whereNull('p.reporte_le')->count()] + $nombres);
    }

    public function show(string $prospect): JsonResponse
    {
        $espace = $this->espaceOu403();
        $ligne = $this->ficheOu404($espace, $prospect);
        $ligne->sources = DB::table('commerciaux_collectes_sources')->where('workspace_id', $espace)->where('commercial_id', $prospect)
            ->orderBy('vu_le')->get(['site_id', 'url', 'vu_le']);
        // V3-10 : dernière vue, tous sites confondus (null : jamais notée depuis la mise en place).
        $ligne->derniere_vue_le = DB::table('commerciaux_collectes_vues')->where('workspace_id', $espace)->where('commercial_id', $prospect)->max('vue_le');
        // Provenance : nombre de sites distincts où la fiche a été vue (site d'origine compris) ; canaux déjà opposés.
        $ligne->vu_sur_sites = $ligne->sources->pluck('site_id')->push($ligne->site_id)->unique()->count();
        $ligne->origines = $this->origines($espace, $ligne);
        // Les questions remises à plus tard se comptent à part : l'écran ouvre l'onglet qui les porte.
        $ligne->a_decider = PropositionsCommerciaux::enAttente($espace, $prospect)->whereNull('p.reporte_le')->count();
        $ligne->a_plus_tard = PropositionsCommerciaux::enAttente($espace, $prospect)->whereNotNull('p.reporte_le')->count();
        $ligne->oppositions = EcritureProspect::canauxFermes($espace, $prospect, $ligne->telephone); // avant masque() : le numéro réel est lu

        return response()->json(['data' => $this->masque($ligne)]);
    }

    /**
     * V2-04 — d'où vient chaque information : la valeur de la fiche d'abord, puis les autres valeurs vues (jamais retenues).
     *
     * @return list<array<string, mixed>>
     */
    private function origines(string $espace, \stdClass $fiche): array
    {
        $connues = OriginesCommerciaux::lire($espace, [$fiche->id])[$fiche->id];
        $lignes = [];
        foreach (OriginesCommerciaux::CHAMPS as $champ) {
            $montrer = fn (string $v): ?string => $champ === 'telephone' && MasquageCoordonnees::requis() ? MasquageCoordonnees::telephone($v) : $v;
            $actuelle = $fiche->{$champ};
            if ($actuelle !== null) {
                $lignes[] = ['champ' => $champ, 'valeur' => $montrer($actuelle), 'retenue' => true] + OriginesCommerciaux::de($connues, $champ, $actuelle);
            }
            foreach ($connues['valeurs'] as $l) {
                if ($l->champ === $champ && ($actuelle === null || mb_strtolower($l->valeur) !== mb_strtolower($actuelle))) {
                    $lignes[] = ['champ' => $champ, 'valeur' => $montrer($l->valeur), 'retenue' => false] + OriginesCommerciaux::rendre($l);
                }
            }
        }

        return $lignes;
    }

    /** Corrige les champs saisis à la main ; une région posée ici est marquée « manuelle ». */
    public function update(Request $r, string $prospect): JsonResponse
    {
        $espace = $this->espaceOu403();

        // Le second clic d'un double clic rend la fiche corrigée par le premier, au lieu de « modifiée par quelqu'un d'autre ».
        return UnSeulGeste::executer($r, 'prospect.corriger', $espace, function () use ($r, $espace, $prospect): array {
            $reponse = $this->corriger($r, $espace, $prospect);

            return [$reponse, $reponse->isSuccessful() ? $prospect : null];
        }, fn (string $id): JsonResponse => response()->json(['data' => $this->masque($this->ficheOu404($espace, $id))]));
    }

    private function corriger(Request $r, string $espace, string $prospect): JsonResponse
    {
        $courante = $this->ficheOu404($espace, $prospect);
        // G43-005 — verrou optimiste : deux corrections concurrentes ne s'écrasent pas en silence (If-Match ou `updated_at`).
        $this->refuserSiVersionPerimee($r, (new class extends Model {})->setRawAttributes((array) $courante));
        $regles = [
            'nom' => ['string', 'max:200'],
            'telephone' => ['nullable', 'regex:/^\+[1-9][0-9]{6,14}$/D'],
            'code_postal' => ['nullable', 'regex:/^[0-9]{5}$/D'],
            'departement' => ['nullable', 'regex:/^(0[1-9]|1[0-9]|2[1-9]|[3-8][0-9]|9[0-5]|2A|2B|97[1-6])$/D'],
            'region' => ['nullable', 'string', 'min:1', 'max:100'],
        ];
        $corps = array_diff_key($r->json()->all(), ['updated_at' => 1]); // `updated_at` = jeton du verrou, pas une correction
        $envoyes = array_intersect_key($corps, $regles);
        $inconnus = array_diff(array_keys($corps), array_keys($regles));
        if ($envoyes === [] || $inconnus !== []) {
            return response()->json(['message' => 'Données invalides.', 'erreurs' => ['champs' => 'champs permis : ' . implode(', ', array_keys($regles))]], 422);
        }
        // « 06 39 98 00 88 » est mis au format international AVANT le contrôle, qui reste le même ; illisible, il est gardé tel quel, donc refusé.
        if (is_string($envoyes['telephone'] ?? null)) {
            $envoyes['telephone'] = NormaliseurTelephone::internationale($envoyes['telephone']) ?? $envoyes['telephone'];
        }
        $v = validator($envoyes, array_intersect_key($regles, $envoyes));
        if ($v->fails()) {
            return response()->json(['message' => 'Données invalides.', 'erreurs' => $v->errors()->toArray()], 422);
        }
        $maj = $v->validated();
        if (array_key_exists('telephone', $maj)) {
            if ($maj['telephone'] === null) {
                // Vider un numéro n'est pas une correction (l'effacement est un geste à part) : refus net, rien n'est écrit.
                return response()->json(['message' => 'Données invalides.', 'erreurs' => ['telephone' => 'un numéro ne se vide pas ici ; l\'effacement est un geste à part']], 422);
            }
            try {
                $maj['telephone'] = OppositionParCanal::normaliserTelephone($maj['telephone']);
                OppositionParCanal::empreinteTelephone($maj['telephone']);
            } catch (\InvalidArgumentException) {
                return response()->json(['message' => 'Données invalides.', 'erreurs' => ['telephone' => 'numéro invalide (format international attendu)']], 422);
            } catch (\RuntimeException) {
                return response()->json(['message' => 'Contrôle des oppositions indisponible (clé d\'empreinte non configurée) : rien n\'a été modifié.'], 503);
            }
        }
        if (array_key_exists('region', $maj)) {
            $maj['region_methode'] = $maj['region'] === null ? null : 'manuelle';
        }

        try {
            return DB::transaction(function () use ($espace, $prospect, $maj, $r) {
                // Contrôle du jeton refait DANS la transaction, sur la ligne verrouillée : deux PUT concurrents ne passent pas ensemble.
                $verrouillee = DB::table('commerciaux_collectes')->where('workspace_id', $espace)->where('id', $prospect)
                    ->whereNull('fusionnee_dans')->whereNull('oppose_le')->whereNull('efface_le')->lockForUpdate()->first(self::COLONNES);
                abort_if($verrouillee === null, 404);
                $this->refuserSiVersionPerimee($r, (new class extends Model {})->setRawAttributes((array) $verrouillee));
                EcritureProspect::corriger($espace, $verrouillee, $maj);
                // V2-04 : l'origine « saisie à la main » est notée, et les désaccords en attente sur ces champs sont clos.
                $par = $r->user()?->id;
                OriginesCommerciaux::noter($espace, $prospect, $maj, null, $par);
                PropositionsCommerciaux::fermer($espace, $prospect, array_keys($maj), $par);
                $this->journal($espace, $r, 'PROSPECT_APPORTEUR_CORRIGE', $prospect, [...array_keys($maj), 'modifie_le']);

                return response()->json(['data' => $this->masque($this->ficheOu404($espace, $prospect))]);
            });
        } catch (UniqueConstraintViolationException) {
            return response()->json(['message' => 'Ce numéro est déjà porté par une autre fiche de cet espace.'], 409);
        } catch (QueryException $e) {
            // Garde V2-01 : SQLSTATE CC001 = téléphone (ou url) déjà opposé ou effacé. La transaction est annulée, rien n'est modifié.
            if ($this->sqlState($e) === 'CC001') {
                return response()->json(['message' => 'numero oppose'], 409);
            }
            if ($this->sqlState($e) === DecisionRefusee::INTERBLOCAGE) {
                return response()->json(['message' => DecisionRefusee::GESTE_CONCURRENT], 409);
            }
            throw $e;
        }
    }

    /** Pose une opposition sur un canal : définitive (ajout seul, aucune route de retrait), idempotente, rien n'est effacé. Fiche rattachée à une autre : posée sur la fiche gardée. */
    public function opposer(Request $r, string $prospect): JsonResponse
    {
        $espace = $this->espaceOu403();
        $v = validator($r->json()->all(), ['canal' => ['required', 'in:email,sms,appel']]);
        if ($v->fails()) {
            return response()->json(['message' => 'Données invalides.', 'erreurs' => $v->errors()->toArray()], 422);
        }
        $canal = (string) $v->validated()['canal'];
        // Rejouée si une fusion simultanée provoque un interblocage : une opposition ne se perd pas.
        $fiche = DB::transaction(function () use ($espace, $prospect, $canal, $r): string {
            $fiche = EcritureProspect::opposer($espace, $prospect, $canal);
            abort_if($fiche === null, 404);
            $this->journal($espace, $r, 'PROSPECT_APPORTEUR_OPPOSE', $fiche, ['canal' => $canal, 'demandee_sur' => $prospect]);

            return $fiche;
        }, 5);

        // Tous les canaux fermés, comme la fiche : poser « appel » peut aussi fermer « sms » (anciens numéros inscrits au registre).
        return response()->json(['data' => ['id' => $fiche, 'oppositions' => EcritureProspect::canauxFermes($espace, $fiche, null)]]);
    }

    private function sqlState(QueryException $e): ?string
    {
        $etat = $e->errorInfo[0] ?? $e->getPrevious()?->getCode();

        return is_string($etat) ? $etat : null;
    }

    /** Rattache un doublon à une fiche principale : sources recopiées, doublon masqué, rien n'est effacé. */
    public function rattacher(Request $r, string $prospect): JsonResponse
    {
        $espace = $this->espaceOu403();
        $vers = $r->input('vers');
        if (! is_string($vers) || ! Str::isUuid($vers) || $vers === $prospect) {
            return response()->json(['message' => 'Données invalides.', 'erreurs' => ['vers' => 'identifiant d\'une AUTRE fiche attendu']], 422);
        }
        $this->ficheOu404($espace, $prospect);
        abort_if($this->actifs($espace)->where('id', $vers)->doesntExist(), 404);

        try {
            return $this->rattacherEnTransaction($espace, $prospect, $vers, $r);
        } catch (DecisionRefusee $e) {
            return response()->json(['message' => $e->getMessage()], (int) $e->getCode()); // 503 : contrôle des oppositions indisponible
        } catch (QueryException $e) {
            // Garde V2-01 : SQLSTATE CC001 = url d'une source déjà au registre d'opposition. Transaction annulée, rien n'est modifié.
            if ($this->sqlState($e) === 'CC001') {
                return response()->json(['message' => 'numero oppose'], 409);
            }
            if ($this->sqlState($e) === DecisionRefusee::INTERBLOCAGE) {
                return response()->json(['message' => DecisionRefusee::GESTE_CONCURRENT], 409);
            }
            throw $e;
        }
    }

    private function rattacherEnTransaction(string $espace, string $prospect, string $vers, Request $r): JsonResponse
    {
        return DB::transaction(function () use ($espace, $prospect, $vers, $r) {
            $refus = EcritureProspect::rattacher($espace, $prospect, $vers, $r->user()?->id);
            if ($refus !== null) {
                return $refus === 'oppose' ? response()->json(['message' => 'numero oppose'], 409) : response()->json(['message' => 'Fiche introuvable.'], 404);
            }
            $this->journal($espace, $r, 'PROSPECT_APPORTEUR_RATTACHE', $prospect, ['vers' => $vers]);

            return response()->json(['data' => $this->masque($this->ficheOu404($espace, $vers))]);
        });
    }

    public function export(): StreamedResponse
    {
        $espace = $this->espaceOu403();

        return FichierCsv::preparer($espace, 'prospects-apporteurs-' . now()->format('Y-m-d') . '.csv', function ($out, OppositionsExport $oppositionsExport) use ($espace): void {
            fputcsv($out, ['Nom', 'Téléphone', 'Code postal', 'Département', 'Région', 'Page', 'Première information', 'Oppositions']);
            $this->actifs($espace)->orderBy('nom')->orderBy('id')->chunk(500, function ($lignes) use ($out, $espace, $oppositionsExport) {
                $oppositions = $oppositionsExport->lire(static fn (): array => EcritureProspect::canauxFermesParFiche($espace, array_values($lignes->map(fn ($l): string => (string) $l->id)->all())));
                $portes = $oppositionsExport->numeros([], array_values($lignes->pluck('telephone')->all())); // porté ailleurs par qui a refusé
                foreach ($lignes as $l) {
                    // Un numéro fermé à l'appel ou au SMS ne sort plus ; la colonne « Oppositions » dit pourquoi.
                    if ($l->telephone !== null && (isset($portes[$l->telephone]) || array_intersect(['appel', 'sms'], $oppositions[$l->id] ?? []) !== [])) {
                        $l->telephone = null;
                        $oppositionsExport->valeursFermees++;
                    }
                    $l = $this->masque($l);
                    fputcsv($out, array_map(self::neutraliser(...), [$l->nom, $l->telephone, $l->code_postal, $l->departement, $l->region, $l->url, $l->first_info_at, implode(', ', $oppositions[$l->id] ?? [])]));
                }
                FichierCsv::respirer();
            });
        });
    }

    /** Téléphone et profil LinkedIn masqués pour un compte sans `contacts.view_pii` (la porte du dépôt ne connaît pas la clé `telephone`). */
    private function masque(\stdClass $l): \stdClass
    {
        $a = MasquageCoordonnees::masquerTableauSiRequis(['phone' => $l->telephone] + (array) $l);
        $a['telephone'] = $a['phone'];
        unset($a['phone']);

        return (object) $a;
    }

    /** Une cellule qui commencerait par = + - @ (ou tabulation) serait lue comme une formule : on la préfixe. */
    private static function neutraliser(?string $v): string
    {
        $v ??= '';

        return $v !== '' && str_contains("=+-@\t\r", $v[0]) ? "'" . $v : $v;
    }

    private function actifs(string $espace): Builder
    {
        // Une fiche opposée ou effacée n'est ni listée, ni exportée, ni modifiable : elle est à l'écart (ses données restent en base).
        return DB::table('commerciaux_collectes')->where('workspace_id', $espace)->whereNull('fusionnee_dans')->whereNull('oppose_le')->whereNull('efface_le');
    }

    private function ficheOu404(string $espace, string $id): \stdClass
    {
        $ligne = $this->actifs($espace)->where('id', $id)->first(self::COLONNES);
        abort_if($ligne === null, 404);

        return $ligne;
    }

    private function espaceOu403(): string
    {
        $espace = $this->espaceCourantOuNull();
        abort_if($espace === null, 403, 'Aucun espace de travail courant.');

        return $espace;
    }

    /** @param  array<int|string, mixed>  $details */
    private function journal(string $espace, Request $r, string $action, string $prospect, array $details): void
    {
        $this->audit->record([
            'workspace_id' => $espace,
            'user_id' => $r->user()?->id,
            'method' => $action,
            'path' => 'prospects-apporteurs/' . $prospect,
            'status' => 200,
            'payload_hash' => hash('sha256', json_encode($details, JSON_THROW_ON_ERROR)),
        ]);
    }
}
