<?php

namespace App\Http\Controllers\Api;

use App\Crm\Collecte\OppositionParCanal;
use App\Http\Controllers\Concerns\VerrouOptimiste;
use App\Services\Audit\AuditHashChain;
use App\Support\MasquageCoordonnees;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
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
        // V3-10 : « plus sur le site » (`absent`) ou fiche non signalée absente (`present`), jamais revue comprise.
        if (in_array($presence = $r->query('presence'), ['absent', 'present'], true)) {
            $presence === 'absent' ? $q->whereNotNull('absente_depuis') : $q->whereNull('absente_depuis');
        }
        if (is_string($mot = $r->query('q')) && trim($mot) !== '') {
            $motif = '%' . addcslashes(mb_substr(trim($mot), 0, 100), '\\%_') . '%';
            $q->where(fn ($w) => $w->where('nom', 'ilike', $motif)->orWhere('url', 'ilike', $motif)->when(! MasquageCoordonnees::requis(), fn ($x) => $x->orWhere('telephone', 'ilike', $motif)));
        }
        $limite = max(1, min(self::LIMITE_MAX, (int) $r->query('limite', 50)));
        $page = max(1, (int) $r->query('page', 1));
        $total = (clone $q)->count();
        $lignes = $q->orderBy('nom')->orderBy('id')->offset(($page - 1) * $limite)->limit($limite)->get(self::COLONNES)->map(fn ($l) => $this->masque($l))->all();

        // Liste par site de collecte : les sites de l'espace qui portent au moins une fiche, avec leur effectif.
        $sites = DB::table('commerciaux_collectes as c')->join('collecte_sites as s', fn ($j) => $j->on('s.id', '=', 'c.site_id')->on('s.workspace_id', '=', 'c.workspace_id'))
            ->where('c.workspace_id', $espace)->whereNull('c.fusionnee_dans')->whereNull('c.oppose_le')->whereNull('c.efface_le')->groupBy('s.id', 's.domaine')->orderBy('s.domaine')
            ->get(['s.id', 's.domaine', DB::raw('count(*) as total')]);

        return response()->json(['data' => $lignes, 'sites' => $sites, 'page' => $page, 'limite' => $limite, 'total' => $total]);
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
        $ligne->oppositions = $this->canauxFermes($espace, $prospect, $ligne->telephone); // avant masque() : le numéro réel est lu

        return response()->json(['data' => $this->masque($ligne)]);
    }

    /** Corrige les champs saisis à la main ; une région posée ici est marquée « manuelle ». */
    public function update(Request $r, string $prospect): JsonResponse
    {
        $espace = $this->espaceOu403();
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
        // Horloge précise (microsecondes, avance à chaque écriture) : `now()` du query builder est tronqué à la seconde.
        $maj['modifie_le'] = DB::raw('clock_timestamp()');

        try {
            return DB::transaction(function () use ($espace, $prospect, $maj, $r) {
                // Contrôle du jeton refait DANS la transaction, sur la ligne verrouillée : deux PUT concurrents ne passent pas ensemble.
                $verrouillee = DB::table('commerciaux_collectes')->where('workspace_id', $espace)->where('id', $prospect)
                    ->whereNull('fusionnee_dans')->whereNull('oppose_le')->whereNull('efface_le')->lockForUpdate()->first(self::COLONNES);
                abort_if($verrouillee === null, 404);
                $this->refuserSiVersionPerimee($r, (new class extends Model {})->setRawAttributes((array) $verrouillee));
                DB::table('commerciaux_collectes')->where('workspace_id', $espace)->where('id', $prospect)->update($maj);
                if (array_key_exists('telephone', $maj)) {
                    // L'opposition suit la PERSONNE : une opposition appel/sms posée sur la fiche inscrit l'ancien ET le nouveau numéro
                    // au registre de l'espace (ajout seul), pour que la collecte ne rouvre jamais l'un ou l'autre. Fermer, jamais ouvrir.
                    $poses = $this->canauxOpposes($espace, $prospect);
                    if ($verrouillee->telephone !== $maj['telephone'] && array_intersect(['appel', 'sms'], $poses) !== []) {
                        $registre = new OppositionParCanal;
                        foreach (array_filter([$verrouillee->telephone, $maj['telephone']]) as $numero) {
                            try {
                                $registre->inscrireTelephone($espace, $numero, 'opposition de la fiche prospect', 'fiche');
                            } catch (\InvalidArgumentException) {
                                // ancien numéro illisible : la lecture le ferme déjà (appel et sms)
                            }
                        }
                    }
                    // Un numéro déjà opposé (opt_out, registre d'envoi) ferme tout de suite appel et sms sur la fiche.
                    (new OppositionParCanal)->appliquerALIngestion($espace, $prospect, null, $maj['telephone']);
                }
                $this->journal($espace, $r, 'PROSPECT_APPORTEUR_CORRIGE', $prospect, array_keys($maj));

                return response()->json(['data' => $this->masque($this->ficheOu404($espace, $prospect))]);
            });
        } catch (UniqueConstraintViolationException) {
            return response()->json(['message' => 'Ce numéro est déjà porté par une autre fiche de cet espace.'], 409);
        } catch (QueryException $e) {
            // Garde V2-01 : SQLSTATE CC001 = téléphone (ou url) déjà opposé ou effacé. La transaction est annulée, rien n'est modifié.
            if ($this->sqlState($e) === 'CC001') {
                return response()->json(['message' => 'numero oppose'], 409);
            }
            throw $e;
        }
    }

    /**
     * Canaux fermés pour l'écran : oppositions de la fiche + ce que les registres (espace, opt_out global) ferment déjà pour son numéro.
     * Clé d'empreinte absente : on ne sait pas, donc appel et sms sont montrés fermés (jamais ouverts à tort).
     *
     * @return list<string>
     */
    private function canauxFermes(string $espace, string $prospect, ?string $telephone): array
    {
        try {
            return (new OppositionParCanal)->canauxOpposes($espace, null, $telephone, $prospect);
        } catch (\RuntimeException) {
            $fermes = array_unique(array_merge($this->canauxOpposes($espace, $prospect), ['appel', 'sms']));
            sort($fermes);

            return $fermes;
        }
    }

    /** @return list<string> */
    private function canauxOpposes(string $espace, string $prospect): array
    {
        if (! Schema::hasTable('commerciaux_collectes_oppositions_canaux')) {
            return [];
        }

        $canaux = DB::table('commerciaux_collectes_oppositions_canaux')->where('workspace_id', $espace)->where('commercial_id', $prospect)
            ->orderBy('canal')->pluck('canal')->map(fn ($c) => (string) $c)->all();

        return array_values($canaux);
    }

    /** Pose une opposition sur un canal : définitive (ajout seul, aucune route de retrait), idempotente, rien n'est effacé. */
    public function opposer(Request $r, string $prospect): JsonResponse
    {
        $espace = $this->espaceOu403();
        $v = validator($r->json()->all(), ['canal' => ['required', 'in:email,sms,appel']]);
        if ($v->fails()) {
            return response()->json(['message' => 'Données invalides.', 'erreurs' => $v->errors()->toArray()], 422);
        }
        $this->ficheOu404($espace, $prospect);
        $canal = (string) $v->validated()['canal'];
        DB::transaction(function () use ($espace, $prospect, $canal, $r): void {
            (new OppositionParCanal)->enregistrer($espace, $prospect, $canal, 'fiche');
            $this->journal($espace, $r, 'PROSPECT_APPORTEUR_OPPOSE', $prospect, ['canal' => $canal]);
        });

        return response()->json(['data' => ['id' => $prospect, 'oppositions' => $this->canauxOpposes($espace, $prospect)]]);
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
        } catch (QueryException $e) {
            // Garde V2-01 : SQLSTATE CC001 = url d'une source déjà au registre d'opposition. Transaction annulée, rien n'est modifié.
            if ($this->sqlState($e) === 'CC001') {
                return response()->json(['message' => 'numero oppose'], 409);
            }
            throw $e;
        }
    }

    private function rattacherEnTransaction(string $espace, string $prospect, string $vers, Request $r): JsonResponse
    {
        return DB::transaction(function () use ($espace, $prospect, $vers, $r) {
            // Verrou sur les deux fiches (ordre des identifiants, contre l'interblocage), puis contrôle DANS la transaction :
            // une opposition, un effacement ou un rattachement posé entre-temps arrête l'opération.
            $verrouillees = DB::table('commerciaux_collectes')->where('workspace_id', $espace)->whereIn('id', [$prospect, $vers])
                ->orderBy('id')->lockForUpdate()->get(['id', 'oppose_le', 'efface_le', 'fusionnee_dans'])->keyBy('id');
            foreach ([$prospect, $vers] as $id) {
                $f = $verrouillees->get($id);
                if ($f === null || $f->fusionnee_dans !== null) {
                    return response()->json(['message' => 'Fiche introuvable.'], 404);
                }
                if ($f->oppose_le !== null || $f->efface_le !== null) {
                    return response()->json(['message' => 'numero oppose'], 409);
                }
            }
            DB::statement(
                'INSERT INTO commerciaux_collectes_sources (id, workspace_id, commercial_id, site_id, url, passage_id, vu_le)
                 SELECT gen_random_uuid(), workspace_id, ?, site_id, url, passage_id, vu_le FROM commerciaux_collectes_sources
                 WHERE workspace_id = ? AND commercial_id = ? ON CONFLICT DO NOTHING',
                [$vers, $espace, $prospect],
            );
            DB::statement(
                'INSERT INTO commerciaux_collectes_sources (id, workspace_id, commercial_id, site_id, url, vu_le)
                 SELECT gen_random_uuid(), workspace_id, ?, site_id, url, first_info_at FROM commerciaux_collectes
                 WHERE workspace_id = ? AND id = ? ON CONFLICT DO NOTHING',
                [$vers, $espace, $prospect],
            );
            // Oppositions par canal (PR #883) : recopiées sur la fiche principale, jamais perdues ; table absente = rien à faire.
            if (Schema::hasTable('commerciaux_collectes_oppositions_canaux')) {
                DB::statement(
                    'INSERT INTO commerciaux_collectes_oppositions_canaux (workspace_id, commercial_id, canal, source, cree_le)
                     SELECT workspace_id, ?, canal, source, cree_le FROM commerciaux_collectes_oppositions_canaux
                     WHERE workspace_id = ? AND commercial_id = ? ON CONFLICT DO NOTHING',
                    [$vers, $espace, $prospect],
                );
            }
            DB::table('commerciaux_collectes')->where('workspace_id', $espace)->where('id', $prospect)
                ->update(['fusionnee_dans' => $vers, 'modifie_le' => DB::raw('clock_timestamp()')]);
            $this->journal($espace, $r, 'PROSPECT_APPORTEUR_RATTACHE', $prospect, ['vers' => $vers]);

            return response()->json(['data' => $this->masque($this->ficheOu404($espace, $vers))]);
        });
    }

    public function export(): StreamedResponse
    {
        $espace = $this->espaceOu403();

        return response()->streamDownload(function () use ($espace) {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                throw new \RuntimeException('Export CSV : impossible d\'ouvrir php://output.');
            }
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Nom', 'Téléphone', 'Code postal', 'Département', 'Région', 'Page', 'Première information']);
            $this->actifs($espace)->orderBy('nom')->orderBy('id')->chunk(500, function ($lignes) use ($out) {
                foreach ($lignes as $l) {
                    $l = $this->masque($l);
                    fputcsv($out, array_map(self::neutraliser(...), [$l->nom, $l->telephone, $l->code_postal, $l->departement, $l->region, $l->url, $l->first_info_at]));
                }
            });
            fclose($out);
        }, 'prospects-apporteurs-' . now()->format('Y-m-d') . '.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** Téléphone masqué pour un compte sans `contacts.view_pii` (la porte du dépôt ne connaît que la clé `phone`). */
    private function masque(\stdClass $l): \stdClass
    {
        $a = MasquageCoordonnees::masquerTableauSiRequis(['phone' => $l->telephone] + (array) $l);
        $l->telephone = $a['phone'];

        return $l;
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
