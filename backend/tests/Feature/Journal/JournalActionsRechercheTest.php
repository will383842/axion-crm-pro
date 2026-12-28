<?php

/** Journal des actions : pages, recherche et gravité calculées par le serveur, sur tout le journal de l'espace. Données fictives. */

use App\Models\User;
use App\Models\Workspace;
use App\Services\Audit\AuditHashChain;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    config(['services.audit.hash_chain_secret' => 'valeur-factice-' . str_repeat('j4', 10)]);
    $this->seed(PermissionsAndRolesSeeder::class);
    [$this->a, $this->compte] = jarCompte('Alice Fictive');
    [$this->b, $this->voisin] = jarCompte('Bob Fictif');
    $this->actingAs($this->compte);
});

/** @return array{0: string, 1: User} */
function jarCompte(string $nom): array
{
    $ws = (string) Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'jar-' . Str::lower(Str::random(8)), 'name' => 'WS'])->id;
    $u = User::create(['id' => (string) Str::uuid(), 'email' => Str::random(8) . '@jar.test', 'name' => $nom, 'password_hash' => 'x', 'current_workspace_id' => $ws, 'first_login_completed_at' => now()]);
    setPermissionsTeamId($ws);
    $u->assignRole('admin');

    return [$ws, $u];
}

function jarLigne(string $ws, array $plus = [], int $fois = 1): void
{
    foreach (range(1, $fois) as $_) {
        (new AuditHashChain)->record($plus + ['workspace_id' => $ws, 'method' => 'POST', 'path' => 'api/v1/tags', 'status' => 200, 'ip' => null]);
    }
}

/** @return array{total: int, chemins: list<string>} */
function jarLire(array $params): array
{
    $r = test()->getJson('/api/v1/audit-logs?' . http_build_query($params))->assertOk()->assertJsonMissingPath('degraded');

    return ['total' => $r->json('meta.total'), 'chemins' => array_values(array_unique(array_column($r->json('data'), 'path')))];
}

test('la recherche porte sur tout le journal, pas sur la première page', function () {
    jarLigne($this->a, [], 3);
    jarLigne($this->a, ['path' => 'api/v1/contacts/4'], 60);
    jarLigne($this->b, [], 2);

    expect($this->getJson('/api/v1/audit-logs')->json('meta'))->toMatchArray(['total' => 63, 'last_page' => 2, 'per_page' => 50])
        ->and($this->getJson('/api/v1/audit-logs?page=2')->json('data'))->toHaveCount(13)
        // Le mot français « Étiquettes » est traduit par l'écran en rubrique d'adresse.
        ->and(jarLire(['q' => 'étiquettes', 'rubriques' => ['tags']]))->toBe(['total' => 3, 'chemins' => ['api/v1/tags']])
        ->and(jarLire(['q' => 'contacts/4'])['total'])->toBe(60);
});

test('la recherche trouve un code, une adresse IP et un auteur de l’espace', function () {
    jarLigne($this->a, ['method' => 'GDPR_ERASURE', 'path' => '/internal/gdpr/erase']);
    jarLigne($this->a, ['ip' => '203.0.113.9', 'path' => 'api/v1/users']);
    jarLigne($this->a, ['user_id' => $this->compte->id, 'path' => 'api/v1/media']);
    jarLigne($this->a, ['user_id' => $this->voisin->id, 'path' => 'api/v1/audiences']);

    expect(jarLire(['q' => 'effacement', 'evenements' => ['GDPR_ERASURE']])['chemins'])->toBe(['/internal/gdpr/erase'])
        ->and(jarLire(['q' => 'gdpr_er'])['total'])->toBe(1)
        ->and(jarLire(['q' => '203.0.113'])['chemins'])->toBe(['api/v1/users'])
        ->and(jarLire(['q' => 'alice'])['chemins'])->toBe(['api/v1/media'])
        ->and(jarLire(['q' => 'bob'])['total'])->toBe(0) // un compte étranger n'est pas nommé : il ne se cherche pas non plus
        ->and(jarLire(['q' => '%'])['total'])->toBe(0);
});

test('une rubrique trouve aussi les gestes métier, écrits sans le préfixe de l’API', function () {
    jarLigne($this->a, ['method' => 'PROSPECT_APPORTEUR_OPPOSE', 'path' => 'prospects-apporteurs/11111111']);
    jarLigne($this->a, ['path' => 'api/v1/prospects-apporteurs/11111111']);
    jarLigne($this->a, ['path' => 'api/v1/prospects-segments']);
    expect(jarLire(['q' => 'à démarcher', 'rubriques' => ['prospects-apporteurs']])['total'])->toBe(2);
});

test('un mot qui vise les connexions les trouve par leur adresse exacte', function () {
    jarLigne($this->a, ['path' => 'api/v1/auth/login']);
    jarLigne($this->a, ['path' => 'api/v1/auth/logout']);
    expect(jarLire(['q' => 'connexion', 'chemins' => ['api/v1/auth/login']])['chemins'])->toBe(['api/v1/auth/login']);
});

test('la gravité se filtre au serveur, avec les mêmes bornes que l’écran', function () {
    foreach ([200, 204, 403, 422, 500] as $code) {
        jarLigne($this->a, ['status' => $code]);
    }
    expect(jarLire(['gravite' => 'info'])['total'])->toBe(2)
        ->and(jarLire(['gravite' => 'error'])['total'])->toBe(2)
        ->and(jarLire(['gravite' => 'critical'])['total'])->toBe(1);
});

test('un filtre inconnu est refusé, et ne vide pas le journal en silence', function () {
    $this->getJson('/api/v1/audit-logs?gravite=warning')->assertStatus(422);
    $this->getJson('/api/v1/audit-logs?' . http_build_query(['rubriques' => ['a/b']]))->assertStatus(422);
});

test('la recherche ne sort jamais de l’espace', function () {
    jarLigne($this->b, ['path' => 'api/v1/secret-voisin']);
    foreach ([['q' => 'secret'], ['q' => 'x', 'rubriques' => ['secret-voisin']], ['q' => 'x', 'evenements' => ['POST']], ['gravite' => 'info']] as $params) {
        expect(jarLire($params)['total'])->toBe(0);
    }
});
