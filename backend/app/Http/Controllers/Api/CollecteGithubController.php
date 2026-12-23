<?php

namespace App\Http\Controllers\Api;

use App\Crm\CollecteGithub\Catalogue;
use App\Crm\CollecteGithub\ClientGithub;
use App\Crm\CollecteGithub\ErreurGithub;
use App\Crm\EspaceProspection;
use App\Models\User;
use App\Services\Audit\AuditHashChain;
use App\Services\Auth\ConfirmationForte;
use App\Support\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;
use Throwable;

/**
 * V4-18 — collectes GitHub Actions depuis l'écran Collecte. PROPRIÉTAIRE de l'espace de prospection seul, confirmation forte, interrupteur
 * éteint par défaut, une collecte à la fois par groupe, chaque lancement au journal. Module séparé des
 * collectes qui tournent sur le serveur (V3-12).
 */
class CollecteGithubController extends ApiController
{
    /** Délai pendant lequel un run tout juste demandé peut ne pas encore apparaître chez GitHub. */
    private const RETENUE_S = 120;

    private const RUNS_MONTRES = 5;

    private const INDISPONIBLE = [
        'eteint' => 'Lancement éteint : l’interrupteur COLLECTE_GITHUB_ACTIF n’est pas ouvert sur le serveur.',
        'jeton_absent' => 'Aucun jeton utilisable : la variable COLLECTE_GITHUB_JETON est absente ou mal formée sur le serveur.',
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
            $data[] = ['cle' => $cle] + $c + ['runs' => array_slice($runs, 0, self::RUNS_MONTRES), 'erreur' => $echec];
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
            // Les deux journaux AVANT l'appel, et stricts : si l'un échoue, rien ne part.
            if (! $this->journaliser($audit, $r, $user, $contexte)) {
                return $this->refus('journal_indisponible', 'Le journal n’est pas disponible : rien n’a été lancé.', 503);
            }
            // Posée avant l'ordre : si le serveur s'arrête pendant l'appel, un second clic reste retenu.
            Cache::put($retenue, true, self::RETENUE_S);
            try {
                $this->github->lancer($cle, $entrees);
            } catch (ErreurGithub $e) {
                if (! $e->issueInconnue()) {
                    Cache::forget($retenue);
                }
                AuditLogger::log('collecte.github.lancement_echec', $contexte + ['motif' => $e->codeErreur]);

                throw $e;
            }
            AuditLogger::log('collecte.github.lancement_accepte', $contexte);

            return response()->json(['data' => ['cle' => $cle, 'branche' => ClientGithub::BRANCHE]], 202);
        } catch (ErreurGithub $e) {
            // Jamais 401 ni 403 vers l'écran : ces statuts parlent de LA SESSION de la personne.
            return $this->refus($e->codeErreur, $e->getMessage(), $e->codeErreur === 'github_limite' ? 429 : 502);
        } finally {
            $verrou->release();
        }
    }

    /** @param  array{workspace_id: string, resource_type: string, resource_id: string, parametres: array<string, string>}  $contexte */
    private function journaliser(AuditHashChain $audit, Request $r, User $user, array $contexte): bool
    {
        try {
            $audit->record([
                'workspace_id' => $contexte['workspace_id'], 'user_id' => (string) $user->id, 'method' => 'COLLECTE_GITHUB_LANCEMENT',
                'path' => 'collecte/github/' . $contexte['resource_id'] . '/lancer', 'status' => 202,
                'ip' => $r->ip(), 'user_agent' => mb_substr((string) $r->userAgent(), 0, 255),
                'payload_hash' => hash('sha256', json_encode($contexte['parametres'], JSON_THROW_ON_ERROR)),
            ]);
        } catch (Throwable $e) {
            report($e);

            return false;
        }

        return AuditLogger::log('collecte.github.lancement_demande', $contexte);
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

    /**
     * Propriétaire de l'espace de PROSPECTION, en session. Ces collectes tournent sur le serveur et écrivent dans cet
     * espace, quel que soit l'espace courant : être propriétaire d'un autre espace ne suffit pas. Un jeton d'API non plus.
     *
     * @return array{User, string}
     */
    private function proprietaireOu403(Request $r): array
    {
        /** @var User|null $user */
        $user = $r->user();
        abort_if($user === null, 401);
        abort_if($user->currentAccessToken() instanceof PersonalAccessToken, 403, 'Réservé à une session de la console.');
        $espace = $this->espaceCourantOuNull();
        abort_if($espace === null || $espace !== EspaceProspection::parDefaut(), 403, 'Réservé à l’espace de prospection.');
        $role = DB::table('user_workspaces')->where('workspace_id', $espace)->where('user_id', $user->id)->whereNull('revoked_at')->value('role_slug');
        abort_unless($role === 'owner', 403, 'Réservé au propriétaire.');

        return [$user, $espace];
    }
}
