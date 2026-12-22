<?php

/**
 * L8-09 — La matrice rôles → permissions est figée : toute modification doit être voulue (instantané relu).
 */

use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->seed(PermissionsAndRolesSeeder::class);
});

function matriceEnBase(): array
{
    $matrice = [];
    $roles = DB::table('roles')->whereNull('team_id')->orderBy('name')->get(['id', 'name']);
    foreach ($roles as $role) {
        $matrice[$role->name] = DB::table('role_has_permissions as rp')
            ->join('permissions as p', 'p.id', '=', 'rp.permission_id')
            ->where('rp.role_id', $role->id)->orderBy('p.name')->pluck('p.name')->all();
    }
    ksort($matrice);

    return $matrice;
}

test('la matrice lue en base après le seeder est l’instantané', function () {
    $attendu = json_decode((string) file_get_contents(__DIR__ . '/instantanes/matrice-droits.json'), true, 512, JSON_THROW_ON_ERROR);

    expect(matriceEnBase())->toBe($attendu);
});

test('operator n’a ni users.manage ni audit.view', function () {
    expect(matriceEnBase()['operator'])->not->toContain('users.manage')->not->toContain('audit.view');
});

test('viewer n’a aucune permission d’écriture', function () {
    $ecriture = '/\.(create|update|delete|run|config|manage|handle|assist|export)$|^(data\.export|view_pii)/';
    foreach (matriceEnBase()['viewer'] as $permission) {
        expect(preg_match($ecriture, $permission))->toBe(0, "viewer ne doit pas porter {$permission}");
    }
    expect(matriceEnBase()['viewer'])->not->toBeEmpty();
});
