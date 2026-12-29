<?php

use App\Crm\Journal\LectureJournal;
use App\Models\User;
use App\Models\Workspace;
use Carbon\Carbon;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/* CRM v2 · L8-04 — API du journal (curseur, filtres). Données fictives, instants en UTC. */
uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-22 12:00:00', 'UTC'));
    config(['crm.console_v2' => true]);
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->a = Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'ws-j84a', 'name' => 'A', 'settings' => []]);
    $this->b = Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'ws-j84b', 'name' => 'B', 'settings' => []]);
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->a->id);
});

afterEach(fn () => Carbon::setTestNow());

function j84Compte(string $espaceId, string $role): User
{
    $u = User::create([
        'id' => (string) Str::uuid(), 'email' => Str::uuid() . '@example.test', 'name' => 'Personne factice',
        'password_hash' => Hash::make('MotDePasseDeTest12345!'), 'current_workspace_id' => $espaceId,
        'first_login_completed_at' => now(),
    ]);
    $u->assignRole($role);

    return $u;
}

function j84Evt(string $espace, string $action, string $quand, ?string $acteur = null, array $ctx = [], string $type = 'user', ?string $id = '1'): int
{
    return (int) DB::table('business_events')->insertGetId([
        'workspace_id' => $espace, 'actor_user_id' => $acteur, 'action' => $action, 'resource_type' => $type,
        'resource_id' => $id, 'context' => json_encode($ctx), 'created_at' => $quand . '+00',
    ]);
}

test('le curseur est stable quand plusieurs lignes ont le même instant', function () {
    $this->actingAs(j84Compte($this->a->id, 'admin'));
    for ($i = 0; $i < 5; $i++) {
        j84Evt($this->a->id, 'zz.egal', '2026-12-20 10:00:00');
    }
    $vus = [];
    $url = '/api/v1/crm/journal?par_page=2';
    for ($tour = 0; $tour < 5 && $url; $tour++) {
        $r = $this->getJson($url)->assertOk();
        foreach ($r->json('data') as $l) {
            $vus[] = $l['id'];
        }
        $url = $r->json('suivant') ? '/api/v1/crm/journal?par_page=2&avant=' . urlencode($r->json('suivant')) : null;
    }
    expect($vus)->toHaveCount(5)->and(array_unique($vus))->toHaveCount(5)
        ->and($vus)->toBe(collect($vus)->sortDesc()->values()->all());
});

test('aucun count(*) n’est émis et la forme de la réponse est celle du contrat', function () {
    $admin = j84Compte($this->a->id, 'admin');
    $this->actingAs($admin);
    j84Evt($this->a->id, 'role.change', '2026-12-20 10:00:00', (string) $admin->id, ['avant' => 'viewer']);
    $requetes = [];
    DB::listen(function ($q) use (&$requetes) {
        $requetes[] = $q->sql;
    });

    $r = $this->getJson('/api/v1/crm/journal')->assertOk();

    expect(collect($requetes)->filter(fn ($s) => preg_match('/count\s*\(/i', $s) === 1))->toBeEmpty();
    $l = $r->json('data.0');
    expect($l['action'])->toBe('role.change')->and($l['acteur']['id'])->toBe((string) $admin->id)
        ->and($l['ressource'])->toBe(['type' => 'user', 'id' => '1'])->and($l['details']['avant'])->toBe('viewer')
        ->and($l['le'])->toBe('2026-12-20T10:00:00Z')->and($r->json('suivant'))->toBeNull();
});

test('l’espace B est invisible depuis A, y compris sous le rôle applicatif', function () {
    $this->actingAs(j84Compte($this->a->id, 'admin'));
    j84Evt($this->a->id, 'zz.a', '2026-12-20 10:00:00');
    j84Evt($this->b->id, 'zz.b', '2026-12-20 11:00:00');

    expect(collect($this->getJson('/api/v1/crm/journal')->assertOk()->json('data'))->pluck('action')->all())->toBe(['zz.a']);

    $role = '"' . str_replace('"', '""', (string) config('database.connections.pgsql_app.username')) . '"';
    $vues = DB::transaction(function () use ($role) {
        DB::statement("SET LOCAL ROLE {$role}");
        DB::statement("SELECT set_config('app.current_workspace_id', ?, true)", [$this->a->id]);
        $p = app(LectureJournal::class)->page((string) $this->a->id, [], null, 50, false);
        DB::statement('RESET ROLE');

        return collect($p['data'])->pluck('action')->all();
    });
    expect($vues)->toBe(['zz.a']);
});

test('operator et viewer reçoivent 403, un admin reçoit 200', function () {
    $this->actingAs(j84Compte($this->a->id, 'operator'));
    $this->getJson('/api/v1/crm/journal')->assertForbidden();
    $this->actingAs(j84Compte($this->a->id, 'viewer'));
    $this->getJson('/api/v1/crm/journal')->assertForbidden();
    $this->actingAs(j84Compte($this->a->id, 'admin'));
    $this->getJson('/api/v1/crm/journal')->assertOk();
});

test('adresses masquées sans contacts.view_pii, lisibles avec', function () {
    $admin = j84Compte($this->a->id, 'viewer');
    $admin->givePermissionTo('audit.view', 'contacts.view_pii');
    j84Evt($this->a->id, 'compte.invite', '2026-12-20 10:00:00', null, ['email' => 'prenom.nom@example.test', 'ip' => '203.0.113.7', 'note' => 'ok']);

    $this->actingAs($admin);
    $d = $this->getJson('/api/v1/crm/journal')->assertOk()->json('data.0.details');
    expect($d['email'])->toBe('prenom.nom@example.test')->and($d['ip'])->toBe('203.0.113.7');

    $admin->revokePermissionTo('contacts.view_pii');
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $d = $this->actingAs($admin->fresh())->getJson('/api/v1/crm/journal')->assertOk()->json('data.0.details');
    expect($d['email'])->toBe('p***@example.test')->and($d['ip'])->toBe('***')->and($d['note'])->toBe('ok');
});

test('par_page=101 donne 422, par_page=100 passe', function () {
    $this->actingAs(j84Compte($this->a->id, 'admin'));
    $this->getJson('/api/v1/crm/journal?par_page=101')->assertStatus(422);
    $this->getJson('/api/v1/crm/journal?par_page=0')->assertStatus(422);
    $this->getJson('/api/v1/crm/journal?par_page=100')->assertOk();
    $this->getJson('/api/v1/crm/journal?avant=pas-un-curseur')->assertStatus(422);
});

test('filtres acteur, action, ressource et période (bornes en UTC)', function () {
    $admin = j84Compte($this->a->id, 'admin');
    $this->actingAs($admin);
    j84Evt($this->a->id, 'zz.x', '2026-12-19 23:59:59', (string) $admin->id, [], 'user', '7');
    j84Evt($this->a->id, 'zz.y', '2026-12-20 00:00:00', null, [], 'company', '8');
    j84Evt($this->a->id, 'zz.z', '2026-12-20 23:59:59', null, [], 'company', '9');
    j84Evt($this->a->id, 'zz.w', '2026-12-21 00:00:00', null, [], 'company', '9');
    $actions = fn (string $q) => collect($this->getJson('/api/v1/crm/journal?' . $q)->assertOk()->json('data'))->pluck('action')->sort()->values()->all();

    expect($actions('du=2026-12-20&au=2026-12-20'))->toBe(['zz.y', 'zz.z'])
        ->and($actions('acteur=' . $admin->id))->toBe(['zz.x'])
        ->and($actions('action=zz.w'))->toBe(['zz.w'])
        ->and($actions('ressource=company:9'))->toBe(['zz.w', 'zz.z']);
});

test('« par » est rendu par un nom ; un compte d’un autre espace reste inconnu', function () {
    $admin = j84Compte($this->a->id, 'admin');
    $etranger = j84Compte($this->b->id, 'admin');
    $etranger->update(['name' => 'Nom Etranger']);
    j84Evt($this->a->id, 'contact.ajoute', '2026-12-20 10:00:00', null, ['par' => (string) $admin->id]);
    j84Evt($this->a->id, 'contact.ajoute', '2026-12-20 09:00:00', null, ['par' => (string) $etranger->id]);
    j84Evt($this->a->id, 'contact.ajoute', '2026-12-20 08:00:00', null, ['par' => 'systeme']);

    expect($this->actingAs($admin)->getJson('/api/v1/crm/journal')->assertOk()->json('data.*.details.par'))->toBe(['Personne factice', 'Compte inconnu', 'systeme']);
});

test('une action qui n a pas la forme d un code du serveur est refusee', function () {
    $this->actingAs(j84Compte($this->a->id, 'admin'));
    foreach (['Contact ajouté', 'contact.ajoute;', 'contact..ajoute', '.contact'] as $action) {
        $this->getJson('/api/v1/crm/journal?action=' . urlencode($action))->assertStatus(422)->assertJsonValidationErrors('action');
    }
});
