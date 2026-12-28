<?php

/** Annuler un rattachement de journalistes : seules les fiches de CE geste reviennent à « à rattacher ». Données fictives. */

use App\Models\User;
use App\Models\Workspace;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    Cache::flush();
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->compte = function (string $role, ?string $espace = null): User {
        $espace ??= (string) Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'ar-' . Str::random(8), 'name' => 'Ar'])->id;
        $u = User::create(['id' => (string) Str::uuid(), 'email' => 'u-' . Str::random(8) . '@exemple.test', 'name' => 'Compte test',
            'password_hash' => 'x', 'current_workspace_id' => $espace, 'first_login_completed_at' => now()]);
        setPermissionsTeamId($espace);
        $u->assignRole($role);

        return $u;
    };
    $this->u = ($this->compte)('admin');
    $this->ws = (string) $this->u->current_workspace_id;
    $this->media = (int) DB::table('media')->insertGetId(['workspace_id' => $this->ws, 'name' => 'Gazette ZZ', 'media_type' => 'presse_journal', 'created_at' => now(), 'updated_at' => now()]);
    $this->fiche = fn (string $nom, ?int $media = null): int => (int) DB::table('journalists')->insertGetId(['workspace_id' => $this->ws, 'last_name' => $nom, 'media_raw' => 'Gazette ZZ (brut)',
        'media_portee_raw' => 'National', 'media_id' => $media, 'created_at' => now(), 'updated_at' => now()]);
    $this->actingAs($this->u);
});

test('annuler détache les fiches du geste, pas celles déjà rattachées, et retire la zone que le geste avait posée', function () {
    $deja = ($this->fiche)('ZZDEJA', $this->media);
    $a = ($this->fiche)('ZZA');
    $b = ($this->fiche)('ZZB');
    $jeton = $this->postJson('/api/v1/journalists/rattachement', ['media_raw' => 'Gazette ZZ (brut)', 'media_id' => $this->media])->assertOk()->assertJsonPath('fiches_rattachees', 2)->json('annulation');
    expect($jeton)->toBeString()->and(DB::table('media')->where('id', $this->media)->value('diffusion_zone'))->toBe('national');

    $this->postJson('/api/v1/journalists/rattachement/annuler', ['annulation' => $jeton])->assertOk()->assertJsonPath('fiches_detachees', 2);
    expect(DB::table('journalists')->whereIn('id', [$a, $b])->whereNull('media_id')->count())->toBe(2)
        ->and((int) DB::table('journalists')->where('id', $deja)->value('media_id'))->toBe($this->media)
        ->and(DB::table('media')->where('id', $this->media)->value('diffusion_zone'))->toBeNull();
    $this->postJson('/api/v1/journalists/rattachement/annuler', ['annulation' => $jeton])->assertStatus(410); // une seule fois
});

test('une fiche déplacée depuis vers un autre média n’est pas touchée', function () {
    $a = ($this->fiche)('ZZA');
    $jeton = $this->postJson('/api/v1/journalists/rattachement', ['media_raw' => 'Gazette ZZ (brut)', 'media_id' => $this->media])->json('annulation');
    $autre = (int) DB::table('media')->insertGetId(['workspace_id' => $this->ws, 'name' => 'Radio ZZ', 'media_type' => 'radio', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('journalists')->where('id', $a)->update(['media_id' => $autre]);
    $this->postJson('/api/v1/journalists/rattachement/annuler', ['annulation' => $jeton])->assertOk()->assertJsonPath('fiches_detachees', 0);
    expect((int) DB::table('journalists')->where('id', $a)->value('media_id'))->toBe($autre);
});

test('jeton d’un autre espace, compte en lecture seule : refusés', function () {
    $a = ($this->fiche)('ZZA');
    $jeton = $this->postJson('/api/v1/journalists/rattachement', ['media_raw' => 'Gazette ZZ (brut)', 'media_id' => $this->media])->json('annulation');
    $this->actingAs(($this->compte)('admin'))->postJson('/api/v1/journalists/rattachement/annuler', ['annulation' => $jeton])->assertStatus(410);
    $this->actingAs(($this->compte)('viewer', $this->ws))->postJson('/api/v1/journalists/rattachement/annuler', ['annulation' => $jeton])->assertForbidden();
    expect((int) DB::table('journalists')->where('id', $a)->value('media_id'))->toBe($this->media);
});

test('annulation en échec : le jeton sert encore', function () {
    $a = ($this->fiche)('ZZA');
    $jeton = $this->postJson('/api/v1/journalists/rattachement', ['media_raw' => 'Gazette ZZ (brut)', 'media_id' => $this->media])->json('annulation');
    $panne = true;
    DB::connection()->beforeExecuting(function (string $sql) use (&$panne): void {
        if ($panne && str_starts_with($sql, 'update "journalists"')) {
            throw new RuntimeException('panne simulée');
        }
    });
    $this->postJson('/api/v1/journalists/rattachement/annuler', ['annulation' => $jeton])->assertStatus(500);
    $panne = false;
    $this->postJson('/api/v1/journalists/rattachement/annuler', ['annulation' => $jeton])->assertOk()->assertJsonPath('fiches_detachees', 1);
    expect(DB::table('journalists')->where('id', $a)->value('media_id'))->toBeNull();
});

test('la zone reste si un autre rattachement du même média la justifie', function () {
    DB::table('journalists')->insert(['workspace_id' => $this->ws, 'last_name' => 'ZZC', 'media_raw' => 'Gazette ZZ, autre écriture', 'media_portee_raw' => 'National', 'created_at' => now(), 'updated_at' => now()]);
    ($this->fiche)('ZZA');
    $jeton = $this->postJson('/api/v1/journalists/rattachement', ['media_raw' => 'Gazette ZZ (brut)', 'media_id' => $this->media])->json('annulation');
    $this->postJson('/api/v1/journalists/rattachement', ['media_raw' => 'Gazette ZZ, autre écriture', 'media_id' => $this->media])->assertOk();
    $this->postJson('/api/v1/journalists/rattachement/annuler', ['annulation' => $jeton])->assertOk();
    expect(DB::table('media')->where('id', $this->media)->value('diffusion_zone'))->toBe('national');
});

test('le rattachement et son annulation laissent une trace, sans aucun nom', function () {
    ($this->fiche)('ZZA');
    $jeton = $this->postJson('/api/v1/journalists/rattachement', ['media_raw' => 'Gazette ZZ (brut)', 'media_id' => $this->media])->json('annulation');
    $this->postJson('/api/v1/journalists/rattachement/annuler', ['annulation' => $jeton])->assertOk();
    $lignes = DB::table('audit_logs')->where('workspace_id', $this->ws)->whereIn('event_type', ['PRESSE_RATTACHEMENT', 'PRESSE_RATTACHEMENT_ANNULE'])->orderBy('id')->get();
    expect($lignes->pluck('event_type')->all())->toBe(['PRESSE_RATTACHEMENT', 'PRESSE_RATTACHEMENT_ANNULE'])
        ->and((string) $lignes[0]->user_id)->toBe((string) $this->u->id)
        ->and($lignes->pluck('path')->implode(' '))->toContain('média ' . $this->media)->not->toContain('ZZ');
});
