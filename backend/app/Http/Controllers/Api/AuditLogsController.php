<?php

namespace App\Http\Controllers\Api;

use App\Models\AuditLog;
use App\Models\User;
use App\Services\Audit\AuditHashChain;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class AuditLogsController extends ApiController
{
    /** Routes journalisées qui ne sont pas des événements métier (cf. `metier`). */
    public const CHEMINS_HORS_METIER = [
        'api/v1/auth/login',
        'api/v1/auth/logout',
        'api/internal/site-sync',
    ];

    public function __construct(private readonly AuditHashChain $chain) {}

    /**
     * @OA\Get(path="/audit-logs", tags={"AuditLogs"}, summary="Audit logs paginés (hash-chained)",
     *     security={{"sanctumCookie":{}}},
     *
     *     @OA\Response(response=200, description="OK"))
     */
    public function index(Request $r): JsonResponse
    {
        if (! Schema::hasTable('audit_logs')) {
            return $this->ok(['data' => []]);
        }

        // 🔴 CLOISONNEMENT PAR ESPACE DE TRAVAIL — constats B16-004 et P5-35-007.
        //
        // Cette requete etait `AuditLog::query()`, sans aucun filtre : le
        // journal de TOUS les espaces etait rendu a quiconque franchissait la
        // route. Un premier correctif a pose la permission `audit.view`, ce qui
        // a repousse le compte en lecture seule — mais une permission separe
        // les ROLES, jamais les CLIENTS. L'administrateur de l'espace A lisait
        // toujours le journal de l'espace B.
        //
        // Le filtre est pose ICI, explicitement, et non par le global scope :
        // `AuditLog` ne porte pas `BelongsToWorkspace`, et le drapeau
        // `crm.strict_workspace_scope` est eteint. Un cloisonnement qui depend
        // d'un drapeau eteint n'est pas un cloisonnement.
        //
        // Sans contexte d'espace, on ne rend RIEN : sur un journal d'audit, le
        // doute se tranche en faveur du silence, jamais de la divulgation.
        $espaceCourant = app()->bound('workspace.id') ? (string) app('workspace.id') : null;

        try {
            $page = AuditLog::query()
                ->when(
                    $espaceCourant !== null && $espaceCourant !== '',
                    fn ($q) => $q->where(fn ($q) => $q->where('workspace_id', $espaceCourant)
                        ->orWhere(fn ($q) => $this->connexionsSansEspace($q, (string) $espaceCourant))),
                    fn ($q) => $q->whereRaw('1 = 0'),
                )
                // Lot 3 (2026-10-02) — `metier=1` : l'accueil ne veut que les
                // ÉVÉNEMENTS. Les lignes de progression des traitements en lot
                // (`…_LOT`, `…_PAQUET` : 13 888 sur 14 306 en production), les
                // ouvertures de session et la synchronisation périodique du site
                // noyaient les 5 lignes du fil « Activité récente ».
                ->when($r->boolean('metier'), function ($q): void {
                    $q->whereRaw("event_type !~ '_(LOT|PAQUET)$'")
                        ->where(function ($q): void {
                            $q->whereNull('path')->orWhereNotIn('path', self::CHEMINS_HORS_METIER);
                        })
                        ->where(function ($q): void {
                            $q->whereNull('path')->orWhere('path', 'not like', 'api/v1/auth/magic-link%');
                        });
                })
                ->orderByDesc('id')
                ->paginate(min(100, max(1, (int) $r->query('limit', $r->query('per_page', 50)))));

            // L'auteur, quand il est connu (compte fermé compris) et qu'il est, ou a été, de cet espace : jamais le nom d'un
            // compte étranger, même sur une ligne mal rattachée autrefois.
            $noms = User::withTrashed()->whereIn('id', collect($page->items())->pluck('user_id')->filter()->unique())
                ->where(fn ($q) => $q->where('current_workspace_id', $espaceCourant)
                    ->orWhereExists(fn ($s) => $s->from('user_workspaces')
                        ->whereColumn('user_workspaces.user_id', 'users.id')->where('user_workspaces.workspace_id', $espaceCourant)))
                ->pluck('name', 'id');
            foreach ($page->items() as $ligne) {
                $ligne->setAttribute('actor', $noms[(string) $ligne->getAttribute('user_id')] ?? null);
            }

            return $this->ok([
                'data' => $page->items(),
                'meta' => [
                    'total' => $page->total(),
                    'per_page' => $page->perPage(),
                    'current_page' => $page->currentPage(),
                    'last_page' => $page->lastPage(),
                ],
            ]);
        } catch (\Throwable $e) {
            Log::error('audit-logs.index failed', ['exception' => $e->getMessage()]);
            report($e);

            return $this->ok(['data' => [], 'degraded' => true]);
        }
    }

    /**
     * @OA\Get(path="/audit-logs/verify-chain", tags={"AuditLogs"}, summary="Vérifie l'intégrité de la chaîne de hashs SHA-256",
     *     security={{"sanctumCookie":{}}},
     *
     *     @OA\Response(response=200, description="Booléen valid"))
     */
    public function verifyChain(): JsonResponse
    {
        try {
            // La RAISON et l'ÉTAT, pas seulement un booléen : « je n'ai pas pu lire » n'est pas « quelqu'un a modifié ».
            // Aucun nombre de lignes : la chaîne est commune à tous les espaces, son volume ne regarde pas l'appelant.
            $bilan = $this->chain->controler();
            // Le numéro et la date ne sortent que pour une ligne de l'espace appelant.
            $premier = $bilan['premier_maillon'];
            $sien = $premier !== null && $premier['espace'] !== null && app()->bound('workspace.id') && $premier['espace'] === (string) app('workspace.id');

            return $this->ok([
                'valid' => $bilan['etat'] === 'intacte',
                'verifiable' => $bilan['etat'] !== 'impossible',
                'vide' => $bilan['etat'] === 'vide',
                'etat' => $bilan['etat'],
                'raison' => $bilan['raison'],
                'premier_maillon' => $sien ? ['id' => $premier['id'], 'date' => $premier['date'], 'nature' => $premier['nature']] : null,
                'verifie_le' => now()->toIso8601String(),
            ]);
        } catch (\Throwable $e) {
            Log::error('audit-logs.verify-chain failed', ['exception' => $e->getMessage()]);
            report($e);

            return $this->ok([
                'valid' => false, 'verifiable' => false, 'etat' => 'impossible', 'premier_maillon' => null, 'degraded' => true,
                'raison' => 'La lecture du journal n’a pas pu aller au bout.', 'verifie_le' => now()->toIso8601String(),
            ]);
        }
    }

    /**
     * Connexions écrites avant le 24/12/2026, sans espace : montrées au seul espace de leur auteur, et seulement s'il
     * n'en a jamais eu d'autre (sinon on ne sait pas lequel, et on se tait).
     *
     * @param  Builder<AuditLog>  $q
     */
    private function connexionsSansEspace(Builder $q, string $espace): void
    {
        $q->whereNull('workspace_id')->where('path', 'like', 'api/v1/auth/%')
            ->whereIn('user_id', User::withTrashed()->select('id')->where('current_workspace_id', $espace)
                ->whereNotExists(fn ($s) => $s->from('user_workspaces')
                    ->whereColumn('user_workspaces.user_id', 'users.id')->where('user_workspaces.workspace_id', '<>', $espace)));
    }
}
