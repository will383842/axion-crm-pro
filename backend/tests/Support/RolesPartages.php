<?php

namespace Tests\Support;

use Closure;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * Rôles et permissions de test, semés UNE fois par processus puis recopiés.
 *
 * Mesure du 2026-12-23 : `PermissionsAndRolesSeeder` fait 183 requêtes (65 ms) et 2 500 tests le rejouent, pour un résultat
 * toujours identique. Le premier appel joue donc le VRAI seeder et garde ses lignes ; les suivants les recopient (8 requêtes).
 * La copie ne sert que si les trois tables sont, ligne pour ligne, dans l'état où elles étaient AVANT le vrai passage : tout
 * autre départ (rôle déjà posé, droit retiré, second semis) rejoue le vrai seeder. Garde : RolesPartagesTest.
 */
final class RolesPartages
{
    private const TABLES = ['permissions' => ['id'], 'roles' => ['id'], 'role_has_permissions' => ['permission_id', 'role_id']];

    /** @var array<string, array<string, list<array<string, mixed>>>> empreinte de l'état de départ => lignes après le vrai seeder */
    private static array $apres = [];

    /** @param  Closure(): mixed  $vraiSeeder */
    public static function poser(Closure $vraiSeeder): void
    {
        $avant = self::lire();
        $empreinte = hash('sha256', serialize($avant));
        if (! isset(self::$apres[$empreinte])) {
            $vraiSeeder();
            self::$apres[$empreinte] = self::lire();

            return;
        }

        $apres = self::$apres[$empreinte];
        foreach ($avant['role_has_permissions'] as $lien) {
            in_array($lien, $apres['role_has_permissions'], true) || DB::table('role_has_permissions')->where($lien)->delete();
        }
        foreach (['permissions', 'roles'] as $table) {
            DB::table($table)->upsert(array_map(static fn (array $l): array => $l + ['created_at' => now(), 'updated_at' => now()], $apres[$table]), ['id']);
            // Identifiants recopiés : la séquence doit les avoir dépassés (elle repart de 1 quand la base est reconstruite).
            DB::select("SELECT setval('{$table}_id_seq', m.id) FROM (SELECT max(id) AS id FROM {$table}) m, {$table}_id_seq s WHERE s.last_value < m.id");
        }
        DB::table('role_has_permissions')->insertOrIgnore($apres['role_has_permissions']);
        app(PermissionRegistrar::class)->forgetCachedPermissions(); // comme le vrai seeder
    }

    /**
     * Pour un test qui sème et valide pour de bon : rend les trois tables telles que `lire()` les a vues, dates à part (les migrations
     * posent aussi des permissions, que le seeder réécrit).
     *
     * @param  array<string, list<array<string, mixed>>>  $avant
     */
    public static function rendre(array $avant): void
    {
        foreach (self::lire()['role_has_permissions'] as $lien) {
            in_array($lien, $avant['role_has_permissions'], true) || DB::table('role_has_permissions')->where($lien)->delete();
        }
        foreach (['roles', 'permissions'] as $table) {
            DB::table($table)->whereNotIn('id', array_column($avant[$table], 'id'))->delete();
            DB::table($table)->upsert(array_map(static fn (array $l): array => $l + ['created_at' => now(), 'updated_at' => now()], $avant[$table]), ['id'], ['description']);
        }
        DB::table('role_has_permissions')->insertOrIgnore($avant['role_has_permissions']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /** @return array<string, list<array<string, mixed>>> les trois tables, sans leurs dates */
    public static function lire(): array
    {
        $etat = [];
        foreach (self::TABLES as $table => $cle) {
            $lignes = DB::table($table);
            foreach ($cle as $colonne) {
                $lignes->orderBy($colonne);
            }
            $etat[$table] = $lignes->get()->map(static fn (object $l): array => array_diff_key((array) $l, ['created_at' => 1, 'updated_at' => 1]))->all();
        }

        return $etat;
    }
}
