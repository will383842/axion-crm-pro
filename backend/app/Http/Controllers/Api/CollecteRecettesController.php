<?php

namespace App\Http\Controllers\Api;

use App\Crm\Collecte\Recette\ValidateurRecette;
use App\Jobs\EssaiRecetteJob;
use App\Services\Audit\AuditHashChain;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * V1-42b — API des recettes d'un site de collecte (2/2 après V1-42).
 *
 *   - Lecture (companies.view) : versions d'un site (sans la définition) et recette courante (la dernière version).
 *   - Import JSON (scraping.config + rôle `owner` de l'espace) : valide par `ValidateurRecette`, AJOUTE une version
 *     (`collecte_recettes` est en ajout seul : rien n'est modifié ni effacé, revenir en arrière = importer l'ancienne
 *     définition) et demande l'essai (jamais de passage réel). Même définition que la dernière version : rien n'est ajouté.
 *   - Cloisonnement : un site d'un autre espace est introuvable (404).
 */
class CollecteRecettesController extends ApiController
{
    private const LIMITE_MAX = 100;

    public function __construct(private readonly AuditHashChain $audit) {}

    public function versions(Request $r, string $site): JsonResponse
    {
        $espace = $this->espaceOu403();
        $this->siteOu404($espace, $site);
        $limite = max(1, min(self::LIMITE_MAX, (int) $r->query('limite', 50)));
        $page = max(1, (int) $r->query('page', 1));
        $lignes = DB::table('collecte_recettes')->where('workspace_id', $espace)->where('site_id', $site)
            ->orderByDesc('version')->offset(($page - 1) * $limite)->limit($limite)
            ->get(['version', 'format', 'moteur', 'etat', 'origine', 'version_parente', 'empreinte', 'cout_claude_micro', 'cree_le']);

        return response()->json(['data' => $lignes, 'page' => $page, 'limite' => $limite]);
    }

    public function courante(string $site): JsonResponse
    {
        $espace = $this->espaceOu403();
        $this->siteOu404($espace, $site);
        $l = DB::table('collecte_recettes')->where('workspace_id', $espace)->where('site_id', $site)->orderByDesc('version')->first();
        abort_if($l === null, 404, 'Aucune recette pour ce site.');

        return response()->json(['data' => $this->presenter($l) + ['definition' => json_decode((string) $l->definition, true)]]);
    }

    public function importer(Request $r, string $site): JsonResponse
    {
        $espace = $this->espaceOu403();
        $auteur = (string) ($r->user()?->id ?? abort(401));
        $ligne = $this->siteOu404($espace, $site);

        $role = DB::table('user_workspaces')->where('workspace_id', $espace)->where('user_id', $auteur)
            ->whereNull('revoked_at')->value('role_slug');
        if ($role !== 'owner') {
            return response()->json(['message' => 'Importer une recette est réservé au propriétaire de l\'espace.'], 403);
        }
        if ($ligne->statut === 'archive') {
            return response()->json(['message' => 'Import refusé.', 'motif' => 'site archivé'], 409);
        }

        $recette = $r->input('recette');
        if (is_string($recette)) {
            $recette = json_decode($recette, true, 64);
        }
        if (! is_array($recette) || array_is_list($recette)) {
            return response()->json(['message' => 'Recette invalide.', 'erreurs' => [['chemin' => 'recette', 'code' => 'json_attendu', 'message' => 'Un objet JSON recette.v2 est attendu.']]], 422);
        }
        $erreurs = (new ValidateurRecette)->valider($recette, (string) $ligne->domaine, (bool) $ligne->clic_autorise);
        if ($erreurs !== []) {
            return response()->json(['message' => 'Recette invalide.', 'erreurs' => $erreurs], 422);
        }
        $json = (string) json_encode($recette, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $empreinte = hash('sha256', $json);

        $res = DB::transaction(function () use ($espace, $site, $auteur, $recette, $json, $empreinte): array {
            // Verrou du site : deux imports parallèles ne se disputent pas le même numéro de version.
            DB::table('collecte_sites')->where('workspace_id', $espace)->where('id', $site)->lockForUpdate()->first(['id']);
            $derniere = DB::table('collecte_recettes')->where('workspace_id', $espace)->where('site_id', $site)->orderByDesc('version')->first();
            if ($derniere !== null && $derniere->empreinte === $empreinte) {
                return ['ligne' => $derniere, 'nouveau' => false];
            }
            $version = $derniere === null ? 1 : (int) $derniere->version + 1;
            DB::table('collecte_recettes')->insert([
                'id' => (string) Str::uuid(), 'workspace_id' => $espace, 'site_id' => $site, 'version' => $version,
                'format' => 'recette.v2', 'definition' => $json, 'empreinte' => $empreinte,
                'moteur' => $recette['moteur'] ?? 'http', 'etat' => 'brouillon', 'origine' => 'ecran',
                'version_parente' => $derniere === null ? null : (int) $derniere->version,
                'cout_claude_micro' => null, 'auteur' => $auteur,
            ]);
            $this->audit->record([
                'workspace_id' => $espace, 'user_id' => $auteur, 'method' => 'COLLECTE_RECETTE_IMPORT',
                'path' => 'collecte/sites/' . $site . ' | recette v' . $version . ' (import)', 'status' => 201,
                'payload_hash' => $empreinte,
            ]);
            $ligne = DB::table('collecte_recettes')->where('workspace_id', $espace)->where('site_id', $site)->where('version', $version)->first();
            dispatch((new EssaiRecetteJob($site, $version))->pourEspace($espace)->afterCommit());

            return ['ligne' => $ligne, 'nouveau' => true];
        });

        if (! $res['nouveau']) {
            return response()->json(['statut' => 'inchange', 'data' => $this->presenter($res['ligne'])], 200);
        }

        return response()->json(['data' => $this->presenter($res['ligne']) + ['essai' => 'demande']], 201);
    }

    /** @return array<string, mixed> */
    private function presenter(\stdClass $l): array
    {
        return [
            'version' => (int) $l->version, 'format' => $l->format, 'moteur' => $l->moteur, 'etat' => $l->etat,
            'origine' => $l->origine, 'version_parente' => $l->version_parente === null ? null : (int) $l->version_parente,
            'empreinte' => $l->empreinte, 'cout_claude_micro' => $l->cout_claude_micro === null ? null : (int) $l->cout_claude_micro,
            'cree_le' => $l->cree_le,
        ];
    }

    private function espaceOu403(): string
    {
        $espace = $this->espaceCourantOuNull();
        abort_if($espace === null, 403, 'Aucun espace de travail courant.');

        return $espace;
    }

    private function siteOu404(string $espace, string $site): \stdClass
    {
        $ligne = DB::table('collecte_sites')->where('workspace_id', $espace)->where('id', $site)->first(['id', 'domaine', 'statut', 'clic_autorise']);
        abort_if($ligne === null, 404);

        return $ligne;
    }
}
