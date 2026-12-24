<?php

use App\Models\User;
use App\Models\Workspace;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * RECETTE V1-V2 (24/12/2026) — « Prochaine zone conseillée » restait « indisponible » pour tout le monde :
 * la requête de `ZoneRotator` échouait à chaque appel (type du paramètre inconnu de PostgreSQL), et la route
 * rendait `{"zone": null, "degraded": true}` en 200. Une fois lue, la matrice devait encore parler les mêmes
 * départements que la carte (Corse, outre-mer) et respecter la pause posée par un lancement.
 * Fixtures FICTIVES (dépôt public).
 */
beforeEach(function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    DB::table('countries')->insertOrIgnore(['code_iso2' => 'FR', 'code_iso3' => 'FRA', 'name_fr' => 'France', 'name_en' => 'France']);
    DB::table('regions')->insertOrIgnore(['code' => '84', 'name' => 'Région fictive', 'country_code' => 'FR']);
    foreach (['38', '69', '2A', '974'] as $code) {
        DB::table('departments')->insertOrIgnore(['code' => $code, 'name' => 'Département ' . $code, 'region_code' => '84']);
    }
});

/** @return array{0: User, 1: string} */
function zoneConseilleeConsole(): array
{
    $espace = Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'zone-' . Str::random(6), 'name' => 'Zone']);
    $user = User::create([
        'id' => (string) Str::uuid(), 'email' => 'zone-' . Str::random(6) . '@example.test', 'name' => 'Zone',
        'password_hash' => Hash::make('SomePass!1234'), 'current_workspace_id' => $espace->id, 'first_login_completed_at' => now(),
    ]);
    setPermissionsTeamId($espace->id);
    $user->assignRole('admin');

    return [$user, (string) $espace->id];
}

/** @param  array<string, int>  $parCodePostal  code postal => nombre de fiches */
function zoneConseilleeFiches(string $espace, array $parCodePostal, string $naf = '6201Z'): void
{
    static $siren = 900000000;
    foreach ($parCodePostal as $codePostal => $nombre) {
        for ($i = 0; $i < $nombre; $i++) {
            DB::table('companies')->insert([
                'workspace_id' => $espace, 'siren' => (string) $siren++, 'denomination' => 'ZZ ZONE',
                'postcode' => (string) $codePostal, 'naf' => $naf, 'size_category' => 'tpe',
            ]);
        }
    }
    DB::statement('REFRESH MATERIALIZED VIEW coverage_matrix_cells');
}

test('la zone conseillee est le departement le moins couvert de la matrice, sans panne', function () {
    [$user, $espace] = zoneConseilleeConsole();
    // 38 a la plus petite CELLULE (une autre activité, 1 fiche) mais plus de fiches que 69 au total : trier par cellule dirait 38.
    zoneConseilleeFiches($espace, ['38000' => 3, '69003' => 2]);
    zoneConseilleeFiches($espace, ['38000' => 1], '4711F');

    $this->actingAs($user)->getJson('/api/v1/coverage/next-zone')->assertOk()
        ->assertJsonMissingPath('degraded')
        ->assertJsonPath('zone', ['department' => '69', 'naf' => '6201Z', 'size_category' => 'tpe', 'company_count' => 2]);
});

test('la zone parle les memes departements que la carte : Corse et outre-mer', function (string $codePostal, string $departement) {
    [$user, $espace] = zoneConseilleeConsole();
    zoneConseilleeFiches($espace, [$codePostal => 1, '38000' => 2]);

    $this->actingAs($user)->getJson('/api/v1/coverage/next-zone')->assertOk()->assertJsonPath('zone.department', $departement);
    $this->actingAs($user)->getJson('/api/v1/coverage/next-zone?preferred_dept=' . $departement)
        ->assertOk()->assertJsonPath('zone.department', $departement);
})->with([['20000', '2A'], ['97400', '974']]);

test('un departement qu on vient de lancer n est plus conseille avant la fin de sa pause', function () {
    Queue::fake();
    [$user, $espace] = zoneConseilleeConsole();
    zoneConseilleeFiches($espace, ['69003' => 1, '38000' => 2]);

    // Le bouton de l'écran lance TOUT le département : ni activité, ni taille.
    $this->actingAs($user)->postJson('/api/v1/coverage/launch', ['department' => '69', 'limit' => 10])->assertOk();
    $this->actingAs($user)->getJson('/api/v1/coverage/next-zone')->assertOk()->assertJsonPath('zone.department', '38');

    DB::table('coverage_zones')->where('workspace_id', $espace)->update(['cooldown_until' => now()->subMinute()]);
    $this->actingAs($user)->getJson('/api/v1/coverage/next-zone')->assertOk()->assertJsonPath('zone.department', '69');
});

test('une pause posee sur une seule activite laisse le reste du departement', function () {
    [$user, $espace] = zoneConseilleeConsole();
    zoneConseilleeFiches($espace, ['69003' => 1]);
    DB::table('coverage_zones')->insert([
        'workspace_id' => $espace, 'department' => '69', 'naf' => '4711F', 'cooldown_until' => now()->addHour(),
    ]);
    $this->actingAs($user)->getJson('/api/v1/coverage/next-zone')->assertOk()->assertJsonPath('zone.department', '69');

    DB::table('coverage_zones')->where('workspace_id', $espace)->update(['naf' => '6201Z']);
    $this->actingAs($user)->getJson('/api/v1/coverage/next-zone')->assertOk()
        ->assertJsonPath('zone', null)->assertJsonMissingPath('degraded');
});

test('la zone conseillee ne lit que la matrice de mon espace', function () {
    [, $autre] = zoneConseilleeConsole();
    [$user] = zoneConseilleeConsole();
    zoneConseilleeFiches($autre, ['69003' => 1]);

    $this->actingAs($user)->getJson('/api/v1/coverage/next-zone')->assertOk()
        ->assertJsonPath('zone', null)->assertJsonMissingPath('degraded');
});
