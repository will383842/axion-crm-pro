<?php

namespace App\Http\Controllers\Api;

use App\Crm\Claude\ErreurClaude;
use App\Crm\Collecte\Moteur\LecturesDuJour;
use App\Crm\Collecte\Recette\CreationAssistee;
use App\Crm\Collecte\Recette\DetectionAuto;
use App\Crm\Collecte\Recette\ErreurCreation;
use App\Crm\Collecte\Recette\RecetteCourante;
use App\Crm\Collecte\Recette\ReparationAssistee;
use App\Crm\Presse\LecturePageAccueil;
use App\Jobs\EssaiRecetteJob;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * V1-43 — aides à la création d'une recette pour un site de collecte.
 *
 *   - V1-43b : analyse automatique (robots.txt, sitemaps, JSON-LD, liens en clair, brouillon). Permission
 *     `scraping.run`, réponse en nombres seulement ; lectures par le moteur (anti-SSRF, robots, rythme du site).
 *   - V1-43c : création assistée par Claude (page réduite et masquée, JSON validé, essai automatique). Permission
 *     `scraping.config` ; plafond de dépense « recettes » atteint = 409.
 *   - Cloisonnement : le site est cherché dans l'espace courant ; un site d'un autre espace est « introuvable » (404).
 */
class CollecteAssistanceController extends ApiController
{
    public function analyser(string $site, DetectionAuto $detection): JsonResponse
    {
        $ligne = $this->site($site);
        if (($motif = DetectionAuto::refus($ligne)) !== null) {
            return response()->json(['message' => 'Analyse refusée.', 'motif' => $motif], 409);
        }

        $espace = (string) $ligne->workspace_id;
        try {
            // Une seule lecture à la fois par site, au compte du jour du site (plafond_jour).
            $rapport = LecturesDuJour::sous((string) $ligne->id, function () use ($detection, $ligne, $espace): array {
                $requetes = 0;
                try {
                    return $detection->analyser(
                        (string) $ligne->domaine,
                        EssaiRecetteJob::reglagesDuRythme($ligne),
                        null,
                        null,
                        LecturesDuJour::faits($espace, (string) $ligne->id),
                        $requetes,
                    );
                } finally {
                    LecturesDuJour::compter((string) $ligne->id, (int) $requetes);
                }
            });
        } catch (LockTimeoutException) {
            return response()->json(['message' => 'Analyse refusée.', 'motif' => 'une lecture est déjà en cours pour ce site'], 409);
        }

        return response()->json(['data' => $rapport]);
    }

    public function creer(Request $r, string $site, CreationAssistee $assistee): JsonResponse
    {
        $ligne = $this->site($site);
        $url = $r->input('url');
        if (! is_string($url) || strlen($url) > 2000 || ! LecturePageAccueil::urlValide($url)) {
            return response()->json(['message' => 'Données invalides.', 'erreurs' => ['url' => 'adresse http(s) d\'une page d\'exemple du site attendue']], 422);
        }
        if (($motif = CreationAssistee::refus((string) $ligne->workspace_id, $ligne)) !== null) {
            return response()->json(['message' => 'Création refusée.', 'motif' => $motif], 409);
        }
        $auteur = $r->user()?->id;
        abort_if($auteur === null, 401);

        try {
            return response()->json(['data' => $assistee->creer((string) $ligne->workspace_id, $ligne, $url, (string) $auteur)], 201);
        } catch (ErreurCreation $e) {
            return response()->json(['message' => 'Recette refusée.', 'motif' => $e->motif, 'erreurs' => $e->erreurs], 422);
        } catch (LockTimeoutException) {
            return response()->json(['message' => 'Création refusée.', 'motif' => 'une création ou une lecture est déjà en cours'], 409);
        } catch (ErreurClaude $e) {
            return $this->erreurClaude($e, 'Création refusée.');
        }
    }

    /** V2-16b : état de la réparation d'une recette (lecture seule, aucun appel). */
    public function reparation(string $recette): JsonResponse
    {
        [$ligne, $site] = $this->recetteEtSite($recette);
        $espace = (string) $ligne->workspace_id;
        $motif = ReparationAssistee::motifInactif($espace, $site, $ligne);
        $proposition = ReparationAssistee::proposition($espace, (string) $site->id, (int) $ligne->version);

        return response()->json(['data' => [
            'disponible' => $motif === null,
            'motif' => $motif,
            'a_reparer' => DB::table('collecte_passages')->where('workspace_id', $espace)->where('site_id', $site->id)
                ->where('recette_version', $ligne->version)->where('mode', 'reel')->where('issue', 'arrete_recette_cassee')->exists(),
            'depense_micro' => CreationAssistee::depenseDuMois($espace),
            'plafond_micro' => CreationAssistee::plafondMicro(),
            'proposition' => $proposition === null ? null
                : $proposition + ['champs' => ReparationAssistee::champsMesures($proposition, $site->remplissage_reference)],
        ]]);
    }

    public function reparer(Request $r, string $recette, ReparationAssistee $reparation): JsonResponse
    {
        [$ligne, $site] = $this->recetteEtSite($recette);
        $reference = $r->input('url_reference');
        $actuelles = $r->input('urls_actuelles');
        $urls = is_array($actuelles) && array_is_list($actuelles) && count($actuelles) === 2 ? [$reference, ...$actuelles] : [];
        $valides = array_filter($urls, static fn ($u): bool => is_string($u) && strlen($u) <= 2000 && LecturePageAccueil::urlValide($u));
        if (count($valides) !== 3 || count(array_unique($valides)) !== 3) {
            return response()->json(['message' => 'Données invalides.', 'erreurs' => ['urls' => 'trois adresses différentes du site attendues : 1 fiche de référence et 2 fiches actuelles']], 422);
        }
        $espace = (string) $ligne->workspace_id;
        $motif = ReparationAssistee::motifInactif($espace, $site, $ligne);
        if ($motif !== null) {
            return response()->json(['message' => 'Réparation refusée.', 'motif' => $motif], 409);
        }
        $auteur = $r->user()?->id;
        abort_if($auteur === null, 401);

        try {
            /** @var array{0: string, 1: string, 2: string} $urls */
            $r = $reparation->reparer($espace, $site, $ligne, $urls, (string) $auteur);

            // Second clic : 200, la proposition déjà faite ; 202, la réparation tourne encore. Jamais une erreur, jamais un second appel payant.
            return response()->json(['data' => $r], $r['deja'] === false ? 201 : ($r['version'] === null ? 202 : 200));
        } catch (ErreurCreation $e) {
            return response()->json(['message' => 'Réparation refusée.', 'motif' => $e->motif, 'erreurs' => $e->erreurs], 422);
        } catch (LockTimeoutException) {
            return response()->json(['message' => 'Réparation refusée.', 'motif' => 'une création ou une lecture est déjà en cours'], 409);
        } catch (ErreurClaude $e) {
            return $this->erreurClaude($e, 'Réparation refusée.');
        }
    }

    /** V2-16b : validation HUMAINE d'une proposition essayée avec succès. */
    public function validerReparation(Request $r, string $recette, ReparationAssistee $reparation): JsonResponse
    {
        [$ligne, $site] = $this->recetteEtSite($recette);
        $version = $r->input('version');
        if (! is_int($version) || $version < 1) {
            return response()->json(['message' => 'Données invalides.', 'erreurs' => ['version' => 'numéro de la version proposée attendu']], 422);
        }
        if ($site->statut === 'archive') {
            return response()->json(['message' => 'Validation refusée.', 'motif' => 'site archivé'], 409);
        }
        $auteur = $r->user()?->id;
        abort_if($auteur === null, 401);
        $res = $reparation->valider((string) $ligne->workspace_id, (string) $site->id, (int) $ligne->version, $version, (string) $auteur);

        return is_int($res)
            ? response()->json(['data' => ['version' => $res]], 201)
            : response()->json(['message' => 'Validation refusée.', 'motif' => $res], 409);
    }

    private function erreurClaude(ErreurClaude $e, string $refus): JsonResponse
    {
        return match ($e->type) {
            ErreurClaude::BUDGET => response()->json(['message' => $refus, 'motif' => 'plafond de dépense Claude atteint'], 409),
            ErreurClaude::PAYANT_INACTIF => response()->json(['message' => $refus, 'motif' => 'enrichissement payant désactivé'], 409),
            ErreurClaude::SORTIE_INVALIDE => response()->json(['message' => 'Recette refusée.', 'motif' => 'réponse de Claude invalide'], 422),
            ErreurClaude::PAUSE => response()->json(['message' => 'Claude est surchargé, réessayer plus tard.'], 429),
            ErreurClaude::AUCUNE_CLE, ErreurClaude::TOUTES_EPUISEES => response()->json(['message' => 'Claude indisponible.', 'motif' => 'aucune clé utilisable'], 503),
            default => response()->json(['message' => 'Claude injoignable.'], 502),
        };
    }

    /** @return array{0: \stdClass, 1: \stdClass} la recette et son site, dans l'espace courant (sinon 404) */
    private function recetteEtSite(string $recette): array
    {
        $espace = $this->espaceCourantOuNull();
        abort_if($espace === null, 403, 'Aucun espace de travail courant.');
        $ligne = DB::table('collecte_recettes')->where('workspace_id', $espace)->where('id', $recette)->first();
        abort_if($ligne === null || RecetteCourante::estProposition($ligne->auteur), 404);

        return [$ligne, $this->site((string) $ligne->site_id)];
    }

    private function site(string $site): \stdClass
    {
        $espace = $this->espaceCourantOuNull();
        abort_if($espace === null, 403, 'Aucun espace de travail courant.');
        $ligne = DB::table('collecte_sites')->where('workspace_id', $espace)->where('id', $site)->first();
        abort_if($ligne === null, 404);

        return $ligne;
    }
}
