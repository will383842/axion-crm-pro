<?php

namespace App\Http\Controllers\Api\Crm;

use App\Support\LibellesDroits;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * CRM v2 · L8-10 — `GET /api/v1/crm/droits` (permission `users.manage`, posée sur la route).
 *
 * Lecture seule de la matrice rôles × permissions. Elle est lue EN BASE et non dans le cache de
 * Spatie : l'écran montre l'état réel. Rôles et permissions sont globaux (`team_id` NULL) :
 * la réponse ne contient aucun compte ni aucune donnée d'espace.
 */
class DroitsController extends ConsoleController
{
    public function index(): JsonResponse
    {
        $permissions = DB::table('permissions')->where('guard_name', 'web')
            ->orderBy('name')->get(['name', 'description']);

        $parRole = DB::table('role_has_permissions as rp')
            ->join('permissions as p', 'p.id', '=', 'rp.permission_id')
            ->where('p.guard_name', 'web')
            ->orderBy('p.name')->get(['rp.role_id', 'p.name'])->groupBy('role_id');

        // Ordre du seeder : du rôle le plus large au plus étroit.
        $roles = DB::table('roles')->where('guard_name', 'web')->whereNull('team_id')
            ->orderBy('id')->get(['id', 'name', 'description']);

        return $this->ok([
            'roles' => $roles->map(static fn (object $r): array => [
                'nom' => $r->name,
                'libelle' => LibellesDroits::ROLES[$r->name] ?? $r->description ?? $r->name,
                'permissions' => $parRole->get($r->id)?->pluck('name')->all() ?? [],
            ])->all(),
            'permissions' => $permissions->map(static fn (object $p): array => [
                'nom' => $p->name,
                'libelle' => LibellesDroits::PERMISSIONS[$p->name] ?? $p->description ?? $p->name,
            ])->all(),
        ]);
    }
}
