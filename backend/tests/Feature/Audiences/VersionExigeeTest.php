<?php

use App\Models\EmailAudience;
use App\Models\User;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

/*
 * Mettre à jour un segment, ou régler sa mise à jour de nuit, remplace la liste gardée : la version lue est exigée (`If-Match`).
 * Données fictives.
 */
uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->ws = F::espace('zz-version-segment');
    $this->seed(PermissionsAndRolesSeeder::class);
    $u = User::create([
        'id' => (string) Str::uuid(), 'email' => 'version@example.test', 'name' => 'ZZ', 'password_hash' => 'x',
        'current_workspace_id' => $this->ws, 'first_login_completed_at' => now(),
    ]);
    setPermissionsTeamId($this->ws);
    $u->assignRole('operator');
    $this->actingAs($u);
    $this->segment = EmailAudience::create([
        'workspace_id' => $this->ws, 'name' => 'ZZ figé', 'criteria' => [], 'is_active' => true, 'auto_refresh' => false,
    ]);
});

test('sans If-Match, la mise a jour et le reglage de nuit sont refuses en 428', function () {
    $id = $this->segment->id;

    $this->postJson("/api/v1/audiences/{$id}/refresh")->assertStatus(428)->assertJsonPath('error', 'version_requise');
    $this->putJson("/api/v1/audiences/{$id}", ['auto_refresh' => true])->assertStatus(428)->assertJsonPath('error', 'version_requise');

    expect($this->segment->fresh()->refreshed_at)->toBeNull()
        ->and((bool) $this->segment->fresh()->auto_refresh)->toBeFalse();
});

test('une version perimee est refusee en 409, rien n est ecrit', function () {
    $id = $this->segment->id;
    $lue = $this->getJson("/api/v1/audiences/{$id}")->assertOk()->json('data.version');
    $this->segment->update(['name' => 'ZZ changé ailleurs']);

    $this->postJson("/api/v1/audiences/{$id}/refresh", [], ['If-Match' => $lue])->assertStatus(409)->assertJsonPath('error', 'version_conflict');
    $this->putJson("/api/v1/audiences/{$id}", ['auto_refresh' => true], ['If-Match' => $lue])->assertStatus(409);

    expect($this->segment->fresh()->refreshed_at)->toBeNull()
        ->and((bool) $this->segment->fresh()->auto_refresh)->toBeFalse();
});

test('la liste rend la version de chaque segment, acceptee a la mise a jour', function () {
    $id = $this->segment->id;
    $deLaListe = collect($this->getJson('/api/v1/audiences')->assertOk()->json('data'))->firstWhere('id', $id)['version'] ?? null;

    expect($deLaListe)->toBe($this->getJson("/api/v1/audiences/{$id}")->json('data.version'));

    $this->postJson("/api/v1/audiences/{$id}/refresh", [], ['If-Match' => $deLaListe])->assertOk();
    $this->putJson("/api/v1/audiences/{$id}", ['auto_refresh' => true], ['If-Match' => $deLaListe])->assertOk();
});

test('un segment fige entre la comparaison et le verrou n est pas recalcule', function () {
    $this->segment->update(['auto_refresh' => true]);
    $id = $this->segment->id;
    $lue = $this->getJson("/api/v1/audiences/{$id}")->assertOk()->json('data.version');

    // Le figement tombe après la première comparaison de la version, avant le verrou de la ligne.
    $fige = false;
    DB::listen(function ($requete) use (&$fige, $id) {
        if (! $fige && str_contains($requete->sql, 'pg_advisory_lock')) {
            $fige = true;
            DB::table('email_audiences')->where('id', $id)->update(['auto_refresh' => false]);
        }
    });

    $this->postJson("/api/v1/audiences/{$id}/refresh", [], ['If-Match' => $lue])->assertStatus(409)->assertJsonPath('error', 'version_conflict');

    expect($fige)->toBeTrue()->and($this->segment->fresh()->refreshed_at)->toBeNull();
});
