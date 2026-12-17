<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * Permission `scraping.assist` — lancer la création de recette assistée par Claude
 * (`POST /collecte/sites/{site}/recette-assistee`), qui DÉPENSE du crédit Claude.
 *
 * `scraping.config` ne convenait pas : `admin` la possède, et un administrateur n'a pas à engager
 * la dépense. Réservée au propriétaire (`owner`). Ajout seulement : une permission et un lien de rôle.
 *
 * 🔴 Migration et non seeder : les seeders ne tournent pas au déploiement, et sans la ligne le
 * garde `permission:scraping.assist` refuserait tout le monde, propriétaire compris.
 */
return new class extends Migration
{
    private const PERMISSION = 'scraping.assist';

    private const ROLES = ['owner'];

    public function up(): void
    {
        DB::table('permissions')->updateOrInsert(
            ['name' => self::PERMISSION, 'guard_name' => 'web'],
            [
                'description' => 'Lancer la création de recette assistée par Claude (dépense)',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        );

        $permissionId = DB::table('permissions')
            ->where('name', self::PERMISSION)
            ->where('guard_name', 'web')
            ->value('id');

        if ($permissionId !== null) {
            foreach (self::ROLES as $role) {
                $roleId = DB::table('roles')->where('name', $role)->whereNull('team_id')->value('id');
                if ($roleId === null) {
                    continue;
                }

                DB::table('role_has_permissions')->updateOrInsert(
                    ['role_id' => $roleId, 'permission_id' => $permissionId],
                    [],
                );
            }
        }

        // Spatie garde la carte rôles↔permissions 24 h en cache : sans purge, le droit resterait invisible.
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /** Retour réel : ne retire que le droit créé ici (aucune donnée de personne). */
    public function down(): void
    {
        $permissionId = DB::table('permissions')->where('name', self::PERMISSION)->value('id');

        if ($permissionId !== null) {
            DB::table('role_has_permissions')->where('permission_id', $permissionId)->delete();
            DB::table('permissions')->where('id', $permissionId)->delete();
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
