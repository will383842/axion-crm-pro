<?php

/** La liste des journalistes se filtre par adresse connue et par opposition, sans sortir de l'espace. Données fictives. */

use App\Models\User;
use App\Models\Workspace;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

test('filtres « adresse » et « opposition » des journalistes', function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    $espace = fn (): string => (string) Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'fj-' . Str::random(8), 'name' => 'Fj'])->id;
    [$ici, $ailleurs] = [$espace(), $espace()];
    $u = User::create(['id' => (string) Str::uuid(), 'email' => 'u-' . Str::random(8) . '@exemple.test', 'name' => 'Compte test',
        'password_hash' => 'x', 'current_workspace_id' => $ici, 'first_login_completed_at' => now()]);
    setPermissionsTeamId($ici);
    $u->assignRole('admin');
    $ajouter = fn (string $ws, string $nom, ?string $email, bool $oppose): int => (int) DB::table('journalists')->insertGetId([
        'workspace_id' => $ws, 'first_name' => 'Camille', 'last_name' => $nom, 'email' => $email, 'opt_out' => $oppose, 'created_at' => now(), 'updated_at' => now()]);
    $avec = $ajouter($ici, 'Zzavec', 'a@exemple.test', false);
    $sans = $ajouter($ici, 'Zzsans', null, false);
    $oppose = $ajouter($ici, 'Zzoppose', null, true);
    $ajouter($ailleurs, 'Zzautre', 'b@exemple.test', true);

    $lus = fn (string $filtre): array => collect($this->actingAs($u)->getJson("/api/v1/journalists?{$filtre}&filter[personne_reelle]=tous")->assertOk()->json('data'))
        ->pluck('id')->sort()->values()->all();

    expect($lus('filter[has_email]=true'))->toBe([$avec])
        ->and($lus('filter[has_email]=false'))->toBe([$sans, $oppose])
        ->and($lus('filter[opt_out]=true'))->toBe([$oppose])
        ->and($lus('filter[opt_out]=false'))->toBe([$avec, $sans]);
});
