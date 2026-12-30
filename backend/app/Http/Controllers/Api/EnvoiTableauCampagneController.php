<?php

namespace App\Http\Controllers\Api;

use App\Envoi\Campagnes\ExportDestinataires;
use App\Envoi\Campagnes\LectureCampagnes;
use App\Envoi\Campagnes\SelectionRefusee;
use App\Envoi\Campagnes\SuiviFamille;
use App\Envoi\Exceptions\CampagneRefusee;
use App\Support\AuditLogger;
use App\Support\CelluleCsv;
use App\Support\PlafondExport;
use App\Support\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/** Tableau d'une campagne : passages, nouvelles entreprises, journal, export des destinataires (contrat campagnes.yaml). Lecture seule. */
class EnvoiTableauCampagneController extends ApiController
{
    public function passages(string $id, SuiviFamille $suivi): JsonResponse
    {
        return $this->proteger(fn (): JsonResponse => response()->json(['data' => $suivi->passages($this->espace(), $id)]));
    }

    public function journal(string $id, SuiviFamille $suivi): JsonResponse
    {
        return $this->proteger(fn (): JsonResponse => response()->json(['data' => $suivi->journal($this->espace(), $id)]));
    }

    public function nouveaux(string $id, SuiviFamille $suivi): JsonResponse
    {
        return $this->proteger(function () use ($id, $suivi): JsonResponse {
            try {
                return response()->json($suivi->nouveaux($this->espace(), $id));
            } catch (SelectionRefusee $e) {
                return response()->json(['error' => $e->motif, 'message' => $e->getMessage()], 409);
            }
        });
    }

    /** CSV des destinataires : `data.export` et `contacts.view_pii` (route), mêmes oppositions que les autres exports, inscrit au journal. */
    public function exporter(string $id, LectureCampagnes $lecture, ExportDestinataires $export): Response
    {
        return $this->proteger(function () use ($id, $lecture, $export): Response {
            $ws = $this->espace();
            $lecture->existe($ws, $id);
            $rendu = $export->lignes($ws, $id, PlafondExport::lignes());
            WorkspaceContext::run($ws, fn () => AuditLogger::log('envoi.campagne.export', ['workspace_id' => $ws, 'resource_type' => 'envoi_campagne',
                'resource_id' => $id, 'lignes' => count($rendu['lignes']), 'lignes_exclues' => $rendu['exclues']]));

            return response()->streamDownload(function () use ($rendu): void {
                $sortie = fopen('php://output', 'w');
                if ($sortie === false) {
                    throw new \RuntimeException('Export CSV : impossible d’ouvrir la sortie.');
                }
                fwrite($sortie, "\xEF\xBB\xBF");
                fputcsv($sortie, ExportDestinataires::ENTETE, ';', '"', '');
                foreach ($rendu['lignes'] as $ligne) {
                    fputcsv($sortie, CelluleCsv::ligne($ligne), ';', '"', ''); // sans caractère d'échappement : « \\" » fermerait la cellule dans un tableur
                }
                if ($rendu['tronque']) {
                    PlafondExport::ecrireAvertissement($sortie, count(ExportDestinataires::ENTETE));
                }
                fclose($sortie);
            }, 'destinataires-campagne.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'no-store',
                'X-Lignes-Exclues' => (string) $rendu['exclues'], 'X-Adresses-Non-Verifiees' => (string) $rendu['retenues']] + PlafondExport::entetes());
        });
    }

    /**
     * @template T of Response
     *
     * @param  \Closure(): T  $f
     * @return T|JsonResponse
     */
    private function proteger(\Closure $f): Response
    {
        try {
            return $f();
        } catch (CampagneRefusee $e) {
            return response()->json(['error' => $e->codeErreur, 'message' => $e->getMessage()], $e->getCode());
        }
    }

    private function espace(): string
    {
        return (string) WorkspaceContext::current();
    }
}
