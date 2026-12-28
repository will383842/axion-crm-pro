<?php

/**
 * CONTACTS ET NEWSLETTER — ce que l'écran doit pouvoir dire (recette du 28/12/2026) :
 *   - une personne cherchée sort EN TÊTE de son entreprise (l'écran n'en montre que trois) ;
 *   - une étiquette sort avec son nom, pas seulement son code ;
 *   - l'export « Newsletter et guide » annonce combien de personnes du filtre n'y sont pas.
 *
 * Données fictives, adresses en `.example.invalid`.
 */

use App\Models\User;
use App\Models\Workspace;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    config(['crm.console_v2' => true, 'crm.ingest.business_workspace' => 'axion-ia']);
    $this->espace = (string) Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'axion-ia', 'name' => 'Axion-IA', 'settings' => []])->id;
    $this->actingAs(hptUtilisateur($this->espace, 'admin'));

    $this->fiche = (int) DB::table('companies')->insertGetId([
        'workspace_id' => $this->espace, 'siren' => '900000701', 'denomination' => 'ZZ IMPRIMERIE', 'lifecycle_stage' => 'qualifie',
        'relation_type' => 'prospect', 'legal_basis' => 'legitimate_interest_b2b', 'discovery_source' => 'site', 'quality_score' => 0,
        'signals' => '{}', 'metadata' => '{}', 'field_origins' => '{}', 'created_at' => now(), 'updated_at' => now(),
    ]);
    foreach (['Alpha', 'Bravo', 'Charlie', 'Delta', 'Récette'] as $nom) {
        DB::table('contacts')->insert([
            'workspace_id' => $this->espace, 'company_id' => $this->fiche, 'first_name' => 'Zoé', 'last_name' => 'ZZ' . $nom,
            'email' => 'boite-' . Str::slug($nom) . '@zz.example.invalid', 'legal_basis' => 'legitimate_interest_b2b', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
});

function hptUtilisateur(string $espace, string $role): User
{
    $u = User::create([
        'id' => (string) Str::uuid(), 'email' => "hpt.{$role}@example.invalid", 'name' => 'Compte fictif', 'password_hash' => Hash::make('PasswordTest12345!'),
        'current_workspace_id' => $espace, 'first_login_completed_at' => now(),
    ]);
    setPermissionsTeamId($espace);
    $u->assignRole($role);
    DB::table('user_workspaces')->insertOrIgnore(['user_id' => $u->id, 'workspace_id' => $espace, 'role_slug' => $role, 'invited_at' => now(), 'joined_at' => now()]);

    return $u;
}

/** @return list<string> les noms de famille, dans l'ordre rendu */
function hptNoms(object $test, string $q): array
{
    return array_column($test->getJson('/api/v1/crm/contacts-hub?q=' . urlencode($q))->assertOk()->json('data.0.contacts'), 'last_name');
}

test('la personne cherchée sort en tête, par son nom (sans accent) comme par son adresse ; les autres restent toutes là', function () {
    expect(hptNoms($this, 'zzrecette'))->toHaveCount(5)->and(hptNoms($this, 'zzrecette')[0])->toBe('ZZRécette')
        ->and(hptNoms($this, 'zoe zzdelta')[0])->toBe('ZZDelta')
        ->and(hptNoms($this, 'boite-delta@')[0])->toBe('ZZDelta');
});

test('sans recherche de personne, l’ordre ne change pas', function () {
    $sans = array_column($this->getJson('/api/v1/crm/contacts-hub')->assertOk()->json('data.0.contacts'), 'last_name');

    expect(hptNoms($this, 'zz imprimerie'))->toBe($sans)->toHaveCount(5);
});

test('sans droit de voir les adresses, l’ordre ne révèle pas à qui est une adresse', function () {
    // La fiche répond par le NOM de Delta ; l'adresse d'Alpha commence par le même mot. Seul le droit de voir les adresses fait monter Alpha.
    DB::table('contacts')->where('last_name', 'ZZAlpha')->update(['email' => 'zzdelta.alpha@zz.example.invalid']);
    $premiers = array_slice(hptNoms($this, 'zzdelta'), 0, 2);
    sort($premiers);
    expect($premiers)->toBe(['ZZAlpha', 'ZZDelta']);
    $sansRecherche = array_column($this->getJson('/api/v1/crm/contacts-hub')->json('data.0.contacts'), 'last_name');
    expect(array_search('ZZAlpha', $sansRecherche, true))->toBeGreaterThan(0); // sinon Alpha serait en tête par hasard

    $this->actingAs(hptUtilisateur($this->espace, 'viewer'));
    expect(hptNoms($this, 'zzdelta'))->toBe(['ZZDelta', ...array_values(array_diff($sansRecherche, ['ZZDelta']))])
        ->and($this->getJson('/api/v1/crm/contacts-hub?q=boite-delta@')->assertOk()->json('data'))->toBe([]);
});

test('chaque étiquette sort avec son nom, à côté des codes', function () {
    $tag = (int) DB::table('tags')->insertGetId([
        'workspace_id' => $this->espace, 'slug' => 'a-rappeler', 'name' => 'À rappeler', 'category' => 'custom', 'kind' => 'manual',
        'rules' => '{}', 'is_locked' => false, 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('company_tag')->insert(['company_id' => $this->fiche, 'tag_id' => $tag, 'workspace_id' => $this->espace, 'assigned_at' => now(), 'assigned_by' => 'user']);

    $ligne = $this->getJson('/api/v1/crm/contacts-hub')->assertOk()->json('data.0');

    expect($ligne['tags'])->toBe(['a-rappeler'])->and($ligne['etiquettes'])->toBe([['slug' => 'a-rappeler', 'name' => 'À rappeler']]);
});

test('l’export Newsletter et guide dit combien de personnes du filtre n’y sont pas ; coupé au plafond, il ne dit rien', function () {
    foreach (['pro' => 'pro', 'perso' => 'perso', 'inconnue' => 'inconnue', 'pro-oppose' => 'pro'] as $nom => $nature) {
        $email = "hpt.{$nom}@zz.example.invalid";
        DB::table('personnes')->insert([
            'workspace_id' => $this->espace, 'person_key' => hash('sha256', $email), 'email' => $email, 'email_hash' => hash('sha256', $email), 'email_nature' => $nature,
            'premiere_source' => 'guide-ia', 'premiere_source_at' => now(), 'derniere_interaction_at' => now(), 'legal_basis' => 'legitimate_interest_b2b',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
    DB::table('opt_out')->insert(['email' => null, 'email_hash' => hash('sha256', 'hpt.pro-oppose@zz.example.invalid'), 'scope' => 'business', 'source' => 'test', 'created_at' => now()]);

    $tout = $this->get('/api/v1/crm/personnes/export')->assertOk();
    expect($tout->headers->get('X-Personnes-Ecartees'))->toBe('3')
        ->and($this->get('/api/v1/crm/personnes/export?nature=perso')->headers->get('X-Personnes-Ecartees'))->toBe('1')
        ->and(config('cors.exposed_headers'))->toContain('X-Personnes-Ecartees');

    config(['exports.plafond_lignes' => 1]);
    DB::table('personnes')->where('email_nature', 'inconnue')->update(['email_nature' => 'pro']);
    expect($this->get('/api/v1/crm/personnes/export')->headers->get('X-Personnes-Ecartees'))->toBeNull();
});
