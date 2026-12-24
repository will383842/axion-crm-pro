<?php

namespace App\Http\Controllers\Api;

use App\Crm\Collecte\LancementCollecte;
use App\Crm\Collecte\RegistreCollectes;
use App\Crm\Collecte\VueSystemes;
use App\Crm\Console\TracesCollecte;
use App\Jobs\LancerCollecteJob;
use App\Services\Audit\AuditHashChain;
use App\Support\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * V1-27 — API « Collecte » : lecture, et lancement borné (V3-12) des systèmes du registre et de leurs passages (espace courant seulement).
 * Aucun lancement ici : le bouton « Lancer » de l'écran reste inactif tant que le lancement n'est pas sûr.
 */
class CollecteController extends ApiController
{
    public function systemes(VueSystemes $vue): JsonResponse
    {
        $espace = WorkspaceContext::current();
        if ($espace === null || $espace === '') {
            // Aucun espace actif : réponse vide et honnête, jamais une erreur 500.
            return response()->json(['data' => [], 'menu' => ['systemes' => 0, 'en_marche' => 0, 'anomalies' => 0, 'fermes' => 0]]);
        }

        $reponse = $vue->systemes($espace);
        $traces = TracesCollecte::parSysteme($espace);
        $reponse['data'] = array_map(
            // La date du journal des actions, pour les imports d'avant le journal des passages ; `null` : on ne sait pas.
            static fn (array $systeme): array => $systeme + ['derniere_trace_le' => $traces[$systeme['cle']] ?? null],
            $reponse['data'],
        );

        return response()->json($reponse);
    }

    public function passages(VueSystemes $vue, string $cle): JsonResponse
    {
        if (! RegistreCollectes::existe($cle)) {
            return response()->json(['error' => 'systeme_inconnu', 'message' => 'Système de collecte inconnu.'], 404);
        }

        $espace = WorkspaceContext::current();
        if ($espace === null || $espace === '') {
            return response()->json(['data' => []]);
        }

        return response()->json([
            'data' => $vue->passages($espace, $cle),
            'lancements' => LancementCollecte::duSysteme($cle),
            'en_cours' => LancementCollecte::enCours($espace, $cle),
        ]);
    }

    /** V3-12 — met en file UNE collecte de la liste blanche. L'identifiant reçu n'est jamais exécuté tel quel. */
    public function lancer(Request $r, AuditHashChain $audit, string $cle): JsonResponse
    {
        if (! RegistreCollectes::existe($cle)) {
            return response()->json(['error' => 'systeme_inconnu', 'message' => 'Système de collecte inconnu.'], 404);
        }
        $espace = WorkspaceContext::current();
        abort_if($espace === null || $espace === '', 403, 'Aucun espace de travail courant.');
        $auteur = (string) $r->user()?->id;

        $collecte = $r->input('collecte');
        if (! is_string($collecte) || (LancementCollecte::LISTE[$collecte]['systeme'] ?? null) !== $cle) {
            return response()->json(['message' => 'Cette collecte ne peut pas être lancée depuis l’écran.'], 422);
        }
        if (LancementCollecte::refus($collecte) !== null) {
            return response()->json(['message' => 'Cette collecte est éteinte par son interrupteur.', 'motif' => 'interrupteur_ferme'], 409);
        }

        $dejaEnCours = response()->json(['message' => 'Un passage est déjà en cours pour ce système.', 'motif' => 'deja_en_cours'], 409);
        $verrou = Cache::lock('collecte:lancer:' . $espace . ':' . $cle, 10);
        if (! $verrou->get()) {
            return $dejaEnCours;
        }
        try {
            if (LancementCollecte::enCours($espace, $cle)) {
                return $dejaEnCours;
            }
            $id = (string) Str::uuid();
            DB::transaction(function () use ($id, $espace, $cle, $collecte, $auteur, $audit): void {
                // Un passage de l'écran resté ouvert au-delà du verrou est clos (jamais supprimé).
                DB::table('collecte_passages')->where('workspace_id', $espace)->where('systeme', $cle)
                    ->where('declencheur', 'ecran')->where('issue', 'en_cours')
                    ->update(['fin_le' => DB::raw('GREATEST(now(), debut_le)'), 'issue' => 'echec', 'motif_arret' => 'job_interrompu']);
                DB::table('collecte_passages')->insert([
                    'id' => $id, 'workspace_id' => $espace, 'systeme' => $cle, 'mode' => 'reel', 'declencheur' => 'ecran',
                    'lance_par' => $auteur, 'debut_le' => now()->toIso8601String(),
                    'compteurs' => json_encode(['duree_max_s' => LancementCollecte::DUREE_MAX_S], JSON_THROW_ON_ERROR),
                ]);
                $audit->record([
                    'workspace_id' => $espace, 'user_id' => $auteur, 'method' => 'COLLECTE_LANCEE',
                    'path' => 'collecte/systemes/' . $cle . '/lancer | ' . $collecte, 'status' => 202,
                    'payload_hash' => hash('sha256', json_encode(['passage' => $id, 'collecte' => $collecte], JSON_THROW_ON_ERROR)),
                ]);
            });
            dispatch((new LancerCollecteJob($id, $collecte))->pourEspace($espace));
        } finally {
            $verrou->release();
        }
        Cache::forget('collecte:vue:' . $espace);

        return response()->json(['data' => ['id' => $id, 'duree_max_s' => LancementCollecte::DUREE_MAX_S]], 202);
    }
}
