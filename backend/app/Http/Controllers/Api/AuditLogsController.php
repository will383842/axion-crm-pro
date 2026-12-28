<?php

namespace App\Http\Controllers\Api;

use App\Models\AuditLog;
use App\Models\User;
use App\Services\Audit\AuditHashChain;
use App\Support\PanneSansCoordonnee;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

class AuditLogsController extends ApiController
{
    /** Routes journalisées qui ne sont pas des événements métier (cf. `metier`). */
    public const CHEMINS_HORS_METIER = [
        'api/v1/auth/login',
        'api/v1/auth/logout',
        'api/internal/site-sync',
    ];

    /** Gravité affichée par l'écran, déduite du code de réponse (aucune ligne n'est « attention »). */
    private const GRAVITES = [
        'info' => '(status_code IS NULL OR status_code < 400)',
        'error' => 'status_code BETWEEN 400 AND 499',
        'critical' => 'status_code >= 500',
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

        $filtres = $r->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'gravite' => ['nullable', Rule::in(array_keys(self::GRAVITES))],
            // Le mot cherché, traduit par l'écran en codes : les libellés français ne vivent que chez lui.
            'evenements' => ['nullable', 'array', 'max:200'],
            'evenements.*' => ['string', 'max:80', 'regex:/^[A-Za-z0-9_.]+$/D'],
            'rubriques' => ['nullable', 'array', 'max:100'],
            'rubriques.*' => ['string', 'max:60', 'regex:/^[a-z0-9-]+$/D'],
            'hors_rubriques' => ['nullable', 'array', 'max:100'],
            'hors_rubriques.*' => ['string', 'max:60', 'regex:/^[a-z0-9-]+$/D'],
            'etapes' => ['nullable', 'boolean'],
            'chemins' => ['nullable', 'array', 'max:50'],
            'chemins.*' => ['string', 'max:120', 'regex:#^api/[a-z0-9/-]+$#D'],
        ]);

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
                ->when($filtres['gravite'] ?? null, fn ($q, string $g) => $q->whereRaw(self::GRAVITES[$g]))
                ->when(trim((string) ($filtres['q'] ?? '')) !== '', fn ($q) => $q->where(fn ($q) => $this->chercher($q, $filtres, (string) $espaceCourant)))
                ->orderByDesc('id')
                ->paginate(min(100, max(1, (int) $r->query('limit', $r->query('per_page', 50)))));

            // L'auteur, quand il est connu (compte fermé compris) et qu'il est, ou a été, de cet espace : jamais le nom d'un
            // compte étranger, même sur une ligne mal rattachée autrefois.
            $noms = $this->auteursDeLEspace((string) $espaceCourant)
                ->whereIn('id', collect($page->items())->pluck('user_id')->filter()->unique())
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
            PanneSansCoordonnee::journaliser('audit-logs.index failed', $e);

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
            PanneSansCoordonnee::journaliser('audit-logs.verify-chain failed', $e);

            return $this->ok([
                'valid' => false, 'verifiable' => false, 'etat' => 'impossible', 'premier_maillon' => null, 'degraded' => true,
                'raison' => 'La lecture du journal n’a pas pu aller au bout.', 'verifie_le' => now()->toIso8601String(),
            ]);
        }
    }

    /**
     * Les comptes qu'on peut nommer ici : ceux qui sont, ou ont été, de cet espace.
     *
     * @return Builder<User>
     */
    private function auteursDeLEspace(string $espace): Builder
    {
        return User::withTrashed()->where(fn ($q) => $q->where('current_workspace_id', $espace)
            ->orWhereExists(fn ($s) => $s->from('user_workspaces')
                ->whereColumn('user_workspaces.user_id', 'users.id')->where('user_workspaces.workspace_id', $espace)));
    }

    /**
     * Le mot cherché, en OU : code, adresse de l'écran, adresse IP, auteur, ou l'un des codes que l'écran a reconnus dans ce mot.
     *
     * @param  Builder<AuditLog>  $q
     * @param  array<string, mixed>  $filtres
     */
    private function chercher(Builder $q, array $filtres, string $espace): void
    {
        $motif = '%' . addcslashes(trim((string) $filtres['q']), '\\%_') . '%';
        $q->where('event_type', 'ilike', $motif)->orWhere('path', 'ilike', $motif)
            ->orWhereRaw('host(ip) LIKE ?', [$motif])
            ->orWhereIn('user_id', $this->auteursDeLEspace($espace)->where('name', 'ilike', $motif)->select('id'))
            ->orWhereIn('event_type', $filtres['evenements'] ?? [])
            ->orWhereIn('path', $filtres['chemins'] ?? []);
        foreach ($filtres['rubriques'] ?? [] as $rubrique) {
            $q->orWhere(fn ($q) => $this->sousRubrique($q, $rubrique));
        }
        if (filter_var($filtres['etapes'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $q->orWhereRaw("event_type ~ '_(LOT|PAQUET)$'");
        }
        // « Autre action » : tout écran que l'écran du journal ne sait pas nommer.
        if (($filtres['hors_rubriques'] ?? []) !== []) {
            $q->orWhere(function ($q) use ($filtres): void {
                foreach ($filtres['hors_rubriques'] as $rubrique) {
                    $q->whereNot(fn ($q) => $this->sousRubrique($q, $rubrique));
                }
            });
        }
    }

    /**
     * Les écritures d'un même écran dans `path` : la même liste que `libelleChemin()` (essai croisé : `tests/Fixtures/journal-chemins.json`).
     *
     * @param  Builder<AuditLog>  $q
     */
    private function sousRubrique(Builder $q, string $rubrique): void
    {
        foreach (['api/v1/', 'api/v1/crm/', 'api/internal/', 'api/', '/internal/', ''] as $prefixe) {
            // Suivie de « / », ou d'une espace (« artisan crm:… », « doublons — … »).
            $q->orWhere('path', $prefixe . $rubrique)->orWhere('path', 'like', $prefixe . $rubrique . '/%')->orWhere('path', 'like', $prefixe . $rubrique . ' %');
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
