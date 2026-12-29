<?php

namespace App\Http\Controllers\Api\Crm;

use App\Crm\Journal\LectureJournal;
use App\Support\MasquageCoordonnees;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** CRM v2 · L8-04 — `GET /api/v1/crm/journal` (permission `audit.view`, posée sur la route). */
class JournalController extends ConsoleController
{
    public function index(Request $request, LectureJournal $lecture): JsonResponse
    {
        $d = $request->validate([
            'avant' => ['nullable', 'string', 'max:200'],
            'par_page' => ['nullable', 'integer', 'min:1', 'max:' . LectureJournal::PAR_PAGE_MAX],
            'acteur' => ['nullable', 'uuid'],
            // La forme des codes écrits au journal : `objet.geste`.
            'action' => ['nullable', 'string', 'max:100', 'regex:/^[a-z0-9_]+(\.[a-z0-9_]+)*$/D'],
            'ressource' => ['nullable', 'string', 'max:160'],
            'du' => ['nullable', 'date_format:Y-m-d'],
            'au' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $r = $lecture->page(
            $this->businessWorkspace($request),
            array_intersect_key($d, array_flip(['acteur', 'action', 'ressource', 'du', 'au'])),
            $d['avant'] ?? null,
            (int) ($d['par_page'] ?? 50),
            MasquageCoordonnees::requis(),
        );

        return response()->json($r);
    }
}
