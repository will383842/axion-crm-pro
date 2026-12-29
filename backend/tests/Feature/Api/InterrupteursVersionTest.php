<?php

/** Interrupteurs des relais et des rotations : la version lue est exigée intacte (`If-Match`), et le journal dit « arrêté » ou « activé ». */

use App\Models\User;
use App\Models\Workspace;
use App\Services\Rotations\WeightedRoundRobin;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/** @return array{0: User, 1: string} */
function compteInterrupteur(): array
{
    test()->seed(PermissionsAndRolesSeeder::class);
    $espace = Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'int-' . Str::random(8), 'name' => 'Interrupteurs']);
    $compte = User::create([
        'id' => (string) Str::uuid(), 'email' => 'int-' . Str::random(6) . '@example.invalid', 'name' => 'Int',
        'password_hash' => password_hash('MotDePasseDeTest2026!', PASSWORD_BCRYPT, ['cost' => 4]),
        'current_workspace_id' => $espace->id, 'first_login_completed_at' => now(),
    ]);
    setPermissionsTeamId($espace->id);
    $compte->assignRole('owner');

    return [$compte, (string) $espace->id];
}

dataset('interrupteurs', [
    'relais' => ['proxy-providers', 'proxy_providers_config', ['type' => 'datacenter', 'zone' => 'eu', 'endpoints_count' => 0], 'RELAIS_ARRETE', 'RELAIS_ACTIVE'],
    'rotations' => ['rotations', 'rotations', ['dimension' => 'proxy', 'cooldown_seconds' => 0], 'ROTATION_ARRETEE', 'ROTATION_ACTIVEE'],
]);

test('interrupteur : version périmée refusée, journal « arrêté » puis « activé »', function (string $route, string $table, array $plus, string $arret, string $marche) {
    [$compte, $espace] = compteInterrupteur();
    $id = (int) DB::table($table)->insertGetId(['workspace_id' => $espace, 'slug' => 'zz', 'enabled' => true, 'weight' => 1,
        'metadata' => '{}', 'created_at' => now(), 'updated_at' => now()] + $plus);
    $version = fn (): string => (string) $this->actingAs($compte)->getJson("/api/v1/{$route}")->assertOk()->json('data.0.version');
    $codes = fn (): array => DB::table('audit_logs')->where('path', "api/v1/{$route}/{$id}")->orderBy('id')->pluck('event_type')->all();

    $lue = $version();
    expect($lue)->not->toBe('');

    $this->actingAs($compte)->putJson("/api/v1/{$route}/{$id}", ['enabled' => false], ['If-Match' => $lue])->assertOk();
    // La même version, lue avant l'arrêt, ne vaut plus.
    $this->actingAs($compte)->putJson("/api/v1/{$route}/{$id}", ['enabled' => true], ['If-Match' => $lue])
        ->assertStatus(409)->assertJsonPath('error', 'version_conflict');
    expect((bool) DB::table($table)->where('id', $id)->value('enabled'))->toBeFalse();

    $this->actingAs($compte)->putJson("/api/v1/{$route}/{$id}", ['enabled' => true], ['If-Match' => $version()])->assertOk();
    // Une ligne par geste réussi ; le refus garde sa ligne ordinaire.
    expect($codes())->toBe([$arret, 'PUT', $marche]);
})->with('interrupteurs');

test('interrupteur : un usage de la rotation ne périme pas la version lue', function () {
    [$compte, $espace] = compteInterrupteur();
    $id = (int) DB::table('rotations')->insertGetId(['workspace_id' => $espace, 'dimension' => 'proxy', 'slug' => 'zz', 'enabled' => true, 'weight' => 1,
        'cooldown_seconds' => 0, 'metadata' => '{}', 'created_at' => now(), 'updated_at' => now()]);
    $lue = (string) $this->actingAs($compte)->getJson('/api/v1/rotations')->json('data.0.version');
    // Le vrai tirage : il date l'usage ET compte dans `metadata`.
    expect((new WeightedRoundRobin)->pick($espace, 'proxy')['id'] ?? null)->toBe($id)
        ->and(DB::table('rotations')->where('id', $id)->value('metadata'))->toContain('count');

    $this->actingAs($compte)->putJson("/api/v1/rotations/{$id}", ['enabled' => false], ['If-Match' => $lue])->assertOk();
});

test('interrupteur : un réglage gardé dans `metadata`, lui, périme la version lue', function () {
    [$compte, $espace] = compteInterrupteur();
    $id = (int) DB::table('rotations')->insertGetId(['workspace_id' => $espace, 'dimension' => 'proxy', 'slug' => 'zz', 'enabled' => true, 'weight' => 1,
        'cooldown_seconds' => 0, 'metadata' => '{"count": 3, "note": "a"}', 'created_at' => now(), 'updated_at' => now()]);
    $lue = (string) $this->actingAs($compte)->getJson('/api/v1/rotations')->json('data.0.version');
    DB::table('rotations')->where('id', $id)->update(['metadata' => '{"count": 3, "note": "b"}']);

    $this->actingAs($compte)->putJson("/api/v1/rotations/{$id}", ['enabled' => false], ['If-Match' => $lue])->assertStatus(409);
});
