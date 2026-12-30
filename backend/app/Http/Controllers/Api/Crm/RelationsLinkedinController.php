<?php

namespace App\Http\Controllers\Api\Crm;

use App\Crm\RelationsLinkedin\ControleRelations;
use App\Crm\RelationsLinkedin\ImportRelations;
use App\Crm\RelationsLinkedin\ProfilRelation;
use App\Support\UnSeulGeste;
use App\Support\WorkspaceContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * « Mes relations LinkedIn » : contrôle à blanc, import confirmé, liste. Réservé au propriétaire (`workspaces.manage`,
 * posé sur les routes) ; chacun ne voit que SES relations. Le CRM ne lit jamais LinkedIn : tout vient du fichier déposé.
 *
 * @phpstan-import-type Ligne from ControleRelations
 */
class RelationsLinkedinController extends ConsoleController
{
    private const MAX_LIGNES = 30000;

    private const MAX_OCTETS = 5 * 1024 * 1024;

    private const MAX_CHAMP = 300;

    /** Un lien encodé (`%D9%85…`) prend neuf signes par lettre au plus. */
    private const MAX_LIEN = 2000;

    private const TTL_RAPPORT = 3600;

    /** 30 000 lignes demandent environ 300 Mo (mesuré) ; PHP en accorde 128 par défaut. Ces deux routes seulement. */
    private const MEMOIRE = '512M';

    /** Aucune écriture ; la réponse ne porte que des comptes, des numéros de ligne et l'empreinte du fichier. */
    public function controle(Request $request): JsonResponse
    {
        $ws = $this->businessWorkspace($request);
        $uid = (string) $this->currentUser($request)->getKey();
        $lignes = $this->lignes($request);
        $r = (new ControleRelations)->controler($ws, $uid, $lignes);
        unset($r['classes']);

        return response()->json(['empreinte' => ImportRelations::empreinte($ws, $uid, $lignes)] + $r);
    }

    public function importer(Request $request): JsonResponse
    {
        $ws = $this->businessWorkspace($request);
        $uid = (string) $this->currentUser($request)->getKey();
        if (! self::importOuvert()) {
            return response()->json(['error' => 'import_ferme', 'message' => 'L’ajout n’est pas encore ouvert : rien n’a été enregistré.'], 409);
        }
        $lignes = $this->lignes($request);
        $oui = $request->validate(['empreinte' => ['required', 'string', 'size:64'], 'comptes' => ['required', 'array', 'max:20']]);
        if (! hash_equals(ImportRelations::empreinte($ws, $uid, $lignes), (string) $oui['empreinte'])) {
            return response()->json(['error' => 'fichier_change', 'message' => 'Ce n’est pas le fichier que vous avez contrôlé : relancez le contrôle.'], 409);
        }
        $cache = static fn (string $lot): string => "relations-linkedin:{$ws}:{$uid}:{$lot}";

        return UnSeulGeste::executer($request, 'relations-linkedin.importer', $ws, function () use ($ws, $uid, $lignes, $oui, $cache): array {
            $r = (new ImportRelations)->importer($ws, $uid, $lignes, $oui['comptes']);
            if ($r['etat'] === 'comptes_changes') {
                return [response()->json([
                    'error' => 'comptes_changes', 'message' => 'Le CRM a changé depuis le contrôle : relisez les nombres avant de confirmer.',
                    'controle' => ['empreinte' => $oui['empreinte']] + $r['controle'],
                ], 409), null];
            }
            unset($r['etat']);
            Cache::put($cache($r['lot']), $r, self::TTL_RAPPORT);

            return [response()->json($r), $r['lot']];
        }, function (string $lot) use ($cache): JsonResponse {
            $r = Cache::get($cache($lot));

            return is_array($r)
                ? response()->json($r)
                : response()->json(['error' => 'deja_importe', 'message' => 'Cet import est déjà fait, mais son compte rendu n’est plus disponible : regardez la liste.'], 409);
        });
    }

    private static function importOuvert(): bool
    {
        return config('crm.relations_linkedin_import') === true;
    }

    /** Les relations du propriétaire : jamais les retirées, ni les profils opposés, ni celles d'une fiche retirée. */
    public function index(Request $request): JsonResponse
    {
        $ws = $this->businessWorkspace($request);
        $uid = (string) $this->currentUser($request)->getKey();
        $f = $request->validate([
            'etat' => ['sometimes', Rule::in(['a_rattacher', 'a_trancher', 'rattachee'])],
            'q' => ['sometimes', 'nullable', 'string', 'max:120'],
            'tri' => ['sometimes', Rule::in(['recent', 'ancien'])],
            'page' => ['sometimes', 'integer', 'min:1', 'max:100000'],
        ]);
        $parPage = $this->perPage($request);
        $page = (int) ($f['page'] ?? 1);

        return WorkspaceContext::run($ws, function () use ($ws, $uid, $f, $parPage, $page): JsonResponse {
            $compteurs = ['a_rattacher' => 0, 'a_trancher' => 0, 'rattachee' => 0];
            $refusees = $this->refuseesAutreEcriture($ws, $uid);
            foreach ($this->visibles($ws, $uid, $refusees)->groupBy('r.etat')->selectRaw('r.etat, count(*) AS n')->get() as $l) {
                $compteurs[(string) $l->etat] = (int) $l->n;
            }

            $q = $this->visibles($ws, $uid, $refusees)->where('r.etat', $f['etat'] ?? 'a_rattacher');
            if (trim((string) ($f['q'] ?? '')) !== '') {
                $cherche = trim((string) $f['q']);
                $q->whereRaw("btrim(public.cle_nom_personne(?, '')) <> '' AND strpos(public.cle_nom_personne(COALESCE(r.prenom, c.first_name), COALESCE(r.nom, c.last_name)), btrim(public.cle_nom_personne(?, ''))) > 0", [$cherche, $cherche]);
            }
            $total = (clone $q)->count();
            $sens = ($f['tri'] ?? 'recent') === 'ancien' ? 'ASC' : 'DESC';
            $data = $q->orderByRaw("r.relation_le {$sens} NULLS LAST")->orderBy('r.id')->forPage($page, $parPage)
                ->selectRaw('r.id, r.etat, r.profil, r.relation_le, r.contact_id, COALESCE(r.prenom, c.first_name) AS prenom, COALESCE(r.nom, c.last_name) AS nom')
                ->get()->map(static fn (\stdClass $l): array => [
                    'id' => (int) $l->id, 'etat' => (string) $l->etat, 'prenom' => (string) $l->prenom, 'nom' => (string) $l->nom,
                    'lien' => is_string($l->profil) ? ProfilRelation::lien($l->profil) : null,
                    'relation_le' => $l->relation_le === null ? null : substr((string) $l->relation_le, 0, 10),
                    'contact_id' => $l->contact_id === null ? null : (int) $l->contact_id,
                ])->all();

            return response()->json(['data' => $data, 'total' => $total, 'page' => $page, 'per_page' => $parPage, 'compteurs' => $compteurs, 'import_ouvert' => self::importOuvert()]);
        });
    }

    /**
     * Le registre des refus garde le profil tel que reçu : un accent peut y être écrit en deux signes. La comparaison
     * d'empreintes de `visibles` ne le voit pas ; on relit donc les seuls profils accentués.
     *
     * @return list<int>
     */
    private function refuseesAutreEcriture(string $ws, string $uid): array
    {
        $profils = DB::table('relations_linkedin')->where('workspace_id', $ws)->where('utilisateur_id', $uid)
            ->whereRaw("profil ~ '[^ -~]'")->pluck('profil', 'id')->all();
        $refuses = $profils === [] ? [] : (new ControleRelations)->profilsRefuses($ws, array_values(array_unique(array_map(strval(...), $profils))));

        return array_keys(array_filter($profils, static fn (mixed $p): bool => isset($refuses[(string) $p])));
    }

    /** @param  list<int>  $refusees */
    private function visibles(string $ws, string $uid, array $refusees): Builder
    {
        return DB::table('relations_linkedin AS r')
            ->leftJoin('contacts AS c', function ($j): void {
                $j->on('c.id', '=', 'r.contact_id')->on('c.workspace_id', '=', 'r.workspace_id')
                    ->whereNull('c.deleted_at')->whereRaw("NOT (c.metadata ?? 'mis_a_l_ecart_le')");
            })
            ->where('r.workspace_id', $ws)->where('r.utilisateur_id', $uid)->where('r.etat', '<>', 'retiree')
            ->whereRaw('r.id <> ALL(?::bigint[])', ['{' . implode(',', $refusees) . '}'])
            ->whereRaw("(r.etat <> 'rattachee' OR c.id IS NOT NULL)")
            ->whereNotExists(fn (Builder $o) => $o->from('envoi_oppositions_linkedin AS o')
                ->whereColumn('o.workspace_id', 'r.workspace_id')->whereColumn('o.empreinte', 'r.profil_empreinte'));
    }

    /**
     * Validation à la main : les règles `lignes.*` de Laravel sont bien trop lentes à 30 000 lignes.
     *
     * @return list<Ligne>
     */
    private function lignes(Request $request): array
    {
        abort_if(strlen($request->getContent()) > self::MAX_OCTETS, 413, 'Fichier trop gros : 5 Mo au plus.');
        $brutes = $request->input('lignes');
        abort_if(! is_array($brutes) || $brutes === [], 422, 'Aucune ligne à lire dans ce fichier.');
        abort_if(count($brutes) > self::MAX_LIGNES, 422, 'Fichier trop long : 30 000 lignes au plus.');
        $illisible = 'Une ligne du fichier est illisible.';
        $limite = (string) ini_get('memory_limit');
        if ($limite !== '-1' && ini_parse_quantity($limite) < ini_parse_quantity(self::MEMOIRE)) {
            ini_set('memory_limit', self::MEMOIRE);
        }
        $rendu = [];
        foreach ($brutes as $l) {
            abort_if(! is_array($l) || ! is_numeric($l['ligne'] ?? null) || (int) $l['ligne'] < 0, 422, $illisible);
            // Un champ démesuré ne bloque pas tout le fichier : sa ligne est vidée, donc comptée « illisible » avec son numéro.
            $demesuree = false;
            $champ = static function (string $nom) use ($l, $illisible, &$demesuree): string {
                $v = $l[$nom] ?? '';
                abort_if(! is_string($v), 422, $illisible);
                $demesuree = $demesuree || mb_strlen($v) > ($nom === 'url' ? self::MAX_LIEN : self::MAX_CHAMP);

                return trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $v));
            };
            $lue = ['ligne' => (int) $l['ligne'], 'prenom' => $champ('prenom'), 'nom' => $champ('nom'), 'url' => $champ('url'), 'date' => $champ('date')];
            $rendu[] = $demesuree ? ['ligne' => $lue['ligne'], 'prenom' => '', 'nom' => '', 'url' => '', 'date' => ''] : $lue;
        }

        return $rendu;
    }
}
