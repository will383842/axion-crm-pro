<?php

use App\Crm\Collecte\OppositionParCanal;
use App\Models\User;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
 * V2-14 — segments de contacts par canal (aperçu, création). Données inventées (exemple.test, numéros fictifs), aucun envoi.
 */
uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    config()->set('crm.provenance_tiers.cle_empreinte_telephone', str_repeat('k', 32));
});

/** @return array{0: string, 1: string} */
function psEspace(): array
{
    $ws = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $ws, 'name' => 'Ps', 'slug' => 'ps-' . substr($ws, 0, 8), 'created_at' => now(), 'updated_at' => now()]);
    $site = (string) Str::uuid();
    DB::table('collecte_sites')->insert(['id' => $site, 'workspace_id' => $ws, 'domaine' => 's-' . substr($site, 0, 8) . '.exemple.test']);

    return [$ws, $site];
}

function psCompte(string $espace, string $role): User
{
    $u = User::create([
        'id' => (string) Str::uuid(), 'email' => 'u-' . Str::random(8) . '@exemple.test', 'name' => 'Compte test',
        'password_hash' => password_hash('MotDePasseDeTest2026!', PASSWORD_BCRYPT, ['cost' => 4]),
        'current_workspace_id' => $espace, 'first_login_completed_at' => now(),
    ]);
    DB::table('user_workspaces')->insert(['user_id' => $u->id, 'workspace_id' => $espace, 'role_slug' => $role]);
    setPermissionsTeamId($espace);
    $u->assignRole($role);

    return $u;
}

/** @param array<string, mixed> $plus */
function psFiche(string $ws, string $site, array $plus = []): string
{
    $id = (string) Str::uuid();
    DB::table('commerciaux_collectes')->insert($plus + ['id' => $id, 'workspace_id' => $ws, 'site_id' => $site, 'url' => 'https://exemple.test/a/' . Str::lower(Str::random(8)), 'moteur' => 'http']);

    return $id;
}

test('1 sans session : 401 ; viewer : 403 ; chaque route porte une permission', function () {
    $this->postJson('/api/v1/prospects-segments/apercu', [])->assertStatus(401);
    $this->postJson('/api/v1/prospects-segments', [])->assertStatus(401);
    [$ws] = psEspace();
    $v = psCompte($ws, 'viewer');
    $this->actingAs($v)->postJson('/api/v1/prospects-segments/apercu', ['canal' => 'appel'])->assertForbidden();
    $this->actingAs($v)->postJson('/api/v1/prospects-segments', ['canal' => 'appel', 'nom' => 'x'])->assertForbidden();
    $vues = 0;
    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (str_starts_with($route->uri(), 'api/v1/prospects-segments')) {
            $vues++;
            expect(collect($route->gatherMiddleware())->contains(fn ($m) => is_string($m) && str_starts_with($m, 'permission:')), $route->uri())->toBeTrue();
        }
    }
    expect($vues)->toBe(2);
});

test('2 opposés exclus du compte ; l\'aperçu ne rend que des nombres', function () {
    [$ws, $site] = psEspace();
    $u = psCompte($ws, 'admin');
    psFiche($ws, $site, ['telephone' => '+33612345701', 'departement' => '38']);
    psFiche($ws, $site, ['telephone' => '+33612345702', 'departement' => '38']);
    $opposee = psFiche($ws, $site, ['telephone' => '+33612345703', 'departement' => '38']);
    (new OppositionParCanal)->enregistrer($ws, $opposee, 'appel', 'demande_personne');
    psFiche($ws, $site, ['telephone' => '+33612345704', 'departement' => '69']); // autre département

    $r = $this->actingAs($u)->postJson('/api/v1/prospects-segments/apercu', ['canal' => 'appel', 'criteres' => ['departement' => ['38']]])->assertOk();
    $r->assertJsonPath('data.compte', 2)->assertJsonPath('data.correspondants', 3)->assertJsonPath('data.exclus', 1)->assertJsonPath('data.appels_plus_tard', true);
    expect(json_encode($r->json()))->not->toContain('+336')->not->toContain('exemple.test/a/');

    // l'opposition ne vaut que pour son canal : le SMS (préparé) garde la fiche
    $this->actingAs($u)->postJson('/api/v1/prospects-segments/apercu', ['canal' => 'sms', 'criteres' => ['departement' => '38']])
        ->assertOk()->assertJsonPath('data.compte', 3)->assertJsonPath('data.prepare', true)->assertJsonPath('data.appels_plus_tard', false);
});

test('3 canal inconnu ou critère inconnu : 422 affiché', function () {
    [$ws] = psEspace();
    $u = psCompte($ws, 'admin');
    $this->actingAs($u)->postJson('/api/v1/prospects-segments/apercu', ['canal' => 'fax'])->assertStatus(422)->assertJsonValidationErrors(['canal']);
    $this->actingAs($u)->postJson('/api/v1/prospects-segments/apercu', ['canal' => 'email', 'criteres' => ['couleur' => 'bleu']])
        ->assertStatus(422)->assertJsonValidationErrors(['criteres.couleur']);
    $this->actingAs($u)->postJson('/api/v1/prospects-segments/apercu', ['canal' => 'email', 'criteres' => ['departement' => ['99']]])->assertStatus(422);
    $this->actingAs($u)->postJson('/api/v1/prospects-segments/apercu', ['canal' => 'email', 'criteres' => ['site_id' => 'pas-un-uuid']])->assertStatus(422);
    expect(DB::table('segments_prospects')->count())->toBe(0);
});

test('4 zéro membre : création refusée avec motif, rien n\'est écrit', function () {
    [$ws, $site] = psEspace();
    $u = psCompte($ws, 'admin');
    psFiche($ws, $site); // sans téléphone : pas d'appel
    $this->actingAs($u)->postJson('/api/v1/prospects-segments', ['canal' => 'appel', 'nom' => 'Vide'])
        ->assertStatus(422)->assertJsonPath('motif', fn ($m) => str_contains($m, 'vide'))
        ->assertJsonPath('message', fn ($m) => str_contains($m, 'vide')); // l'écran ne lit que `message`
    expect(DB::table('segments_prospects')->count())->toBe(0);
});

test('5 création : segment rangé avec le canal stocké (appel → telephone), doublon de nom 409, aucune suppression', function () {
    [$ws, $site] = psEspace();
    $u = psCompte($ws, 'admin');
    psFiche($ws, $site, ['telephone' => '+33612345711']);
    $r = $this->actingAs($u)->postJson('/api/v1/prospects-segments', ['canal' => 'appel', 'nom' => ' Mes appels ', 'criteres' => ['site_id' => $site]])
        ->assertStatus(201)->assertJsonPath('data.compte', 1)->assertJsonPath('data.canal', 'appel')->assertJsonPath('data.nom', 'Mes appels');
    $l = DB::table('segments_prospects')->where('id', $r->json('data.id'))->first();
    expect($l->canal)->toBe('telephone')->and($l->workspace_id)->toBe($ws)->and(json_decode($l->criteres, true))->toBe(['site_id' => $site]);

    $this->actingAs($u)->postJson('/api/v1/prospects-segments', ['canal' => 'sms', 'nom' => 'Mes appels'])->assertStatus(409);
    $this->actingAs($u)->postJson('/api/v1/prospects-segments', ['canal' => 'sms', 'nom' => ''])->assertStatus(422)->assertJsonValidationErrors(['nom']);
    expect(DB::table('segments_prospects')->count())->toBe(1);
});

test('6 un autre espace ne compte jamais', function () {
    [$ws, $site] = psEspace();
    [$autre, $siteAutre] = psEspace();
    psFiche($autre, $siteAutre, ['telephone' => '+33612345721']);
    $u = psCompte($ws, 'admin');
    $this->actingAs($u)->postJson('/api/v1/prospects-segments/apercu', ['canal' => 'appel'])->assertOk()->assertJsonPath('data.compte', 0)->assertJsonPath('data.correspondants', 0);
});

test('plafond de l\'aperçu : partiel seulement au-delà de 500 fiches, exclus ne compte que les fiches examinées', function () {
    [$ws, $site] = psEspace();
    $u = psCompte($ws, 'admin');
    $lignes = [];
    for ($i = 0; $i < 501; $i++) {
        $lignes[] = ['id' => (string) Str::uuid(), 'workspace_id' => $ws, 'site_id' => $site, 'url' => 'https://exemple.test/p/' . $i, 'moteur' => 'http'];
    }
    DB::table('commerciaux_collectes')->insert(array_slice($lignes, 0, 500));

    $r = $this->actingAs($u)->postJson('/api/v1/prospects-segments/apercu', ['canal' => 'appel'])->assertOk();
    $r->assertJsonPath('data.partiel', false)->assertJsonPath('data.correspondants', 500)->assertJsonPath('data.exclus', 500);

    DB::table('commerciaux_collectes')->insert($lignes[500]);
    $r = $this->actingAs($u)->postJson('/api/v1/prospects-segments/apercu', ['canal' => 'appel'])->assertOk();
    $r->assertJsonPath('data.partiel', true)->assertJsonPath('data.correspondants', 501)->assertJsonPath('data.exclus', 500);
});
