<?php

namespace App\Http\Controllers\Api\Crm;

use App\Crm\ProvenanceTiers\ProvenanceTiers;
use App\Http\Controllers\Internal\ReseauApporteurSynchroController;
use App\Support\WorkspaceContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * V4-13 — `GET /v1/companies/{company}/historique-apporteurs` : les périodes d'attribution d'UNE entreprise, par ordre
 * de date. Rôle OWNER seulement (403 sinon, avant toute lecture). Lecture seule.
 *
 * La fiche est lue dans l'espace courant, puis l'historique dans l'espace « reseau-apporteurs », chacun sous son
 * `WorkspaceContext` : la RLS reste entière. Ni compte, ni agrégat, ni liste par apporteur.
 *
 * `reseau_apporteurs` ne garde aucun nom (ADR V2-18) : le nom affiché est « Apporteur <référence> », ou
 * « apporteur inconnu » tant que sa fiche n'est pas arrivée.
 */
class HistoriqueApporteursController extends ConsoleController
{
    public const INCONNU = 'apporteur inconnu';

    public function index(Request $request, int $company): JsonResponse
    {
        if (! ProvenanceTiers::lisiblePar($this->currentUser($request))) {
            abort(403, 'Lecture réservée au rôle owner.');
        }
        $commercial = $this->businessWorkspace($request);

        $fiche = WorkspaceContext::run($commercial, fn () => DB::table('companies')
            ->where('workspace_id', $commercial)->where('id', $company)->whereNull('deleted_at')->first(['siren']));
        if ($fiche === null) {
            abort(404);
        }

        $reseau = DB::table('workspaces')->where('slug', ReseauApporteurSynchroController::ESPACE_SLUG)->whereNull('deleted_at')->value('id');
        if (! is_string($reseau) || $fiche->siren === null) {
            return $this->ok(['data' => []]);
        }

        // Fin d'une période = état suivant du même apporteur sur le même établissement ; sans suite : null.
        $lignes = WorkspaceContext::run($reseau, fn () => DB::table('reseau_apporteur_historique AS h')
            ->leftJoin('reseau_apporteurs AS a', fn ($j) => $j->on('a.workspace_id', '=', 'h.workspace_id')->on('a.reference_externe', '=', 'h.apporteur_ref'))
            ->where('h.workspace_id', $reseau)
            ->where('h.siren', $fiche->siren)
            ->orderBy('h.survenu_le')->orderBy('h.id')
            ->select(['h.etat', 'h.siret', 'h.survenu_le', 'a.id AS apporteur_id', 'a.reference_externe'])
            ->selectRaw('LEAD(h.survenu_le) OVER (PARTITION BY h.apporteur_ref, h.siret ORDER BY h.survenu_le, h.id) AS fin')
            ->get());

        return $this->ok(['data' => $lignes->map(static fn (stdClass $l): array => [
            'etat' => (string) $l->etat,
            'du' => self::iso($l->survenu_le),
            'au' => $l->fin === null ? null : self::iso($l->fin),
            'siret' => $l->siret,
            'apporteur' => [
                'id' => $l->apporteur_id,
                'nom' => $l->apporteur_id === null ? self::INCONNU : 'Apporteur ' . $l->reference_externe,
            ],
        ])->values()->all()]);
    }

    private static function iso(string $date): string
    {
        return CarbonImmutable::parse($date)->utc()->format('Y-m-d\TH:i:s\Z');
    }
}
