<?php

/**
 * GARDE — l'amorçage partagé des rôles (`Tests\Support\RolesPartages`) donne EXACTEMENT ce que donne le vrai seeder.
 * Si la copie divergeait, 2 500 tests de droits mesureraient autre chose que la production.
 */

use App\Models\User;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Tests\Support\RolesPartages;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/** Joue `$f` dans un point de sauvegarde annulé ensuite. @return array{0: mixed, 1: int} [résultat, nombre de requêtes] */
function rpaEssayer(Closure $f): array
{
    $n = 0;
    DB::listen(function () use (&$n): void {
        $n++;
    });
    DB::beginTransaction();
    try {
        return [$f(), $n];
    } finally {
        DB::rollBack();
    }
}

/** Les trois tables par NOM : les identifiants avancent à chaque vrai semis, le reste doit être égal. */
function rpaContenu(): array
{
    $liens = DB::table('role_has_permissions as l')->join('roles as r', 'r.id', '=', 'l.role_id')->join('permissions as p', 'p.id', '=', 'l.permission_id')
        ->selectRaw("r.name || ' > ' || p.name AS lien")->pluck('lien')->sort()->values()->all();

    return [
        'permissions' => DB::table('permissions')->orderBy('name')->get(['name', 'guard_name', 'description'])->map(fn ($l) => (array) $l)->all(),
        'roles' => DB::table('roles')->orderBy('name')->get(['name', 'guard_name', 'team_id', 'description'])->map(fn ($l) => (array) $l)->all(),
        'liens' => $liens,
        'sans_date' => DB::table('permissions')->where('created_at', '<>', now())->count() + DB::table('roles')->where('updated_at', '<>', now())->count(),
    ];
}

$vrai = fn () => app(PermissionsAndRolesSeeder::class)->run();

test('la copie est identique au vrai seeder, et ne le rejoue pas', function () use ($vrai) {
    $this->freezeSecond();
    [$attendu] = rpaEssayer(function () use ($vrai): array {
        $vrai();

        return rpaContenu();
    });
    rpaEssayer(fn () => $this->seed(PermissionsAndRolesSeeder::class)); // le vrai passage est gardé, s'il ne l'était pas déjà
    [$copie, $requetes] = rpaEssayer(function (): array {
        $this->seed(PermissionsAndRolesSeeder::class);

        return rpaContenu();
    });

    expect($attendu['roles'])->toHaveCount(4)->and(count($attendu['liens']))->toBeGreaterThan(40)->and($attendu['sans_date'])->toBe(0)
        ->and($copie)->toBe($attendu)
        ->and($requetes)->toBeLessThan(30); // témoin : c'est bien la copie qui a été mesurée
});

test('un autre état de départ rejoue le vrai seeder : le droit réservé au propriétaire est bien retiré à l\'admin', function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    $lien = ['role_id' => DB::table('roles')->where('name', 'admin')->value('id'), 'permission_id' => DB::table('permissions')->where('name', 'rgpd.handle')->value('id')];
    DB::table('role_has_permissions')->insert($lien);
    $vus = 0;
    RolesPartages::poser(function () use (&$vus): void {
        $vus++;
        app(PermissionsAndRolesSeeder::class)->run();
    });

    expect($vus)->toBe(1)->and(DB::table('role_has_permissions')->where($lien)->exists())->toBeFalse();
});

test('après la copie : les droits répondent tout de suite, et un nouvel identifiant ne heurte pas les lignes recopiées', function () {
    rpaEssayer(fn () => $this->seed(PermissionsAndRolesSeeder::class));
    DB::statement("SELECT setval('permissions_id_seq', 1)"); // base reconstruite en cours de processus : la séquence est repartie de zéro
    $this->seed(PermissionsAndRolesSeeder::class);
    $ws = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $ws, 'name' => 'Rpa', 'slug' => 'rpa-' . substr($ws, 0, 8), 'created_at' => now(), 'updated_at' => now()]);
    $u = User::create(['id' => (string) Str::uuid(), 'email' => 'u-' . Str::random(8) . '@exemple.test', 'name' => 'Compte test',
        'password_hash' => password_hash('MotDePasseDeTest2026!', PASSWORD_BCRYPT, ['cost' => 4]), 'current_workspace_id' => $ws]);
    setPermissionsTeamId($ws);
    $u->assignRole('viewer');

    expect($u->can('companies.view'))->toBeTrue()->and($u->can('companies.delete'))->toBeFalse()
        ->and(Permission::create(['name' => 'essai.partage', 'guard_name' => 'web'])->id)->toBeGreaterThan((int) DB::table('permissions')->where('name', '<>', 'essai.partage')->max('id'));
});

test('rendre les rôles : l’état d’avant le semis, ligne pour ligne, permissions des migrations comprises', function () {
    $avant = RolesPartages::lire();
    $this->seed(PermissionsAndRolesSeeder::class);
    expect(RolesPartages::lire())->not->toBe($avant);

    RolesPartages::rendre($avant);

    expect($avant['permissions'])->not->toBe([])->and(RolesPartages::lire())->toBe($avant);

    // Rôles déjà là : un droit donné, un droit retiré.
    $this->seed(PermissionsAndRolesSeeder::class);
    $avant = RolesPartages::lire();
    $admin = DB::table('roles')->where('name', 'admin')->value('id');
    DB::table('role_has_permissions')->where(['role_id' => $admin, 'permission_id' => DB::table('permissions')->where('name', 'companies.view')->value('id')])->delete();
    DB::table('role_has_permissions')->insertOrIgnore(['role_id' => $admin, 'permission_id' => DB::table('permissions')->where('name', 'rgpd.handle')->value('id')]);
    expect(RolesPartages::lire())->not->toBe($avant);

    RolesPartages::rendre($avant);

    expect(RolesPartages::lire())->toBe($avant);
});
