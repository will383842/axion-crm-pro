<?php

namespace App\Http\Controllers\Api\Crm;

use App\Crm\Console\ConsoleAccess;
use App\Crm\Entreprises\LienConsoleApporteurs;
use App\Crm\Ingest\ReseauAttributionIngest;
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
 * `WorkspaceContext` : la RLS reste entière. Sans droit de lecture dans l'espace du réseau, l'historique est vide, comme s'il n'existait pas. Ni compte, ni agrégat, ni liste par apporteur.
 *
 * Le nom de l'apporteur (ADR V2-61) n'est pas montré ici : le nom affiché est « Apporteur <référence> », ou
 * « apporteur inconnu » tant qu'aucune fiche ne porte exactement la même référence. La référence reçue est toujours
 * rendue telle quelle, quelle que soit sa forme.
 *
 * V3-09 : `lien_console` (adresse dans la console du site) n'est présent que s'il existe ; sinon la clé est absente.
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
        $lien = LienConsoleApporteurs::pour($fiche->siren);
        $plus = $lien === null ? [] : ['lien_console' => $lien];

        $reseau = ConsoleAccess::espaceLisible($this->currentUser($request), ReseauApporteurSynchroController::ESPACE_SLUG);
        if ($reseau === null || $fiche->siren === null) {
            return $this->ok(['data' => []] + $plus);
        }

        // Fin d'une période = état suivant du même apporteur, sur le même établissement. Un SIRET absent d'un côté ou de
        // l'autre vaut pour tous les établissements du SIREN ; deux SIRET différents restent séparés. Ce n'est pas un
        // regroupement (absent ~ A, absent ~ B, mais A ≠ B) : un `LEAD ... PARTITION BY` ne peut pas le dire.
        // À date égale, le rang de l'état départage, puis `id`, ici comme dans le tri final.
        $etats = '{' . implode(',', ReseauAttributionIngest::ETATS) . '}';
        $lignes = WorkspaceContext::run($reseau, fn () => DB::table('reseau_apporteur_historique AS h')
            ->leftJoin('reseau_apporteurs AS a', fn ($j) => $j->on('a.workspace_id', '=', 'h.workspace_id')->on('a.reference_externe', '=', 'h.apporteur_ref'))
            ->where('h.workspace_id', $reseau)
            ->where('h.siren', $fiche->siren)
            ->select(['h.etat', 'h.siret', 'h.survenu_le', 'h.apporteur_ref', 'a.id AS apporteur_id'])
            ->selectRaw(<<<'SQL'
                (SELECT s.survenu_le FROM reseau_apporteur_historique AS s
                 WHERE s.workspace_id = h.workspace_id AND s.siren = h.siren AND s.apporteur_ref = h.apporteur_ref
                   AND (s.siret = h.siret OR s.siret IS NULL OR h.siret IS NULL)
                   AND (s.survenu_le, array_position(?::text[], s.etat), s.id) > (h.survenu_le, array_position(?::text[], h.etat), h.id)
                 ORDER BY s.survenu_le LIMIT 1) AS fin
                SQL, [$etats, $etats])
            ->orderBy('h.survenu_le')->orderByRaw('array_position(?::text[], h.etat)', [$etats])->orderBy('h.id')
            ->get());

        return $this->ok(['data' => $lignes->map(static fn (stdClass $l): array => [
            'etat' => (string) $l->etat,
            'du' => self::iso($l->survenu_le),
            'au' => $l->fin === null ? null : self::iso($l->fin),
            'siret' => $l->siret,
            'apporteur' => [
                'id' => $l->apporteur_id,
                'nom' => $l->apporteur_id === null ? self::INCONNU : 'Apporteur ' . $l->apporteur_ref,
                'reference' => (string) $l->apporteur_ref,
            ],
        ])->values()->all()] + $plus);
    }

    private static function iso(string $date): string
    {
        return CarbonImmutable::parse($date)->utc()->format('Y-m-d\TH:i:s\Z');
    }
}
