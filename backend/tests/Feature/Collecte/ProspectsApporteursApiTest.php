<?php

use App\Models\User;
use App\Models\Workspace;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/*
 * V2-07 — API des prospects apporteurs d'affaires. Données inventées (exemple.test, numéros fictifs).
 */
uses(TestCase::class, RefreshDatabase::class);

beforeEach(fn () => $this->seed(PermissionsAndRolesSeeder::class));

function paEspace(): string
{
    return (string) Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'pa-' . Str::random(8), 'name' => 'Pa'])->id;
}

function paCompte(string $espace, string $role): User
{
    $u = User::create([
        'id' => (string) Str::uuid(), 'email' => 'u-' . Str::random(8) . '@exemple.test', 'name' => 'Compte test',
        'password_hash' => password_hash('MotDePasseDeTest2026!', PASSWORD_BCRYPT, ['cost' => 4]),
        'current_workspace_id' => $espace, 'first_login_completed_at' => now(),
    ]);
    DB::table('user_workspaces')->insert(['user_id' => $u->id, 'workspace_id' => $espace, 'role_slug' => $role]);
    setPermissionsTeamId($espace);
    $u->assignRole($role);
    Sanctum::actingAs($u);

    return $u;
}

/** @return array{0: string, 1: string} [site, prospect] */
function paProspect(string $espace, array $plus = [], ?string $site = null): array
{
    $site ??= (string) Str::uuid();
    if (! DB::table('collecte_sites')->where('id', $site)->exists()) {
        DB::table('collecte_sites')->insert(['id' => $site, 'workspace_id' => $espace, 'domaine' => 's-' . Str::lower(Str::random(8)) . '.exemple.test']);
    }
    $id = (string) Str::uuid();
    $url = 'https://exemple.test/agent/' . Str::lower(Str::random(8));
    DB::table('commerciaux_collectes')->insert($plus + ['id' => $id, 'workspace_id' => $espace, 'site_id' => $site, 'url' => $url, 'moteur' => 'http', 'nom' => 'Agent Test']);
    $url = DB::table('commerciaux_collectes')->where('id', $id)->value('url');
    DB::table('commerciaux_collectes_sources')->insert(['id' => (string) Str::uuid(), 'workspace_id' => $espace, 'commercial_id' => $id, 'site_id' => $site, 'url' => $url]);

    return [$site, $id];
}

test('1 sans session : 401 ; chaque route porte une permission', function () {
    $p = (string) Str::uuid();
    $this->getJson('/api/v1/prospects-apporteurs')->assertStatus(401);
    $this->getJson("/api/v1/prospects-apporteurs/{$p}")->assertStatus(401);
    $this->putJson("/api/v1/prospects-apporteurs/{$p}", [])->assertStatus(401);
    $this->postJson("/api/v1/prospects-apporteurs/{$p}/rattacher", [])->assertStatus(401);
    $this->getJson('/api/v1/prospects-apporteurs/export')->assertStatus(401);
    $vues = 0;
    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (str_starts_with($route->uri(), 'api/v1/prospects-apporteurs')) {
            $vues++;
            expect(collect($route->gatherMiddleware())->contains(fn ($m) => is_string($m) && str_starts_with($m, 'permission:')), $route->uri())->toBeTrue();
        }
    }
    expect($vues)->toBe(5);
});

test('2 liste par site, filtre, cloisonnée par espace, fiches fusionnées masquées', function () {
    $a = paEspace();
    $b = paEspace();
    paCompte($a, 'viewer');
    [$s1, $p1] = paProspect($a);
    paProspect($a, ['nom' => 'Autre Agent']);
    [, $pEtranger] = paProspect($b);
    [, $survivant] = paProspect($a);
    [, $doublon] = paProspect($a);
    DB::table('commerciaux_collectes')->where('id', $doublon)->update(['fusionnee_dans' => $survivant]);

    $tous = $this->getJson('/api/v1/prospects-apporteurs')->assertOk()->json('data');
    $ids = array_column($tous, 'id');
    expect($ids)->toContain($p1)->toContain($survivant)->not->toContain($pEtranger)->not->toContain($doublon);
    $liste = $this->getJson('/api/v1/prospects-apporteurs')->json('sites');
    expect(collect($liste)->firstWhere('id', $s1)['total'])->toBe(1)->and(collect($liste)->sum('total'))->toBe(count($ids));
    $this->getJson("/api/v1/prospects-apporteurs?site_id={$s1}")->assertOk()->assertJsonCount(1, 'data');
    $this->getJson('/api/v1/prospects-apporteurs?q=Autre')->assertOk()->assertJsonCount(1, 'data');
});

test('3 fiche : sources incluses ; un prospect d\'un autre espace est introuvable', function () {
    $a = paEspace();
    $b = paEspace();
    paCompte($a, 'viewer');
    [, $p] = paProspect($a);
    [, $etranger] = paProspect($b);
    $this->getJson("/api/v1/prospects-apporteurs/{$p}")->assertOk()->assertJsonPath('data.id', $p)->assertJsonCount(1, 'data.sources');
    $this->getJson("/api/v1/prospects-apporteurs/{$etranger}")->assertStatus(404);
});

test('4 corriger : champs validés, viewer refusé, autre espace 404, rien d\'autre ne bouge', function () {
    $a = paEspace();
    $b = paEspace();
    paCompte($a, 'viewer');
    [, $p] = paProspect($a);
    $this->putJson("/api/v1/prospects-apporteurs/{$p}", ['nom' => 'X'])->assertStatus(403);

    paCompte($a, 'owner');
    $this->putJson("/api/v1/prospects-apporteurs/{$p}", ['telephone' => '0102'])->assertStatus(422);
    $this->putJson("/api/v1/prospects-apporteurs/{$p}", ['code_postal' => 'abc'])->assertStatus(422);
    $this->putJson("/api/v1/prospects-apporteurs/{$p}", ['moteur' => 'http'])->assertStatus(422);
    $this->putJson("/api/v1/prospects-apporteurs/{$p}", [])->assertStatus(422);
    $this->putJson("/api/v1/prospects-apporteurs/{$p}", ['nom' => 'Agent Corrigé', 'telephone' => '+33102030405', 'code_postal' => '38000', 'departement' => '38', 'region' => 'Auvergne-Rhône-Alpes'])
        ->assertOk()->assertJsonPath('data.nom', 'Agent Corrigé');
    $l = DB::table('commerciaux_collectes')->where('id', $p)->first();
    expect($l->telephone)->toBe('+33102030405')->and($l->region_methode)->toBe('manuelle');

    [, $etranger] = paProspect($b);
    $this->putJson("/api/v1/prospects-apporteurs/{$etranger}", ['nom' => 'X'])->assertStatus(404);
});

test('5 rattacher : le doublon pointe vers la fiche principale, sources recopiées, rien n\'est effacé', function () {
    $a = paEspace();
    paCompte($a, 'owner');
    [, $principal] = paProspect($a);
    [, $doublon] = paProspect($a);
    $this->postJson("/api/v1/prospects-apporteurs/{$doublon}/rattacher", ['vers' => $doublon])->assertStatus(422);
    $this->postJson("/api/v1/prospects-apporteurs/{$doublon}/rattacher", ['vers' => (string) Str::uuid()])->assertStatus(404);
    $this->postJson("/api/v1/prospects-apporteurs/{$doublon}/rattacher", ['vers' => $principal])->assertOk();

    expect(DB::table('commerciaux_collectes')->where('id', $doublon)->value('fusionnee_dans'))->toBe($principal)
        ->and(DB::table('commerciaux_collectes')->whereIn('id', [$doublon, $principal])->count())->toBe(2)
        ->and(DB::table('commerciaux_collectes_sources')->where('commercial_id', $principal)->count())->toBe(2);
    // Rattacher une fiche déjà rattachée : elle n'est plus listée, donc introuvable.
    $this->postJson("/api/v1/prospects-apporteurs/{$doublon}/rattacher", ['vers' => $principal])->assertStatus(404);
});

test('6 export CSV : permission data.export, espace courant seulement, formules neutralisées', function () {
    $a = paEspace();
    $b = paEspace();
    paCompte($a, 'viewer');
    $this->get('/api/v1/prospects-apporteurs/export')->assertStatus(403);

    paCompte($a, 'owner');
    paProspect($a, ['nom' => '=CMD()']);
    paProspect($b, ['nom' => 'Etranger']);
    $csv = $this->get('/api/v1/prospects-apporteurs/export')->assertOk()->streamedContent();
    expect($csv)->toContain("'=CMD()")->not->toContain('Etranger');
});
