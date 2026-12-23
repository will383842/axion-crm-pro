<?php

namespace App\Http\Controllers\Api;

use App\Crm\CollecteGithub\Catalogue;
use App\Crm\CollecteGithub\ClientGithub;
use App\Crm\CollecteGithub\ErreurGithub;
use App\Models\User;
use App\Services\Audit\AuditHashChain;
use App\Services\Auth\ConfirmationForte;
use App\Support\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * V4-18 — collectes GitHub Actions depuis l'écran Collecte. PROPRIÉTAIRE seul, confirmation forte, interrupteur
 * éteint par défaut, une collecte à la fois par groupe, chaque lancement au journal. Module séparé des
 * collectes qui tournent sur le serveur (V3-12).
 */
class CollecteGithubController extends ApiController
{
    /** Délai pendant lequel un run tout juste demandé peut ne pas encore apparaître chez GitHub. */
    private const RETENUE_S = 120;

    private const INDISPONIBLE = [
        'eteint' => 'Lancement éteint : l’interrupteur COLLECTE_GITHUB_ACTIF n’est pas ouvert sur le serveur.',
        'jeton_absent' => 'Aucun jeton : la variable COLLECTE_GITHUB_JETON n’est pas renseignée sur le serveur.',
    ];

    public function __construct(private readonly ClientGithub $github) {}

    public function index(Request $r): JsonResponse
    {
        $this->proprietaireOu403($r);
        $motif = $this->motifIndisponible();
        $echec = null;
        $data = [];
        foreach (Catalogue::tout() as $cle => $c) {
            $runs = [];
            // Après un premier échec, inutile de répéter le même appel pour chaque collecte.
            if ($motif === null && $echec === null) {
                try {
                    $runs = $this->github->derniersRuns($cle);
                } catch (ErreurGithub $e) {
                    $echec = ['code' => $e->codeErreur, 'message' => $e->getMessage()];
                }
            }
            unset($c['groupe']);
            $data[] = ['cle' => $cle] + $c + ['runs' => $runs, 'erreur' => $echec];
        }

        return response()->json([
            'disponible' => $motif === null, 'motif' => $motif,
            'explication' => $motif === null ? null : self::INDISPONIBLE[$motif],
            'data' => $data,
        ]);
    }

    public function lancer(Request $r, string $cle, ConfirmationForte $confirmation, AuditHashChain $audit): JsonResponse
    {
        [$user, $espace] = $this->proprietaireOu403($r);
        $collecte = Catalogue::trouver($cle);
        if ($collecte === null) {
            return $this->refus('collecte_inconnue', 'Cette collecte n’est pas dans la liste autorisée.', 404);
        }
        $motif = $this->motifIndisponible();
        if ($motif !== null) {
            return $this->refus($motif, self::INDISPONIBLE[$motif], 409);
        }
        $recus = $r->input('parametres', []);
        $enTrop = array_diff(array_keys($r->all()), ['parametres']);
        if ($enTrop !== [] || ! is_array($recus)) {
            return $this->refus('parametres_invalides', 'Seul « parametres » est accepté (la branche est toujours main).', 422);
        }
        ['entrees' => $entrees, 'erreurs' => $erreurs] = Catalogue::valider($collecte, $recus);
        if ($erreurs !== []) {
            return response()->json(['error' => 'parametres_invalides', 'message' => 'Paramètres refusés.', 'erreurs' => $erreurs], 422);
        }
        $refus = $confirmation->exiger($r, $user, 'collecte.github.confirmation', ['collecte' => $cle]);
        if ($refus !== null) {
            return $refus;
        }
        if (Catalogue::exigeConfirmer($cle) && ($entrees['mode'] ?? null) === 'apply') {
            $entrees['confirmer'] = 'OUI';
        }

        $retenue = 'collecte-github:retenue:' . $collecte['groupe'];
        $verrou = Cache::lock('collecte-github:verrou:' . $collecte['groupe'], 90);
        if (! $verrou->get()) {
            return $this->dejaEnCours();
        }
        try {
            if (Cache::has($retenue)) {
                return $this->dejaEnCours();
            }
            foreach (Catalogue::tout() as $autre => $c) {
                if ($c['groupe'] !== $collecte['groupe']) {
                    continue;
                }
                foreach ($this->github->derniersRuns($autre) as $run) {
                    if ($run['statut'] !== 'completed') {
                        return $this->dejaEnCours();
                    }
                }
            }
            $contexte = ['workspace_id' => $espace, 'resource_type' => 'collecte_github', 'resource_id' => $cle, 'parametres' => $entrees];
            // Journal chaîné AVANT l'appel, et strict : s'il échoue, rien ne part.
            $chemin = 'collecte/github/' . $cle . '/lancer';
            $audit->record([
                'workspace_id' => $espace, 'user_id' => (string) $user->id, 'method' => 'COLLECTE_GITHUB_LANCEMENT', 'path' => $chemin,
                'status' => 202, 'payload_hash' => hash('sha256', json_encode($entrees, JSON_THROW_ON_ERROR)),
            ]);
            AuditLogger::log('collecte.github.lancement_demande', $contexte);
            try {
                $this->github->lancer($cle, $entrees);
            } catch (ErreurGithub $e) {
                if ($e->issueInconnue()) {
                    Cache::put($retenue, true, self::RETENUE_S);
                }
                AuditLogger::log('collecte.github.lancement_echec', $contexte + ['motif' => $e->codeErreur]);

                throw $e;
            }
            Cache::put($retenue, true, self::RETENUE_S);
            AuditLogger::log('collecte.github.lancement_accepte', $contexte);

            return response()->json(['data' => ['cle' => $cle, 'branche' => ClientGithub::BRANCHE]], 202);
        } catch (ErreurGithub $e) {
            // Jamais 401 ni 403 vers l'écran : ces statuts parlent de LA SESSION de la personne.
            return $this->refus($e->codeErreur, $e->getMessage(), $e->codeErreur === 'github_limite' ? 429 : 502);
        } finally {
            $verrou->release();
        }
    }

    private function motifIndisponible(): ?string
    {
        if (config('collecte_github.actif') !== true) {
            return 'eteint';
        }

        return $this->github->jetonPresent() ? null : 'jeton_absent';
    }

    private function dejaEnCours(): JsonResponse
    {
        return $this->refus('deja_en_cours', 'Cette collecte (ou une collecte du même groupe) est déjà demandée ou en cours.', 409);
    }

    private function refus(string $erreur, string $message, int $statut): JsonResponse
    {
        return response()->json(['error' => $erreur, 'message' => $message], $statut);
    }

    /** @return array{User, string} */
    private function proprietaireOu403(Request $r): array
    {
        /** @var User|null $user */
        $user = $r->user();
        abort_if($user === null, 401);
        $espace = $this->espaceCourantOuNull();
        abort_if($espace === null, 403, 'Aucun espace de travail courant.');
        $role = DB::table('user_workspaces')->where('workspace_id', $espace)->where('user_id', $user->id)->whereNull('revoked_at')->value('role_slug');
        abort_unless($role === 'owner', 403, 'Réservé au propriétaire.');

        return [$user, $espace];
    }
}
