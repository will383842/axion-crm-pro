<?php

use App\Models\User;
use App\Models\Workspace;
use App\Support\LibellesDroits;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/* CRM v2 · L8-10 — matrice des droits en lecture seule. Données fictives. */
uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    config(['crm.console_v2' => true]);
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->espace = Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'ws-l810', 'name' => 'WS', 'settings' => []]);
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->espace->id);
});

function l810Compte(string $espaceId, string $role): User
{
    $u = User::create([
        'id' => (string) Str::uuid(), 'email' => Str::uuid() . '@example.test', 'name' => 'Personne factice',
        'password_hash' => password_hash('MotDePasseDeTest12345!', PASSWORD_BCRYPT, ['cost' => 4]),
        'current_workspace_id' => $espaceId, 'first_login_completed_at' => now(),
    ]);
    $u->assignRole($role);

    return $u;
}

test('la réponse a exactement la forme du contrat, avec des libellés en mots simples', function () {
    $r = $this->actingAs(l810Compte($this->espace->id, 'owner'))->getJson('/api/v1/crm/droits')->assertOk()->json();

    expect(array_keys($r))->toBe(['roles', 'permissions'])
        ->and(array_column($r['roles'], 'nom'))->toBe(['owner', 'admin', 'operator', 'viewer'])
        ->and($r['roles'][3]['libelle'])->toBe('Lecteur : lecture seule')
        ->and($r['permissions'])->toContain(['nom' => 'users.manage', 'libelle' => 'Gérer les utilisateurs']);
    foreach ($r['roles'] as $role) {
        expect(array_keys($role))->toBe(['nom', 'libelle', 'permissions'])->and($role['permissions'])->toBeList();
    }
    foreach ($r['permissions'] as $permission) {
        expect(array_keys($permission))->toBe(['nom', 'libelle']);
    }
});

test('aucun mot technique à l’écran, et chaque droit de la base a son libellé simple', function () {
    $r = $this->actingAs(l810Compte($this->espace->id, 'owner'))->getJson('/api/v1/crm/droits')->assertOk()->json();
    $libelles = [...array_column($r['roles'], 'libelle'), ...array_column($r['permissions'], 'libelle')];

    expect(implode(' | ', $libelles))->not->toMatch('/audit|log|llm|router|usage|prox|scrap|workspace|crud|pii/i')
        ->toContain('Voir le journal des actions', 'peut créer et modifier, sans supprimer', 'Configurer les serveurs relais')
        ->and(array_values(array_diff(array_column($r['permissions'], 'nom'), array_keys(LibellesDroits::PERMISSIONS))))->toBe([]);
});

test('chaque libellé est sur SA clé : en échanger deux fait rougir', function () {
    $r = $this->actingAs(l810Compte($this->espace->id, 'owner'))->getJson('/api/v1/crm/droits')->assertOk();

    expect(array_column($r->json('roles'), 'libelle', 'nom'))->toEqual([
        'owner' => 'Propriétaire : accès total',
        'admin' => 'Administrateur : gère l’équipe',
        'operator' => 'Opérateur : peut créer et modifier, sans supprimer',
        'viewer' => 'Lecteur : lecture seule',
    ])->and(array_column($r->json('permissions'), 'libelle', 'nom'))->toEqual([

        'companies.view' => 'Voir les entreprises',
        'companies.create' => 'Créer des entreprises',
        'companies.update' => 'Modifier les entreprises',
        'companies.delete' => 'Supprimer des entreprises',
        'scraping.run' => 'Lancer une collecte',
        'scraping.config' => 'Configurer les sources de collecte',
        'scraping.assist' => 'Préparer une collecte avec l’aide de l’IA (payant)',
        'llm.config' => 'Configurer les moteurs d’IA',
        'llm.view_usage' => 'Voir la consommation des moteurs d’IA',
        'proxies.config' => 'Configurer les serveurs relais',
        'rgpd.view' => 'Voir les demandes RGPD',
        'rgpd.handle' => 'Traiter les demandes RGPD',
        'rgpd.view_pii' => 'Voir en clair les demandes d’effacement (adresse, note, jeton)',
        'workspaces.manage' => 'Gérer les espaces',
        'users.manage' => 'Gérer les utilisateurs',
        'audit.view' => 'Voir le journal des actions',
        'data.export' => 'Exporter les données',
        'contacts.view_pii' => 'Voir les coordonnées complètes',
    ]);
});

test('un droit ajouté plus tard, sans libellé simple, garde sa description', function () {
    DB::table('permissions')->insert(['name' => 'zz.essai', 'guard_name' => 'web', 'description' => 'Droit d’essai', 'created_at' => now(), 'updated_at' => now()]);

    $r = $this->actingAs(l810Compte($this->espace->id, 'owner'))->getJson('/api/v1/crm/droits')->assertOk();

    expect($r->json('permissions'))->toContain(['nom' => 'zz.essai', 'libelle' => 'Droit d’essai']);
});

test('la matrice rendue est celle de la base, y compris après un retrait et pour un rôle sans droit', function () {
    $admin = l810Compte($this->espace->id, 'admin');
    $avant = collect($this->actingAs($admin)->getJson('/api/v1/crm/droits')->assertOk()->json('roles'))->pluck('permissions', 'nom');

    expect($avant['owner'])->toBe(DB::table('permissions')->orderBy('name')->pluck('name')->all())
        ->and($avant['admin'])->toContain('users.manage')->not->toContain('rgpd.handle')
        ->and($avant['operator'])->not->toContain('users.manage')
        ->and($avant['viewer'])->toBe(['companies.view', 'llm.view_usage', 'rgpd.view']);

    // Écrit en SQL, sans purger le cache de Spatie : la réponse doit suivre la base.
    DB::table('role_has_permissions')->where('role_id', DB::table('roles')->where('name', 'viewer')->value('id'))->delete();

    $apres = collect($this->getJson('/api/v1/crm/droits')->assertOk()->json('roles'))->pluck('permissions', 'nom');
    expect($apres['viewer'])->toBe([])->and($apres['admin'])->toBe($avant['admin']);
});

test('un rôle propre à un espace n’apparaît pas', function () {
    DB::table('roles')->insert(['name' => 'role-prive', 'guard_name' => 'web', 'team_id' => $this->espace->id,
        'created_at' => now(), 'updated_at' => now()]);

    $r = $this->actingAs(l810Compte($this->espace->id, 'owner'))->getJson('/api/v1/crm/droits')->assertOk();

    expect($r->json('roles.*.nom'))->not->toContain('role-prive');
});

test('operator et viewer reçoivent 403, un visiteur 401', function () {
    $this->getJson('/api/v1/crm/droits')->assertUnauthorized();
    foreach (['operator', 'viewer'] as $role) {
        $this->actingAs(l810Compte($this->espace->id, $role))->getJson('/api/v1/crm/droits')->assertForbidden();
    }
});

test('console fermée : 404', function () {
    config(['crm.console_v2' => false]);

    $this->actingAs(l810Compte($this->espace->id, 'owner'))->getJson('/api/v1/crm/droits')->assertNotFound();
});

test('aucune route d’écriture : une seule route, en GET, gardée par users.manage', function () {
    $routes = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($r) => str_starts_with($r->uri(), 'api/v1/crm/droits'))->values();

    expect($routes)->toHaveCount(1)
        ->and($routes[0]->methods())->toBe(['GET', 'HEAD'])
        ->and($routes[0]->gatherMiddleware())->toContain('permission:users.manage');

    $source = (string) file_get_contents(app_path('Http/Controllers/Api/Crm/DroitsController.php'));
    expect($source)->toContain('role_has_permissions') // témoin : le bon fichier est lu
        ->not->toMatch('/(insert|update|upsert|delete|truncate|statement|unprepared|syncPermissions|syncRoles|givePermissionTo|revokePermissionTo|assignRole|removeRole)\w*\s*\(/i');
});
