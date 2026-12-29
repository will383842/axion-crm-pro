<?php

use App\Models\User;
use App\Models\Workspace;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/* CRM v2 · L8-07 — historique des connexions (écriture et API). Données fictives. */
uses(TestCase::class, RefreshDatabase::class);

const L807_IP = '10.20.30.47';

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-22 12:00:00', 'UTC'));
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->espace = l807Espace('a');
    $this->withServerVariables(['REMOTE_ADDR' => L807_IP]);
});

afterEach(fn () => Carbon::setTestNow());

function l807Espace(string $suffixe): Workspace
{
    return Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'ws-l807' . $suffixe, 'name' => 'WS', 'settings' => []]);
}

function l807Compte(string $espaceId, string $role): User
{
    $u = User::create([
        'id' => (string) Str::uuid(), 'email' => Str::uuid() . '@example.test', 'name' => 'Personne factice',
        'password_hash' => Hash::make('MotDePasseDeTest12345!'), 'current_workspace_id' => $espaceId,
        'first_login_completed_at' => now(),
    ]);
    setPermissionsTeamId($espaceId);
    $u->assignRole($role);
    DB::table('user_workspaces')->insert([
        'user_id' => $u->id, 'workspace_id' => $espaceId, 'role_slug' => $role, 'invited_at' => now(), 'joined_at' => now(),
    ]);

    return $u;
}

/** Requête d'entrée telle que l'écran l'émet (domaine « stateful », jeton CSRF, navigateur). */
function l807Poster(mixed $t, string $chemin, array $corps): mixed
{
    $domaine = trim((string) (array_values(array_filter((array) config('sanctum.stateful')))[0] ?? 'localhost'));

    return $t->withHeaders(['Origin' => 'https://' . $domaine, 'X-CSRF-TOKEN' => 'csrf-fictif', 'User-Agent' => 'Essai (Windows NT 10.0) Firefox/140.0 texte-libre'])
        ->withSession(['_token' => 'csrf-fictif'])->postJson($chemin, $corps);
}

function l807Connexion(mixed $t, User $u, string $motDePasse = 'MotDePasseDeTest12345!'): mixed
{
    return l807Poster($t, '/api/v1/auth/login', ['email' => $u->email, 'password' => $motDePasse]);
}

function l807Lignes(): mixed
{
    return DB::table('business_events')->where('action', 'connexion')->get();
}

/** Lignes d'historique déjà écrites, une par minute (la plus récente en dernier). */
function l807Semer(User $u, string $espaceId, int $nb): void
{
    foreach (range(1, $nb) as $i) {
        DB::table('business_events')->insert([
            'workspace_id' => $espaceId, 'actor_user_id' => $u->id, 'action' => 'connexion',
            'resource_type' => 'user', 'resource_id' => $u->id, 'created_at' => now()->addMinutes($i),
            'context' => json_encode(['methode' => 'mot_de_passe', 'appareil' => "essai {$i}", 'empreinte_ip' => 'abcdef0123456789']),
        ]);
    }
}

test('connexion réussie : une ligne, sans IP ni navigateur en clair', function () {
    $moi = l807Compte($this->espace->id, 'viewer');

    l807Connexion($this, $moi)->assertOk();

    $lignes = l807Lignes();
    expect($lignes)->toHaveCount(1)
        ->and($lignes[0]->workspace_id)->toBe((string) $this->espace->id)
        ->and($lignes[0]->actor_user_id)->toBe((string) $moi->id)
        ->and($lignes[0]->resource_id)->toBe((string) $moi->id);
    $contexte = json_decode((string) $lignes[0]->context, true);
    expect($contexte)->toHaveKeys(['methode', 'appareil', 'empreinte_ip'])->toHaveCount(3)
        ->and($contexte['methode'])->toBe('mot_de_passe')
        ->and($contexte['appareil'])->toBe('Firefox sur Windows')
        ->and($contexte['empreinte_ip'])->toMatch('/^[0-9a-f]{32}$/')
        ->and((string) $lignes[0]->context)->not->toContain(L807_IP)->not->toContain('@')->not->toContain('texte-libre');
});

test('connexion par lien magique : une ligne, méthode « lien_magique »', function () {
    $moi = l807Compte($this->espace->id, 'viewer');
    $jeton = Str::random(64);
    DB::table('magic_links')->insert([
        'id' => (string) Str::uuid(), 'user_id' => $moi->id, 'email' => $moi->email, 'token_hash' => hash('sha256', $jeton),
        'expires_at' => now()->addMinutes(10), 'created_at' => now(),
    ]);

    l807Poster($this, '/api/v1/auth/magic-link/verify', ['token' => $jeton])->assertOk();

    expect(l807Lignes())->toHaveCount(1)
        ->and((string) l807Lignes()[0]->context)->toContain('lien_magique');
});

test('échec de connexion : aucune ligne métier', function () {
    l807Connexion($this, l807Compte($this->espace->id, 'viewer'), 'mauvais')->assertStatus(422);

    expect(l807Lignes())->toHaveCount(0);
});

test('journal en échec : la connexion réussit quand même', function () {
    $moi = l807Compte($this->espace->id, 'viewer');
    DB::unprepared(<<<'SQL'
        CREATE FUNCTION zz_l807_echec() RETURNS trigger AS $f$ BEGIN RAISE EXCEPTION 'journal simulé en échec'; END $f$ LANGUAGE plpgsql;
        CREATE TRIGGER zz_l807 BEFORE INSERT ON business_events FOR EACH ROW EXECUTE FUNCTION zz_l807_echec();
    SQL);

    l807Connexion($this, $moi)->assertOk()->assertJsonPath('user.id', (string) $moi->id);

    expect(l807Lignes())->toHaveCount(0);
});

test('compte sans espace courant : la connexion réussit, sans ligne', function () {
    $moi = l807Compte($this->espace->id, 'viewer');
    DB::table('users')->where('id', $moi->id)->update(['current_workspace_id' => null]);

    l807Connexion($this, $moi)->assertOk();

    expect(l807Lignes())->toHaveCount(0);
});

test('mes connexions : les miennes seulement, 30 au plus, de la plus récente à la plus ancienne, sans IP', function () {
    $moi = l807Compte($this->espace->id, 'viewer');
    l807Semer($moi, $this->espace->id, 35);
    l807Semer(l807Compte($this->espace->id, 'viewer'), $this->espace->id, 2);

    $r = $this->actingAs($moi)->getJson('/api/v1/auth/connexions')->assertOk()->assertJsonCount(30, 'data');

    expect($r->json('data.0'))->toHaveKeys(['id', 'le', 'methode', 'appareil'])->toHaveCount(4)
        ->and($r->json('data.0.appareil'))->toBe('essai 35')
        ->and($r->json('data.0.le'))->toBe('2026-12-22T12:35:00Z')
        ->and($r->json('data.29.appareil'))->toBe('essai 6')
        ->and($r->getContent())->not->toContain('abcdef0123456789');
});

test('pagination bornée : par_page de 1 à 30', function () {
    $moi = l807Compte($this->espace->id, 'viewer');
    l807Semer($moi, $this->espace->id, 5);

    $this->actingAs($moi)->getJson('/api/v1/auth/connexions?par_page=2')->assertOk()->assertJsonCount(2, 'data');
    $this->getJson('/api/v1/auth/connexions?par_page=31')->assertStatus(422);
    $this->getJson('/api/v1/auth/connexions?par_page=0')->assertStatus(422);
});

test('mes connexions : non authentifié → 401', function () {
    $this->getJson('/api/v1/auth/connexions')->assertUnauthorized();
});

test('un responsable voit celles d’un compte de son espace, pas celles écrites dans un autre espace', function () {
    $cible = l807Compte($this->espace->id, 'viewer');
    l807Semer($cible, $this->espace->id, 2);
    l807Semer($cible, l807Espace('b')->id, 3);

    $this->actingAs(l807Compte($this->espace->id, 'admin'))
        ->getJson('/api/v1/users/' . $cible->id . '/connexions')->assertOk()->assertJsonCount(2, 'data');
});

test('les connexions d’un propriétaire : un administrateur reçoit 403, un propriétaire les lit', function () {
    $proprietaire = l807Compte($this->espace->id, 'owner');
    l807Semer($proprietaire, $this->espace->id, 2);

    $this->actingAs(l807Compte($this->espace->id, 'admin'))
        ->getJson('/api/v1/users/' . $proprietaire->id . '/connexions')->assertForbidden();
    $this->actingAs($proprietaire)
        ->getJson('/api/v1/users/' . $proprietaire->id . '/connexions')->assertOk()->assertJsonCount(2, 'data');
});

test('compte d’un autre espace, ou appartenance révoquée : 404', function () {
    $admin = l807Compte($this->espace->id, 'admin');
    $etranger = l807Compte(l807Espace('c')->id, 'viewer');
    $parti = l807Compte($this->espace->id, 'viewer');
    DB::table('user_workspaces')->where('user_id', $parti->id)->update(['revoked_at' => now()]);

    $this->actingAs($admin)->getJson('/api/v1/users/' . $etranger->id . '/connexions')->assertNotFound();
    $this->getJson('/api/v1/users/' . $parti->id . '/connexions')->assertNotFound();
});

test('sans users.manage : 403', function () {
    $cible = l807Compte($this->espace->id, 'viewer');

    $this->actingAs(l807Compte($this->espace->id, 'operator'))
        ->getJson('/api/v1/users/' . $cible->id . '/connexions')->assertForbidden();
});

test('identifiant de compte mal formé : 404, pas 500', function () {
    $this->actingAs(l807Compte($this->espace->id, 'admin'))
        ->getJson('/api/v1/users/abc/connexions')->assertNotFound();
});

test('santé du système : un viewer n’y lit ni les connexions d’un collègue, ni aucun contexte', function () {
    Cache::flush();
    $collegue = l807Compte($this->espace->id, 'admin');
    l807Connexion($this, $collegue)->assertOk();
    expect(l807Lignes())->toHaveCount(1);
    $this->flushSession(); // la session du collègue ne doit pas servir au viewer
    DB::table('business_events')->insert([
        'workspace_id' => $this->espace->id, 'action' => 'audience.refreshed', 'resource_type' => 'audience',
        'resource_id' => '2', 'created_at' => now(), 'context' => json_encode(['detail' => 'contexte-fictif']),
    ]);

    // La page est réservée au propriétaire (`workspaces.manage`) : le viewer n'y lit plus rien.
    $this->actingAs(l807Compte($this->espace->id, 'viewer'))->getJson('/api/v1/observability/summary')->assertForbidden();

    // Et ce que le propriétaire y lit ne porte ni connexion ni contexte.
    $this->flushSession();
    app('auth')->forgetGuards();
    $r = $this->actingAs(l807Compte($this->espace->id, 'owner'))->getJson('/api/v1/observability/summary')->assertOk();

    // Témoin : l'événement métier, lui, est bien rendu.
    expect(array_column($r->json('data.recent_events'), 'action'))->toBe(['audience.refreshed'])
        ->and($r->json('data.recent_events.0'))->not->toHaveKey('context')
        ->and($r->getContent())->not->toContain('empreinte_ip')->not->toContain('contexte-fictif')
        ->not->toContain((string) $collegue->id);
});
