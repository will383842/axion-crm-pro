<?php

namespace App\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * R10 — les coûts d'enrichissement, à l'écran : appels, compté au plafond et réel connu, par mois et par poste (`depenses_claude_jour`, les
 * mêmes colonnes que `crm:enrichissement:rapport`). LECTURE SEULE.
 *
 * La table est COMMUNE à tous les espaces (ni `workspace_id` ni RLS) et l'enrichissement ne porte que sur l'espace business : la dépense n'est
 * rendue qu'à lui. Quelques lignes par jour : aucune lecture des fiches.
 */
class DepensesEnrichissementController extends ApiController
{
    public function index(): JsonResponse
    {
        $slug = DB::table('workspaces')->where('id', app()->bound('workspace.id') ? app('workspace.id') : null)->whereNull('deleted_at')->value('slug');
        abort_unless($slug === (string) config('crm.ingest.business_workspace', 'axion-ia'), 403, 'La dépense d’enrichissement se lit depuis l’espace de prospection.');

        $lignes = DB::table('depenses_claude_jour')
            ->selectRaw("to_char(jour, 'YYYY-MM') AS mois, poste, SUM(appels)::bigint AS appels, SUM(reserve_micro)::bigint AS compte, SUM(reel_micro)::bigint AS reel")
            ->groupByRaw('1, 2')->orderByRaw('1 DESC, 2')->get()
            ->map(static fn (object $l): array => ['mois' => (string) $l->mois, 'poste' => (string) $l->poste, 'appels' => (int) $l->appels, 'compte_micro' => (int) $l->compte, 'reel_micro' => (int) $l->reel]);

        return $this->ok(['data' => [
            'unite' => 'micro',
            'total' => ['appels' => (int) $lignes->sum('appels'), 'compte_micro' => (int) $lignes->sum('compte_micro'), 'reel_micro' => (int) $lignes->sum('reel_micro')],
            'lignes' => $lignes->all(),
        ]]);
    }
}
