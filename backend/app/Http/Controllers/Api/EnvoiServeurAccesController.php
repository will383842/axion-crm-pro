<?php

namespace App\Http\Controllers\Api;

use App\Envoi\Creation\ErreurCreation;
use App\Envoi\Serveur\Acces\AccesServeur;
use App\Envoi\Serveur\Acces\ChangementAccesServeur;
use App\Envoi\Serveur\Acces\DepotAccesServeur;
use App\Http\Middleware\AuditHashChainLogger;
use App\Models\User;
use App\Services\Audit\AuditHashChain;
use App\Services\Auth\DernierProprietaire;
use App\Support\WorkspaceContext;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Réglages d'envoi > accès au serveur (ADR K0, D7 bis). ÉCRITURE SEULE : la lecture ne rend qu'un état, jamais l'adresse, le secret ni un
 * certificat. Le journal HTTP générique est coupé, la ligne d'audit est écrite ici sans corps. Aucun appel au serveur d'envoi.
 */
class EnvoiServeurAccesController extends ApiController
{
    /** Chemin écrit dans la ligne d'audit ; un contrôleur qui reprend ce parcours pose le sien. */
    protected const CHEMIN_AUDIT = 'api/v1/envoi/reglages/serveur-acces/';

    public function __construct(private readonly DepotAccesServeur $acces, private readonly ChangementAccesServeur $changement) {}

    public function etat(): JsonResponse
    {
        $ws = (string) WorkspaceContext::current();
        $serveurs = WorkspaceContext::run($ws, fn () => DB::table('envoi_serveurs')->where('workspace_id', $ws)->orderBy('id')->get(['source', 'actif'])->all());

        return response()->json(['cle_posee' => $this->acces->clePosee(), 'serveurs' => array_values(array_map(function (object $s) use ($ws): array {
            ['etat' => $etat, 'le' => $le] = $this->acces->etat($ws, (string) $s->source);
            if ($etat === DepotAccesServeur::AUCUN && self::dansEnvironnement((string) $s->source)) {
                $etat = 'environnement';
            }

            return ['source' => (string) $s->source, 'actif' => (bool) $s->actif, 'acces' => $etat, 'enregistre_le' => $le === null ? null : Carbon::parse($le)->toIso8601String()];
        }, $serveurs))]);
    }

    public function demander(Request $request): JsonResponse
    {
        return $this->audite($request, 'code', function (string $ws, User $user) use ($request): JsonResponse {
            $pem = ['required_if:geste,pose', 'string', 'max:16384'];
            $v = $request->validate([
                'source' => ['required', 'string', 'regex:/^[a-z0-9_-]{1,64}$/D'],
                'geste' => ['required', 'string', 'in:pose,retire'],
                'url' => ['required_if:geste,pose', 'string', 'max:300'],
                'secret' => ['required_if:geste,pose', 'string', 'max:512'],
                'ac' => $pem, 'certificat' => $pem, 'cle_privee' => $pem,
            ]);
            $nouveau = $v['geste'] === 'pose'
                ? AccesServeur::valider((string) $v['url'], (string) $v['secret'], (string) $v['ac'], (string) $v['certificat'], (string) $v['cle_privee'])
                : null;

            return response()->json($this->changement->demander($ws, (string) $user->id, self::courrielProprietaire($ws, $user), (string) $v['source'], $v['geste'] === 'pose' ? 'pose' : 'retire', $nouveau), 202);
        });
    }

    public function confirmer(Request $request, string $id): JsonResponse
    {
        return $this->audite($request, $id . '/confirmer', function (string $ws, User $user) use ($request, $id): JsonResponse {
            $v = $request->validate(['code' => ['required', 'string', 'regex:/^[0-9]{6}$/D']]);
            $this->changement->confirmer($ws, (string) $user->id, (string) $user->name, strtolower($id), (string) $v['code']);

            return $this->etat();
        });
    }

    /** Le code part toujours à un propriétaire : celui qui demande s'il l'est, sinon le plus ancien de l'espace. */
    protected static function courrielProprietaire(string $ws, User $user): string
    {
        $courriel = $user->hasRole('owner') ? $user->email : DernierProprietaire::actifs($ws)->orderBy('uw.joined_at')->orderBy('u.id')->value('u.email');
        if (! is_string($courriel) || $courriel === '') {
            throw ErreurCreation::conflit('proprietaire_absent', 'Aucun propriétaire de cet espace ne peut recevoir le code.');
        }

        return $courriel;
    }

    private static function dansEnvironnement(string $source): bool
    {
        return filled(((array) config('envoi.serveur.urls'))[$source] ?? null) && filled(((array) config('envoi.serveur.secrets'))[$source] ?? null);
    }

    /** @param Closure(string, User): JsonResponse $f */
    protected function audite(Request $request, string $fin, Closure $f): JsonResponse
    {
        $request->attributes->set(AuditHashChainLogger::ATTRIBUT_JOURNAL_PROPRE, true);
        $ws = (string) WorkspaceContext::current();
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        $statut = 500;
        try {
            $r = $f($ws, $user);
            $statut = $r->getStatusCode();

            return $r;
        } catch (ValidationException $e) {
            $statut = 422;

            throw $e;
        } catch (ErreurCreation $e) {
            $statut = $e->statut;

            return response()->json(['error' => $e->erreur, 'message' => $e->getMessage()], $statut);
        } catch (\Throwable $e) {
            // Message fixe : celui d'origine pourrait citer des valeurs liées.
            throw new \RuntimeException('Échec du changement d’accès au serveur d’envoi (' . $e::class . ').');
        } finally {
            $this->auditer($request, $ws, (string) $user->id, $fin, $statut);
        }
    }

    private function auditer(Request $request, string $ws, string $userId, string $fin, int $statut): void
    {
        try {
            app(AuditHashChain::class)->record([
                'workspace_id' => $ws, 'user_id' => $userId, 'method' => $request->method(),
                'path' => static::CHEMIN_AUDIT . $fin, 'status' => $statut, 'ip' => $request->ip(),
                'user_agent' => substr((string) $request->userAgent(), 0, 255), 'payload_hash' => hash('sha256', '[]'),
            ]);
        } catch (\Throwable) {
            report(new \RuntimeException('Échec de l’écriture de la ligne d’audit de l’accès au serveur d’envoi.'));
        }
    }
}
