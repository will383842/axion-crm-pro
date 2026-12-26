<?php

namespace App\Http\Controllers\Api;

use App\Crm\Collecte\Recette\RecetteCourante;
use App\Crm\Collecte\Recette\ValidateurRecette;
use App\Crm\Collecte\ReglagesSite;
use App\Services\Audit\AuditHashChain;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * V1-44 — recette courante, versions et import d'une recette par l'écran.
 *
 *   - Lecture : `companies.view`. Import : `scraping.config` ET rôle d'écriture de l'espace (comme l'ajout d'un site).
 *   - Cloisonnement : chaque requête filtre sur l'espace courant ; un site d'un autre espace est « introuvable » (404).
 *   - Ajout seul : un import crée la version suivante (origine `ecran`, état initial `brouillon`), rien n'est modifié ni effacé.
 *   - m3 : un en-tête `Idempotency-Key` rejoué avec la même recette ne crée pas de seconde version.
 *   - Contrôle à l'import : validation complète par `ValidateurRecette` (définition, domaine ENREGISTRÉ du site, clic autorisé
 *     du site). Refus = 422 avec `erreurs` = {chemin: message}. Le site et le rôle sont vérifiés avant (404, 403, 409).
 */
class CollecteRecettesController extends ApiController
{
    public function __construct(private readonly AuditHashChain $audit) {}

    public function courante(string $site): JsonResponse
    {
        $espace = $this->espaceOu403();
        $this->siteOu404($espace, $site);
        $ligne = RecetteCourante::requete($espace, $site)
            ->where('etat', '<>', 'retiree')->orderByDesc('version')->first();

        return response()->json(['data' => $ligne === null ? null : $this->recette($ligne)]);
    }

    public function versions(string $site): JsonResponse
    {
        $espace = $this->espaceOu403();
        $this->siteOu404($espace, $site);
        $lignes = DB::table('collecte_recettes')->where('workspace_id', $espace)->where('site_id', $site)
            ->orderByDesc('version')->limit(200)
            ->get(['version', 'etat', 'moteur', 'origine', 'auteur', 'cree_le', 'cout_claude_micro']);

        $noms = $this->nomsDesAuteurs($lignes->pluck('auteur')->all());

        return response()->json(['data' => $lignes->map(fn ($l) => [
            'version' => (int) $l->version, 'etat' => $l->etat, 'moteur' => $l->moteur, 'origine' => $l->origine,
            'auteur' => $noms[$l->auteur] ?? $l->auteur, 'cree_le' => $l->cree_le,
            'cout_claude_micro' => $l->cout_claude_micro === null ? null : (int) $l->cout_claude_micro,
        ])->all()]);
    }

    public function importer(Request $r, string $site): JsonResponse
    {
        $espace = $this->espaceOu403();
        $auteur = $r->user()?->id;
        abort_if($auteur === null, 401);
        $auteur = (string) $auteur;
        $definition = $r->input('definition');
        $cle = $r->header('Idempotency-Key');
        $cle = is_string($cle) && preg_match('/^[A-Za-z0-9._-]{8,64}$/D', $cle) === 1 ? 'collecte:recette-cle:' . $site . ':' . $cle : null;

        return DB::transaction(function () use ($espace, $site, $auteur, $definition, $cle) {
            $ligne = DB::table('collecte_sites')->where('workspace_id', $espace)->where('id', $site)->lockForUpdate()->first(['id', 'statut', 'domaine', 'clic_autorise']);
            abort_if($ligne === null, 404);
            $role = DB::table('user_workspaces')->where('workspace_id', $espace)->where('user_id', $auteur)
                ->whereNull('revoked_at')->value('role_slug');
            if (! in_array($role, ReglagesSite::ROLES_ECRITURE, true) || $role === 'operator') {
                return response()->json(['message' => 'Rôle sans droit d\'importer une recette dans cet espace.'], 403);
            }
            if ($ligne->statut === 'archive') {
                return response()->json(['message' => 'Import refusé.', 'motif' => 'site archivé'], 409);
            }
            $erreurs = $this->erreursDefinition($definition, (string) $ligne->domaine, (bool) $ligne->clic_autorise);
            if ($erreurs !== []) {
                return response()->json(['message' => 'Données invalides.', 'erreurs' => $erreurs], 422);
            }
            /** @var array<string,mixed> $definition */
            $json = json_encode($definition, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            // Même clé, même recette (double clic, reprise après une réponse perdue) : la version déjà créée est rendue. Le verrou du site fait
            // attendre le second envoi ; une clé notée par une transaction annulée ne trouve pas sa ligne et ne compte pas.
            $deja = $cle === null ? null : DB::table('collecte_recettes')->where('workspace_id', $espace)->where('site_id', $site)
                ->where('id', Cache::get($cle))->where('empreinte', hash('sha256', $json))->first();
            if ($deja !== null) {
                return response()->json(['data' => $this->recette($deja)]);
            }
            $id = (string) Str::uuid();
            $cle !== null && Cache::put($cle, $id, 86400);
            $parente = DB::table('collecte_recettes')->where('workspace_id', $espace)->where('site_id', $site)->max('version');
            $version = ((int) $parente) + 1;
            DB::table('collecte_recettes')->insert([
                'id' => $id, 'workspace_id' => $espace, 'site_id' => $site, 'version' => $version,
                'definition' => $json, 'empreinte' => hash('sha256', $json), 'moteur' => $definition['moteur'] ?? 'http',
                'origine' => 'ecran', 'version_parente' => $parente === null ? null : (int) $parente, 'auteur' => $auteur,
            ]);
            $this->audit->record([
                'workspace_id' => $espace,
                'user_id' => $auteur,
                'method' => 'COLLECTE_RECETTE_IMPORT',
                'path' => 'collecte/sites/' . $site . '/recettes | version ' . $version,
                'status' => 201,
                'payload_hash' => hash('sha256', json_encode(['site' => $site, 'version' => $version, 'empreinte' => hash('sha256', $json)], JSON_THROW_ON_ERROR)),
            ]);
            /** @var \stdClass $cree la ligne vient d'être insérée dans la même transaction */
            $cree = DB::table('collecte_recettes')->where('site_id', $site)->where('version', $version)->first();

            return response()->json(['data' => $this->recette($cree)], 201);
        });
    }

    /**
     * Le nom à montrer pour chaque auteur qui est un compte ; un auteur en texte libre (import, développeur) reste tel quel.
     *
     * @param  array<int, mixed>  $auteurs
     * @return array<string, string> auteur => nom
     */
    private function nomsDesAuteurs(array $auteurs): array
    {
        $comptes = [];
        foreach ($auteurs as $auteur) {
            $id = Str::afterLast((string) $auteur, ':');
            Str::isUuid($id) && $comptes[(string) $auteur] = $id;
        }
        // Un compte fermé garde son nom : c'est lui qui a écrit cette version.
        $noms = DB::table('users')->whereIn('id', array_unique($comptes))->get(['id', 'name', 'deleted_at'])
            ->mapWithKeys(fn (\stdClass $u): array => [(string) $u->id => $u->name . ($u->deleted_at === null ? '' : ' (compte fermé)')]);
        foreach ($comptes as $auteur => $id) {
            $comptes[$auteur] = match (true) {
                str_starts_with($auteur, RecetteCourante::PROPOSITION) => 'Claude, demandé par ',
                str_starts_with($auteur, RecetteCourante::VALIDEE) => 'Claude, validé par ',
                default => '',
            } . ($noms[$id] ?? 'Compte inconnu');
        }

        return $comptes;
    }

    /** @return array<string,string> {chemin: message} ; vide = valide */
    private function erreursDefinition(mixed $d, string $domaine, bool $clic): array
    {
        if (! is_array($d) || $d === [] || array_is_list($d)) {
            return ['definition' => 'objet JSON attendu'];
        }
        $erreurs = [];
        foreach ((new ValidateurRecette)->valider($d, $domaine, $clic) as $e) {
            $erreurs[$e['chemin'] === '' ? 'definition' : $e['chemin']] ??= $e['message'];
        }

        return $erreurs;
    }

    /** @return array<string,mixed> */
    private function recette(\stdClass $l): array
    {
        return [
            'id' => $l->id, 'version' => (int) $l->version, 'etat' => $l->etat, 'moteur' => $l->moteur, 'origine' => $l->origine,
            'definition' => json_decode((string) $l->definition, true, 512, JSON_THROW_ON_ERROR), 'cree_le' => $l->cree_le,
        ];
    }

    private function espaceOu403(): string
    {
        $espace = $this->espaceCourantOuNull();
        abort_if($espace === null, 403, 'Aucun espace de travail courant.');

        return $espace;
    }

    private function siteOu404(string $espace, string $site): void
    {
        abort_if(! DB::table('collecte_sites')->where('workspace_id', $espace)->where('id', $site)->exists(), 404);
    }
}
