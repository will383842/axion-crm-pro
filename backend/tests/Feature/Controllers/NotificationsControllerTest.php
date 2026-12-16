<?php

use App\Models\User;
use App\Models\Workspace;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function makeNotifUser(): User
{
    $workspace = Workspace::create([
        'id' => (string) Str::uuid(),
        'slug' => 'notif-ws-' . Str::random(6),
        'name' => 'Notif WS',
    ]);

    return accorderLectureEspace(User::create([
        'id' => (string) Str::uuid(),
        'email' => 'notif' . Str::random(4) . '@test.local',
        'name' => 'Notif User',
        'password_hash' => Hash::make('SomePass!1234'),
        'current_workspace_id' => $workspace->id,
        'first_login_completed_at' => now(),
    ]));
}

/**
 * Le meme compte, mais porteur d'un role -- constat P5-35-006.
 *
 * `makeNotifUser()` ne pose AUCUN role. C'etait sans consequence tant qu'aucune
 * route n'exigeait de permission ; le commit 46848d4 a pose `audit.view` sur
 * GET /api/v1/audit-logs, et ce fichier s'est mis a rougir sans avoir ete
 * touche par la branche.
 *
 * Ce rouge est LA PREUVE QUE LA GARDE MARCHE. La pente naturelle serait de
 * relacher la route pour reverdir le test : ce serait rouvrir la fuite que le
 * correctif vient de fermer. On donne donc un role au test.
 *
 * Spatie tourne en mode « teams » : le role est attribue PAR espace de travail,
 * d'ou `setPermissionsTeamId()` avant `assignRole()`.
 */
function makeNotifUserAvecRole(string $role = 'admin'): User
{
    $u = makeNotifUser();
    setPermissionsTeamId($u->current_workspace_id);
    $u->assignRole($role);

    return $u;
}

test('GET /notifications sans auth → 401', function () {
    $this->getJson('/api/v1/notifications')->assertUnauthorized();
});

test('GET /notifications authentifié → OK', function () {
    $u = makeNotifUser();
    $this->actingAs($u)->getJson('/api/v1/notifications')->assertOk()->assertJsonStructure(['data']);
});

// 2026-08-23 — 🔴 CE TEST NE MESURAIT PAS CE QU'IL CROYAIT. Il attendait 501
// sur l'identifiant `1`, mais `notifications.id` est un UUID : la methode
// s'appelait `markRead(int $n)` et levait une TypeError. La route rendait donc
// **500**, et le 501 n'a jamais ete atteint. Le test passait parce que... il ne
// passait pas : il figeait un comportement qui n'existait pas.
// Elle est ecrite desormais, et `1` n'est pas un UUID -> 404.
test('POST /notifications/1/read : un identifiant non-UUID rend 404, pas une erreur serveur', function () {
    $u = makeNotifUser();
    $this->actingAs($u)->postJson('/api/v1/notifications/1/read')->assertNotFound();
});

test('POST /notifications/read-all marque les notifications et rend un compte', function () {
    $u = makeNotifUser();
    $this->actingAs($u)->postJson('/api/v1/notifications/read-all')
        ->assertOk()
        ->assertJsonStructure(['marked']);
});

test('GET /saved-views authentifié → OK liste vide', function () {
    // `GET /saved-views` exige `companies.view` depuis F36-001 : les vues
    // sauvegardees sont des filtres SUR les entreprises. Meme raison qu'au
    // commentaire de `makeNotifUserAvecRole()` ci-dessus — on donne le role,
    // on ne relache pas la route.
    //
    // Le semis est LOCAL au test, comme dans les deux tests voisins : les roles
    // doivent exister avant l'attribution, et ce fichier ne seme pas en
    // `beforeEach`.
    $this->seed(PermissionsAndRolesSeeder::class);
    $u = makeNotifUserAvecRole();
    $this->actingAs($u)->getJson('/api/v1/saved-views')->assertOk();
});

test('GET /tags authentifié → OK', function () {
    $u = makeNotifUser();
    $this->actingAs($u)->getJson('/api/v1/tags')->assertOk();
});

test('GET /audit-logs avec la permission audit.view -> OK', function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    $u = makeNotifUserAvecRole('admin');
    $this->actingAs($u)->getJson('/api/v1/audit-logs')->assertOk();
});

test('P5-35-006 -- GET /audit-logs SANS la permission audit.view -> 403', function () {
    // Le pendant du test ci-dessus, et la raison pour laquelle on ne relache
    // pas la route : un compte authentifie mais sans `audit.view` ne doit pas
    // atteindre le journal d'audit. Sans cette assertion, un futur relachement
    // de la route reverdirait ce fichier sans que personne ne le voie passer.
    $this->seed(PermissionsAndRolesSeeder::class);
    $u = makeNotifUser();
    $this->actingAs($u)->getJson('/api/v1/audit-logs')->assertForbidden();
});

test('GET /llm/use-cases authentifié → OK', function () {
    $u = makeNotifUser();
    $this->actingAs($u)->getJson('/api/v1/llm/use-cases')->assertOk();
});

test('GET /llm/usage authentifié → OK', function () {
    $u = makeNotifUser();
    $this->actingAs($u)->getJson('/api/v1/llm/usage')->assertOk();
});

test('GET /llm/usage/summary authentifié → OK', function () {
    $u = makeNotifUser();
    $this->actingAs($u)->getJson('/api/v1/llm/usage/summary')->assertOk();
});

test('GET /proxy-providers authentifié → OK', function () {
    $u = makeNotifUser();
    $this->actingAs($u)->getJson('/api/v1/proxy-providers')->assertOk();
});

test('GET /rotations authentifié → OK', function () {
    $u = makeNotifUser();
    $this->actingAs($u)->getJson('/api/v1/rotations')->assertOk();
});

test('GET /ai-act/register authentifié → OK', function () {
    $u = makeNotifUser();
    $this->actingAs($u)->getJson('/api/v1/ai-act/register')->assertOk();
});

test('GET /scraper-runs authentifié → OK', function () {
    $u = makeNotifUser();
    $this->actingAs($u)->getJson('/api/v1/scraper-runs')->assertOk();
});

test('GET /contacts authentifié → OK', function () {
    $u = makeNotifUser();
    $this->actingAs($u)->getJson('/api/v1/contacts')->assertOk();
});
