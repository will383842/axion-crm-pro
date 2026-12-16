<?php

use App\Jobs\EssaiRecetteJob;
use App\Models\User;
use App\Models\Workspace;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
 * V1-42b — API des recettes d'un site : versions, recette courante, import JSON par le propriétaire.
 * Données inventées (exemple.test), aucun appel réseau.
 */
uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    Queue::fake();
});

/** @return array{0: string, 1: User, 2: string} */
function rcEspaceEtSite(string $role, string $statut = 'brouillon'): array
{
    $e = (string) Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'rc-' . Str::random(8), 'name' => 'Rc'])->id;
    $u = rcCompte($e, $role);
    $s = (string) Str::uuid();
    DB::table('collecte_sites')->insert(['id' => $s, 'workspace_id' => $e, 'domaine' => 'exemple.test', 'statut' => $statut]);

    return [$e, $u, $s];
}

function rcCompte(string $espace, string $role): User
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

/** @return array<string, mixed> */
function rcRecette(string $filtre = '^/conseiller/[a-z0-9-]+$'): array
{
    return [
        'format' => 'recette.v2', 'site' => 'exemple.test', 'moteur' => 'http',
        'decouverte' => ['mode' => 'sitemap', 'depart' => 'https://exemple.test/sitemap.xml', 'filtre_url' => $filtre],
        'fiche' => ['champs' => [
            'nom' => [['jsonld' => 'familyName'], ['css' => 'h1 .nom']],
            'telephone' => [['attr' => "a[href^='tel:']@href"]],
        ]],
        'controle' => ['champs_attendus' => ['nom', 'telephone'], 'seuil_casse_pct' => 50],
    ];
}

test('sans session : 401 sur les trois routes', function () {
    $s = (string) Str::uuid();
    $this->getJson("/api/v1/collecte/sites/{$s}/recettes")->assertStatus(401);
    $this->getJson("/api/v1/collecte/sites/{$s}/recette")->assertStatus(401);
    $this->postJson("/api/v1/collecte/sites/{$s}/recettes", [])->assertStatus(401);
});

test('le propriétaire importe une recette : version 1, brouillon, origine écran, essai demandé, audit écrit', function () {
    [$e, $o, $s] = rcEspaceEtSite('owner');

    $r = $this->actingAs($o)->postJson("/api/v1/collecte/sites/{$s}/recettes", ['recette' => rcRecette()]);
    $r->assertStatus(201)->assertJsonPath('data.version', 1)->assertJsonPath('data.etat', 'brouillon')
        ->assertJsonPath('data.origine', 'ecran')->assertJsonPath('data.essai', 'demande');

    $l = DB::table('collecte_recettes')->where('site_id', $s)->first();
    expect($l->version)->toBe(1)->and($l->version_parente)->toBeNull()->and($l->auteur)->toBe((string) $o->id)
        ->and($l->empreinte)->toMatch('/^[0-9a-f]{64}$/')->and($l->moteur)->toBe('http');
    Queue::assertPushed(EssaiRecetteJob::class, fn ($j) => $j->siteId === $s && $j->version === 1);
    expect(DB::table('audit_logs')->where('workspace_id', $e)->where('event_type', 'COLLECTE_RECETTE_IMPORT')->count())->toBe(1);
});

test('la recette peut aussi arriver en texte JSON', function () {
    [, $o, $s] = rcEspaceEtSite('owner');
    $this->actingAs($o)->postJson("/api/v1/collecte/sites/{$s}/recettes", ['recette' => json_encode(rcRecette())])->assertStatus(201);
});

test('une nouvelle recette ajoute la version 2 (parente 1) ; la même recette ne crée rien', function () {
    [, $o, $s] = rcEspaceEtSite('owner');
    $this->actingAs($o)->postJson("/api/v1/collecte/sites/{$s}/recettes", ['recette' => rcRecette()])->assertStatus(201);
    $this->actingAs($o)->postJson("/api/v1/collecte/sites/{$s}/recettes", ['recette' => rcRecette('^/agent/[a-z0-9-]+$')])
        ->assertStatus(201)->assertJsonPath('data.version', 2)->assertJsonPath('data.version_parente', 1);
    $this->actingAs($o)->postJson("/api/v1/collecte/sites/{$s}/recettes", ['recette' => rcRecette('^/agent/[a-z0-9-]+$')])
        ->assertStatus(200)->assertJsonPath('statut', 'inchange')->assertJsonPath('data.version', 2);

    expect(DB::table('collecte_recettes')->where('site_id', $s)->count())->toBe(2);
});

test('recette invalide : 422 avec les erreurs, rien n\'est écrit', function () {
    [, $o, $s] = rcEspaceEtSite('owner');
    $mauvaise = rcRecette();
    $mauvaise['decouverte']['depart'] = 'https://autre.test/sitemap.xml';

    $this->actingAs($o)->postJson("/api/v1/collecte/sites/{$s}/recettes", ['recette' => $mauvaise])
        ->assertStatus(422)->assertJsonStructure(['message', 'erreurs' => [['chemin', 'code', 'message']]]);
    $this->actingAs($o)->postJson("/api/v1/collecte/sites/{$s}/recettes", ['recette' => 'pas du json'])->assertStatus(422);
    $this->actingAs($o)->postJson("/api/v1/collecte/sites/{$s}/recettes", [])->assertStatus(422);
    expect(DB::table('collecte_recettes')->count())->toBe(0);
    Queue::assertNothingPushed();
});

test('seul le propriétaire importe : administrateur, opérateur et viewer sont refusés', function () {
    [$e, , $s] = rcEspaceEtSite('owner');
    foreach (['admin', 'operator', 'viewer'] as $role) {
        $this->actingAs(rcCompte($e, $role))->postJson("/api/v1/collecte/sites/{$s}/recettes", ['recette' => rcRecette()])->assertForbidden();
    }
    expect(DB::table('collecte_recettes')->count())->toBe(0);
});

test('le viewer lit les versions (sans la définition) et la recette courante (avec)', function () {
    [$e, $o, $s] = rcEspaceEtSite('owner');
    $this->actingAs($o)->postJson("/api/v1/collecte/sites/{$s}/recettes", ['recette' => rcRecette()])->assertStatus(201);
    $this->actingAs($o)->postJson("/api/v1/collecte/sites/{$s}/recettes", ['recette' => rcRecette('^/agent/[a-z0-9-]+$')])->assertStatus(201);
    $v = rcCompte($e, 'viewer');

    $liste = $this->actingAs($v)->getJson("/api/v1/collecte/sites/{$s}/recettes")->assertOk();
    expect(array_column($liste->json('data'), 'version'))->toBe([2, 1]);
    expect($liste->json('data.0'))->not->toHaveKey('definition')->toHaveKeys(['version', 'etat', 'origine', 'empreinte', 'cree_le']);

    $this->actingAs($v)->getJson("/api/v1/collecte/sites/{$s}/recette")->assertOk()
        ->assertJsonPath('data.version', 2)->assertJsonPath('data.definition.decouverte.filtre_url', '^/agent/[a-z0-9-]+$');
});

test('site sans recette : liste vide, recette courante 404', function () {
    [, $o, $s] = rcEspaceEtSite('owner');
    $this->actingAs($o)->getJson("/api/v1/collecte/sites/{$s}/recettes")->assertOk()->assertJsonPath('data', []);
    $this->actingAs($o)->getJson("/api/v1/collecte/sites/{$s}/recette")->assertNotFound();
});

test('cloisonnement : le site d\'un autre espace est introuvable ; un site archivé refuse l\'import (409)', function () {
    [, $o] = rcEspaceEtSite('owner');
    [, , $autre] = rcEspaceEtSite('owner');
    $this->actingAs($o)->getJson("/api/v1/collecte/sites/{$autre}/recettes")->assertNotFound();
    $this->actingAs($o)->getJson("/api/v1/collecte/sites/{$autre}/recette")->assertNotFound();
    $this->actingAs($o)->postJson("/api/v1/collecte/sites/{$autre}/recettes", ['recette' => rcRecette()])->assertNotFound();

    [, $o2, $arch] = rcEspaceEtSite('owner', 'archive');
    $this->actingAs($o2)->postJson("/api/v1/collecte/sites/{$arch}/recettes", ['recette' => rcRecette()])->assertStatus(409);
    expect(DB::table('collecte_recettes')->count())->toBe(0);
});
