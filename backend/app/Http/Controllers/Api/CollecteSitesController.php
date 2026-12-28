<?php

namespace App\Http\Controllers\Api;

use App\Crm\Collecte\Recette\CreationAssistee;
use App\Crm\Collecte\Recette\DetectionAuto;
use App\Crm\Collecte\Recette\RecetteCourante;
use App\Crm\Collecte\ReglagesSite;
use App\Http\Controllers\Concerns\VerrouOptimiste;
use App\Jobs\EssaiRecetteJob;
use App\Jobs\PassageRecetteJob;
use App\Services\Audit\AuditHashChain;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * V1-42 — API des sites de collecte et de leurs réglages.
 *
 *   - Chaque route porte une permission (voir `routes/api.php`) ; en plus, tout changement passe par
 *     `ReglagesSite` (rôle de l'espace : le propriétaire règle, l'opérateur essaie sans régler, le viewer lit).
 *   - Cloisonnement : chaque requête filtre sur l'espace courant ; un site d'un autre espace est « introuvable » (404).
 *   - Rien n'est jamais effacé : archiver = statut `archive`.
 *   - Journal d'audit : réglages et archivage (via `ReglagesSite`), ajout de site et demande d'essai (ici).
 *   - Passage réel : 409 avec motif tant que COLLECTE_SITES_REEL_ENABLED est fermé.
 */
class CollecteSitesController extends ApiController
{
    use VerrouOptimiste;

    private const LIMITE_MAX = 100;

    /** Les champs du formulaire « Réglages ». Sans `statut` : activer ou mettre en pause ne périme pas une saisie. */
    private const CHAMPS_SAISIS = ['nom', 'delai_ms', 'plage_horaire', 'jours', 'plafond_passage', 'respect_robots'];

    /** Au-delà, un essai resté « en cours » est mort (le job s'arrête à 10 minutes). Même durée à l'écran (`OngletEssai.tsx`). */
    private const ESSAI_PERDU_MINUTES = 15;

    private const DOMAINE = '/^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,24}$/D';

    /** Suffixes de réseau interne refusés à l'ajout (`.test` reste permis). */
    private const SUFFIXES_INTERDITS = ['localhost', 'local', 'internal', 'lan', 'home.arpa', 'intranet', 'corp'];

    public function __construct(private readonly ReglagesSite $reglages, private readonly AuditHashChain $audit) {}

    public function index(Request $r): JsonResponse
    {
        $espace = $this->espaceOu403();
        $q = DB::table('collecte_sites')->where('workspace_id', $espace);
        if (! $r->boolean('archives')) {
            $q->where('statut', '<>', 'archive');
        }
        $recherche = trim((string) $r->query('q', ''));
        if ($recherche !== '') {
            // Les jokers du LIKE sont du texte ordinaire (échappés), la casse et les accents de `nom` ne comptent pas.
            $motif = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_substr($recherche, 0, 100)) . '%';
            $q->where(fn ($w) => $w->whereRaw("domaine::text ILIKE ? ESCAPE '!'", [$motif])->orWhereRaw("unaccent(coalesce(nom, '')) ILIKE unaccent(?) ESCAPE '!'", [$motif]));
        }
        $total = (clone $q)->count();
        [$limite, $page] = $this->pagination($r);
        $sites = $q->orderBy('domaine')->offset(($page - 1) * $limite)->limit($limite)
            ->get(['id', 'domaine', 'nom', 'reseau', 'statut', 'cree_le', 'modifie_le']);

        return response()->json(['data' => $sites, 'page' => $page, 'limite' => $limite, 'total' => $total]);
    }

    public function show(string $site): JsonResponse
    {
        $espace = $this->espaceOu403();
        $fiche = $this->fiche($espace, $site);
        abort_if($fiche === null, 404);

        return response()->json(['data' => $fiche]);
    }

    public function store(Request $r): JsonResponse
    {
        $espace = $this->espaceOu403();
        $auteur = $this->auteur($r);
        $domaine = Str::lower(trim((string) $r->input('domaine', '')));
        $nom = $r->input('nom');
        $erreurs = [];
        if (preg_match(self::DOMAINE, $domaine) !== 1 || strlen($domaine) > 253) {
            $erreurs['domaine'] = 'nom de domaine seul attendu (sans http://, sans chemin)';
        }
        if (! isset($erreurs['domaine']) && $this->domaineInterne($domaine)) {
            $erreurs['domaine'] = 'domaine de réseau interne refusé (localhost, local, internal, lan, home.arpa, intranet, corp)';
        }
        if ($nom !== null && (! is_string($nom) || mb_strlen($nom) > 200)) {
            $erreurs['nom'] = 'texte de 200 caractères au plus, ou vide';
        }
        if ($erreurs !== []) {
            return response()->json(['message' => 'Données invalides.', 'erreurs' => $erreurs], 422);
        }

        return DB::transaction(function () use ($espace, $auteur, $domaine, $nom) {
            $role = DB::table('user_workspaces')->where('workspace_id', $espace)->where('user_id', $auteur)
                ->whereNull('revoked_at')->value('role_slug');
            if (! in_array($role, ReglagesSite::ROLES_ECRITURE, true)) {
                return response()->json(['message' => 'Rôle sans droit d\'écriture dans cet espace.'], 403);
            }
            $id = (string) Str::uuid();
            $insere = DB::table('collecte_sites')->insertOrIgnore([
                'id' => $id, 'workspace_id' => $espace, 'domaine' => $domaine, 'nom' => $nom, 'cree_par' => $auteur,
            ]);
            if ($insere === 0) {
                return response()->json(['message' => 'Ce site existe déjà dans cet espace.'], 409);
            }
            $this->audit->record([
                'workspace_id' => $espace,
                'user_id' => $auteur,
                'method' => 'COLLECTE_SITE_AJOUT',
                'path' => 'collecte/sites/' . $id . ' | domaine: ' . $domaine,
                'status' => 201,
                'payload_hash' => hash('sha256', json_encode(['site' => $id, 'domaine' => $domaine], JSON_THROW_ON_ERROR)),
            ]);

            return response()->json(['data' => $this->fiche($espace, $id)], 201);
        });
    }

    public function reglages(Request $r, string $site): JsonResponse
    {
        $espace = $this->espaceOu403();
        $changements = $r->json()->all();
        if ($changements === []) {
            return response()->json(['message' => 'Aucun réglage fourni.'], 422);
        }

        $auteur = $this->auteur($r);
        $resultat = DB::transaction(function () use ($r, $espace, $site, $changements, $auteur): array {
            // Ligne verrouillée : deux enregistrements simultanés ne passent pas tous les deux.
            DB::table('collecte_sites')->where('workspace_id', $espace)->where('id', $site)->lockForUpdate()->first(['id']);
            $actuels = $this->reglages->lire($espace, $site);
            if ($actuels !== null) {
                $this->refuserSiVersionPerimee($r, $this->etatSaisi($actuels));
            }

            return $this->reglages->modifier($espace, $site, $changements, $auteur);
        });

        return $this->repondre($resultat, $espace, $site);
    }

    public function archiver(Request $r, string $site): JsonResponse
    {
        $espace = $this->espaceOu403();

        return $this->repondre($this->reglages->modifier($espace, $site, ['statut' => 'archive'], $this->auteur($r)), $espace, $site);
    }

    /** Sortir de l'archive : l'état d'avant (`ReglagesSite::statutApresArchive`). Réservé au propriétaire, journalisé, comme l'archivage. */
    public function desarchiver(Request $r, string $site): JsonResponse
    {
        $espace = $this->espaceOu403();
        if ($this->siteOu404($espace, $site)->statut !== 'archive') {
            return response()->json(['message' => 'Ce site n’est pas archivé.'], 409);
        }

        return $this->repondre($this->reglages->modifier($espace, $site, ['statut' => ReglagesSite::statutApresArchive($espace, $site)], $this->auteur($r)), $espace, $site);
    }

    public function passages(Request $r, string $site): JsonResponse
    {
        $espace = $this->espaceOu403();
        $this->siteOu404($espace, $site);
        [$limite, $page] = $this->pagination($r);
        $lignes = DB::table('collecte_passages')->where('workspace_id', $espace)->where('site_id', $site)
            ->orderByDesc('debut_le')->orderByDesc('id')->offset(($page - 1) * $limite)->limit($limite)
            ->get(['id', 'systeme', 'recette_version', 'mode', 'moteur', 'declencheur', 'debut_le', 'fin_le', 'issue', 'compteurs', 'motif_arret']);

        return response()->json(['data' => $lignes, 'page' => $page, 'limite' => $limite]);
    }

    /** Demande un passage : `essai` enregistre la demande ; `reel` est refusé (409) tant que l'interrupteur est fermé. */
    public function lancer(Request $r, string $site): JsonResponse
    {
        $espace = $this->espaceOu403();
        $mode = $r->input('mode', 'essai');
        if (! in_array($mode, ['essai', 'reel'], true)) {
            return response()->json(['message' => 'Données invalides.', 'erreurs' => ['mode' => 'essai ou reel']], 422);
        }
        $ligne = $this->siteOu404($espace, $site);
        if ($ligne->statut === 'archive') {
            return response()->json(['message' => 'Passage refusé.', 'motif' => 'site archivé'], 409);
        }
        if ($mode === 'reel') {
            if (! config('collecte.sites_reel_enabled', false)) {
                return response()->json(['message' => 'Passage refusé.', 'motif' => 'la collecte réelle (COLLECTE_SITES_REEL_ENABLED) est fermée'], 409);
            }

            return response()->json(['message' => 'Non disponible.', 'motif' => 'le moteur de passage réel n\'est pas encore branché'], 501);
        }

        $auteur = $this->auteur($r);

        return DB::transaction(function () use ($espace, $site, $auteur) {
            $role = DB::table('user_workspaces')->where('workspace_id', $espace)->where('user_id', $auteur)
                ->whereNull('revoked_at')->value('role_slug');
            if (! in_array($role, ReglagesSite::ROLES_ECRITURE, true)) {
                return response()->json(['message' => 'Rôle sans droit de lancer un passage dans cet espace.'], 403);
            }
            // Un seul essai à la fois, même pour deux personnes : le verrou du site fait attendre la seconde demande. Un essai mort (file
            // arrêtée, processus tué) ne bloque plus après ESSAI_PERDU_MINUTES.
            DB::table('collecte_sites')->where('workspace_id', $espace)->where('id', $site)->lockForUpdate()->first(['id']);
            if (DB::table('collecte_passages')->where('workspace_id', $espace)->where('site_id', $site)->where('mode', 'essai')->where('issue', 'en_cours')
                ->whereRaw('debut_le > now() - make_interval(mins => ?)', [self::ESSAI_PERDU_MINUTES])->exists()) {
                return response()->json(['message' => 'Essai refusé.', 'motif' => 'un essai est déjà en cours sur ce site'], 409);
            }
            $id = (string) Str::uuid();
            DB::table('collecte_passages')->insert([
                'id' => $id, 'workspace_id' => $espace, 'systeme' => 'sites', 'site_id' => $site,
                'mode' => 'essai', 'declencheur' => 'ecran', 'lance_par' => $auteur,
            ]);
            $this->audit->record([
                'workspace_id' => $espace,
                'user_id' => $auteur,
                'method' => 'COLLECTE_SITE_ESSAI',
                'path' => 'collecte/sites/' . $site . '/passages | passage ' . $id . ' (essai)',
                'status' => 202,
                'payload_hash' => hash('sha256', json_encode(['site' => $site, 'passage' => $id, 'mode' => 'essai'], JSON_THROW_ON_ERROR)),
            ]);

            // L'essai part APRÈS le commit : jamais avant que le passage et l'audit soient écrits.
            dispatch((new EssaiRecetteJob($site, null, $id))->pourEspace($espace)->afterCommit());

            return response()->json(['data' => ['id' => $id, 'mode' => 'essai', 'issue' => 'en_cours']], 202);
        });
    }

    /** Dépense Claude du mois civil courant (UTC) : somme de `collecte_recettes.cout_claude_micro`, en micro-unités. */
    public function depenseClaude(): JsonResponse
    {
        $espace = $this->espaceOu403();
        $debut = Carbon::now('UTC')->startOfMonth();
        $parSite = DB::table('collecte_recettes')->where('workspace_id', $espace)
            ->where('cree_le', '>=', $debut->toIso8601String())->where('cree_le', '<', $debut->copy()->addMonth()->toIso8601String())
            ->whereNotNull('cout_claude_micro')
            ->groupBy('site_id')->selectRaw('site_id, SUM(cout_claude_micro)::bigint AS cout_claude_micro')->get();

        return response()->json(['data' => [
            'mois' => $debut->format('Y-m'),
            'unite' => 'micro',
            'total_micro' => (int) $parSite->sum('cout_claude_micro'),
            'par_site' => $parSite->map(fn ($l) => ['site_id' => $l->site_id, 'cout_claude_micro' => (int) $l->cout_claude_micro])->all(),
        ]]);
    }

    /**
     * Les réglages, et ce que l'écran ne doit jamais supposer : l'interrupteur, et pourquoi un essai, une analyse, la création avec Claude ou
     * l'activation est refusé (null : permis). Chaque raison est celle que la route opposerait.
     *
     * @return array<string,mixed>|null
     */
    private function fiche(string $espace, string $site): ?array
    {
        $reglages = $this->reglages->lire($espace, $site);

        return $reglages === null ? null : $reglages + [
            // t3 bis : à renvoyer en `If-Match` avec les réglages ; lue avec les valeurs.
            'version' => $this->jetonDeVersion($this->etatSaisi($reglages)),
            'reel_ouvert' => config('collecte.sites_reel_enabled') === true,
            'essai_refus' => $this->refusEssai($espace, $reglages),
            'analyse_refus' => DetectionAuto::refus((object) $reglages),
            'claude_refus' => CreationAssistee::refus($espace, (object) $reglages),
            'activation_refus' => ReglagesSite::refusActif($espace, $site),
        ];
    }

    /** @param array<string,mixed> $site */
    private function refusEssai(string $espace, array $site): ?string
    {
        $moteur = RecetteCourante::requete($espace, (string) $site['id'])->orderByDesc('version')->value('moteur');

        return match (true) {
            $site['statut'] === 'archive' => 'ce site est archivé',
            $moteur === null => 'ce site n\'a pas encore de recette',
            $moteur !== 'http' => 'cette recette demande un navigateur, et l\'essai ne sait lire que les pages simples',
            default => PassageRecetteJob::refusHoraire((object) $site),
        };
    }

    /** @param array<string,mixed> $res */
    private function repondre(array $res, string $espace, string $site): JsonResponse
    {
        return match ($res['statut']) {
            'modifie', 'inchange' => response()->json(['statut' => $res['statut'], 'data' => $this->fiche($espace, $site), 'audit_id' => $res['audit_id']]),
            'invalide' => response()->json(['message' => 'Réglages invalides.', 'erreurs' => $res['erreurs']], 422),
            'interdit' => response()->json(['message' => 'Réglage interdit pour votre rôle.', 'erreurs' => $res['erreurs']], 403),
            default => response()->json(['message' => 'Site introuvable.'], 404),
        };
    }

    private function domaineInterne(string $domaine): bool
    {
        foreach (self::SUFFIXES_INTERDITS as $suffixe) {
            if ($domaine === $suffixe || str_ends_with($domaine, '.' . $suffixe)) {
                return true;
            }
        }

        return false;
    }

    /**
     * t3 bis — les seuls champs que l'écran enregistre portent la version : une écriture sur le reste de la ligne ne refuse personne.
     *
     * @param  array<string, mixed>  $ligne
     */
    private function etatSaisi(array $ligne): Model
    {
        return (new class extends Model {})->setRawAttributes(array_intersect_key($ligne, array_flip(self::CHAMPS_SAISIS)));
    }

    private function auteur(Request $r): string
    {
        $id = $r->user()?->id;
        abort_if($id === null, 401);

        return (string) $id;
    }

    private function espaceOu403(): string
    {
        $espace = $this->espaceCourantOuNull();
        abort_if($espace === null, 403, 'Aucun espace de travail courant.');

        return $espace;
    }

    private function siteOu404(string $espace, string $site): \stdClass
    {
        $ligne = DB::table('collecte_sites')->where('workspace_id', $espace)->where('id', $site)->first(['id', 'statut']);
        abort_if($ligne === null, 404);

        return $ligne;
    }

    /** @return array{0:int,1:int} */
    private function pagination(Request $r): array
    {
        return [max(1, min(self::LIMITE_MAX, (int) $r->query('limite', 50))), max(1, (int) $r->query('page', 1))];
    }
}
