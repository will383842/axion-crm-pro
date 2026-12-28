<?php

use App\Models\User;
use App\Models\Workspace;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\OriginesJeu;
use Tests\TestCase;

/*
 * V2-59 — recherche globale étendue : prospects apporteurs d'affaires et apporteurs sous contrat.
 * Données inventées (exemple.test, numéros fictifs).
 */
uses(TestCase::class, RefreshDatabase::class);

beforeEach(fn () => $this->seed(PermissionsAndRolesSeeder::class));

function rgeEspace(): string
{
    return (string) Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'rge-' . Str::random(8), 'name' => 'Rge'])->id;
}

function rgeCompte(string $espace, string $role): void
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
}

function rgeProspect(string $espace, array $plus = []): string
{
    $site = (string) Str::uuid();
    DB::table('collecte_sites')->insert(['id' => $site, 'workspace_id' => $espace, 'domaine' => 's-' . Str::lower(Str::random(8)) . '.exemple.test']);
    $id = (string) Str::uuid();
    DB::table('commerciaux_collectes')->insert($plus + ['id' => $id, 'workspace_id' => $espace, 'site_id' => $site,
        'url' => 'https://exemple.test/agent/' . Str::lower(Str::random(8)), 'moteur' => 'http', 'nom' => 'Zorglub Agent', 'telephone' => $plus['telephone'] ?? '+33612345678']);

    return $id;
}

test('un prospect apporteur est trouvé par son nom ; sans contacts.view_pii, aucun téléphone', function () {
    $e = rgeEspace();
    rgeCompte($e, 'viewer');
    $id = rgeProspect($e);
    $r = $this->getJson('/api/v1/search?q=Zorglub')->assertOk();
    expect($r->json('prospects_apporteurs.0.id'))->toBe($id);
    expect($r->json('prospects_apporteurs.0'))->not->toHaveKey('telephone');
    expect($r->getContent())->not->toContain('612345678');
});

test('avec contacts.view_pii le téléphone est rendu ; la recherche par numéro est refusée au viewer', function () {
    $e = rgeEspace();
    rgeCompte($e, 'viewer');
    rgeProspect($e);
    expect($this->getJson('/api/v1/search?q=612345678')->json('prospects_apporteurs'))->toBe([]);
    $e2 = rgeEspace();
    rgeCompte($e2, 'admin');
    rgeProspect($e2);
    expect($this->getJson('/api/v1/search?q=Zorglub')->json('prospects_apporteurs.0.telephone'))->toBe('+33612345678');
});

test('un prospect d\'un autre espace, opposé, effacé ou rattaché est absent', function () {
    $e = rgeEspace();
    $autre = rgeEspace();
    rgeProspect($autre);
    rgeProspect($e, ['oppose_le' => now(), 'telephone' => '+33612345601']);
    $efface = rgeProspect($e, ['telephone' => '+33612345603']);
    DB::table('commerciaux_collectes')->where('id', $efface)->update(['efface_le' => now()]);
    $principal = rgeProspect($e);
    rgeProspect($e, ['fusionnee_dans' => $principal, 'nom' => 'Zorglub Doublon', 'telephone' => '+33612345602']);
    rgeCompte($e, 'viewer');
    $ids = array_column($this->getJson('/api/v1/search?q=Zorglub')->json('prospects_apporteurs'), 'id');
    expect($ids)->toBe([$principal]);
});

test('les apporteurs sous contrat : absents si le drapeau est fermé, présents sinon (référence seule)', function () {
    $e = rgeEspace();
    rgeCompte($e, 'viewer');
    $espaceReseau = (string) DB::table('workspaces')->where('slug', 'reseau-apporteurs')->value('id');
    OriginesJeu::rattacher(User::query()->findOrFail(auth()->id()), $espaceReseau, 'viewer');
    DB::table('reseau_apporteurs')->insert(['workspace_id' => $espaceReseau, 'reference_externe' => 'zz-ref-rge-0001', 'type' => 'societe']);
    config(['crm.console_v2' => false]);
    expect($this->getJson('/api/v1/search?q=zz-ref-rge')->json('apporteurs'))->toBe([]);
    config(['crm.console_v2' => true]);
    $r = $this->getJson('/api/v1/search?q=zz-ref-rge')->assertOk();
    expect($r->json('apporteurs.0.reference_externe'))->toBe('zz-ref-rge-0001');
    expect(array_keys($r->json('apporteurs.0')))->toBe(['id', 'reference_externe', 'statut', 'etape']);
});
