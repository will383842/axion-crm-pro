<?php

namespace App\Http\Controllers\Api;

use App\Crm\Collecte\DecisionRefusee;
use App\Crm\Collecte\EcritureProspect;
use App\Crm\Collecte\OriginesCommerciaux;
use App\Crm\Collecte\PropositionsCommerciaux;
use App\Services\Audit\AuditHashChain;
use App\Support\MasquageCoordonnees;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

/**
 * V2-04 (reste) — « Informations à vérifier » des prospects apporteurs d'affaires.
 *
 *   GET  /prospects-apporteurs/propositions?vue=a_decider|plus_tard&prospect=&page= : la file, plus anciennes d'abord, les deux valeurs avec
 *        leur origine et leur date ;
 *   POST /prospects-apporteurs/propositions/{id}/decision : {choix, empreinte, principale?}. Refus en clair (409) si la fiche a changé, si la
 *        question est déjà tranchée ou si une opposition est passée entre-temps. Chaque décision est journalisée.
 */
class ProspectsPropositionsController extends ApiController
{
    private const LIMITE = 20;

    public function __construct(private readonly AuditHashChain $audit) {}

    public function index(Request $r): JsonResponse
    {
        $espace = $this->espaceOu403();
        $prospect = $r->query('prospect');
        $file = PropositionsCommerciaux::enAttente($espace, is_string($prospect) && Str::isUuid($prospect) ? $prospect : null);
        $totaux = ['a_decider' => (clone $file)->whereNull('p.reporte_le')->count(), 'plus_tard' => (clone $file)->whereNotNull('p.reporte_le')->count()];
        $vue = $r->query('vue') === 'plus_tard' ? 'plus_tard' : 'a_decider';
        $vue === 'plus_tard' ? $file->whereNotNull('p.reporte_le') : $file->whereNull('p.reporte_le');
        $page = max(1, (int) $r->query('page', '1'));

        $lignes = $file->leftJoin('commerciaux_collectes_valeurs as v', 'v.id', '=', 'p.valeur_id')
            ->orderBy('p.id')->offset(($page - 1) * self::LIMITE)->limit(self::LIMITE)->get(['p.*', 'v.valeur']);
        $ids = [];
        foreach ($lignes as $p) {
            foreach (array_filter([$p->commercial_id, $p->autre_id]) as $id) {
                $ids[(string) $id] = (string) $id;
            }
        }
        $ids = array_values($ids);
        $fiches = DB::table('commerciaux_collectes as c')->join('collecte_sites as s', 's.id', '=', 'c.site_id')->where('c.workspace_id', $espace)->whereIn('c.id', $ids)
            ->get(['c.id', 'c.nom', 'c.telephone', 'c.code_postal', 'c.departement', 'c.url', 'c.first_info_at', 's.domaine as site'])->keyBy('id');
        $origines = OriginesCommerciaux::lire($espace, $ids);

        $data = $lignes->map(function (stdClass $p) use ($fiches, $origines): array {
            /** @var stdClass $fiche */
            $fiche = $fiches->get($p->commercial_id);
            $autre = $p->autre_id === null ? null : $fiches->get($p->autre_id);
            $commun = ['id' => (int) $p->id, 'type' => $p->type, 'champ' => $p->champ, 'motif' => $p->motif, 'recue_le' => $p->cree_le, 'reporte_le' => $p->reporte_le,
                'empreinte' => PropositionsCommerciaux::empreinte($p, $fiche, $autre), 'decidable' => $p->champ !== 'telephone' || ! MasquageCoordonnees::requis(),
                'fiches' => array_map(fn (stdClass $f): array => $this->fiche($f, $origines[$f->id]), array_filter([$fiche, $autre]))];
            if ($p->type === 'fusion') {
                return $commun;
            }
            $proposee = collect($origines[$p->commercial_id]['valeurs'])->first(fn (stdClass $l): bool => $l->champ === $p->champ && $l->origine === 'collecte' && $l->valeur === $p->valeur);

            return $commun + ['proposee' => ['valeur' => $this->masquer($p->champ, $p->valeur)] + ($proposee === null ? [] : OriginesCommerciaux::rendre($proposee))];
        })->all();

        return response()->json(['data' => MasquageCoordonnees::masquerTableauSiRequis($data), 'totaux' => $totaux, 'page' => $page, 'pages' => max(1, (int) ceil($totaux[$vue] / self::LIMITE))]);
    }

    public function decider(Request $r, string $proposition): JsonResponse
    {
        $espace = $this->espaceOu403();
        $v = $r->validate(['choix' => ['required', 'string', 'in:' . implode(',', PropositionsCommerciaux::CHOIX)],
            'empreinte' => ['required_unless:choix,plus_tard', 'nullable', 'string', 'max:128'], 'principale' => ['required_if:choix,fusionner', 'nullable', 'uuid']]);
        abort_if(strlen($proposition) > 18, 404);
        $par = $r->user()?->id;

        try {
            $fait = DB::transaction(function () use ($espace, $proposition, $v, $par): array {
                $fait = PropositionsCommerciaux::decider($espace, (int) $proposition, $v['choix'], $v['empreinte'] ?? null, $v['principale'] ?? null, $par, ! MasquageCoordonnees::requis());
                // Le journal ne recopie aucune valeur : la proposition, la réponse et la fiche.
                $this->audit->record(['workspace_id' => $espace, 'user_id' => $par, 'method' => 'PROSPECT_PROPOSITION_DECIDEE', 'status' => 200,
                    'path' => 'prospects-apporteurs/propositions/' . $proposition . '/' . $v['choix'], 'payload_hash' => hash('sha256', json_encode($fait, JSON_THROW_ON_ERROR))]);

                return $fait;
            });
        } catch (DecisionRefusee $e) {
            return response()->json(['message' => $e->getMessage()], (int) $e->getCode());
        } catch (QueryException $e) {
            $message = ['CC001' => 'Ce numéro ou cette page est opposé : rien n\'a été changé.', '23505' => 'Ce numéro est déjà porté par une autre fiche de cet espace.',
                DecisionRefusee::INTERBLOCAGE => DecisionRefusee::GESTE_CONCURRENT][(string) ($e->errorInfo[0] ?? '')] ?? throw $e;

            return response()->json(['message' => $message], 409);
        }

        return response()->json(['data' => ['id' => (int) $proposition] + $fait]);
    }

    /**
     * @param  array{valeurs: list<stdClass>, corrige_le: array<string, string>}  $origines
     * @return array<string, mixed>
     */
    private function fiche(stdClass $f, array $origines): array
    {
        $champs = [];
        foreach (['nom', 'telephone', 'code_postal'] as $champ) {
            $champs[$champ] = $f->{$champ} === null ? null : ['valeur' => $this->masquer($champ, $f->{$champ})] + OriginesCommerciaux::de($origines, $champ, $f->{$champ});
        }

        return ['id' => $f->id, 'site' => $f->site, 'url' => $f->url, 'premiere_vue_le' => $f->first_info_at, 'champs' => $champs,
            'oppositions' => EcritureProspect::canauxFermes($this->espaceOu403(), $f->id, $f->telephone)]; // numéro réel : jamais rendu ici
    }

    private function masquer(string $champ, ?string $valeur): ?string
    {
        return $champ === 'telephone' && MasquageCoordonnees::requis() ? MasquageCoordonnees::telephone($valeur) : $valeur;
    }

    private function espaceOu403(): string
    {
        $espace = $this->espaceCourantOuNull();
        abort_if($espace === null, 403, 'Aucun espace de travail courant.');

        return $espace;
    }
}
