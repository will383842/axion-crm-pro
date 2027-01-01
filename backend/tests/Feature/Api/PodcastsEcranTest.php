<?php

/** Écran « Médias & Presse », vue Podcasts : filtres, tris, fiche, espace voisin. Données fictives. */

use App\Models\User;
use App\Models\Workspace;
use Carbon\Carbon;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/** @param  array<string, mixed>  $media */
function peMedia(string $espace, string $nom, ?array $podcast, array $media = []): int
{
    $id = (int) DB::table('media')->insertGetId($media + [
        'workspace_id' => $espace, 'name' => $nom, 'media_type' => 'podcast', 'created_at' => now(), 'updated_at' => now(),
    ]);
    if ($podcast !== null) {
        DB::table('media_podcasts')->insert($podcast + ['workspace_id' => $espace, 'media_id' => $id, 'releve_le' => '2026-12-01']);
    }

    return $id;
}

/** @return list<string> */
function peNoms(TestCase $t, string $requete): array
{
    return array_column($t->getJson('/api/v1/media?' . $requete)->assertOk()->json('data'), 'name');
}

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2027-01-01 12:00:00', 'UTC'));
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->ws = (string) Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'pe-' . Str::random(8), 'name' => 'Pe'])->id;
    $u = User::create(['id' => (string) Str::uuid(), 'email' => 'u-' . Str::random(8) . '@exemple.test', 'name' => 'Compte test',
        'password_hash' => 'x', 'current_workspace_id' => $this->ws, 'first_login_completed_at' => now()]);
    setPermissionsTeamId($this->ws);
    $u->assignRole('admin');
    $this->actingAs($u);

    peMedia($this->ws, 'ZZ Ancien', ['premier_episode' => '2018-01-01', 'dernier_episode' => '2026-03-01', 'note' => 40, 'nombre_episodes' => 90]);
    peMedia(
        $this->ws,
        'ZZ Vif',
        ['premier_episode' => '2024-05-01', 'dernier_episode' => '2026-12-01', 'note' => 85],
        ['email' => 'contact@zz-vif.example.invalid', 'editorial_theme' => 'Économie locale', 'region_code' => '84'],
    );
    peMedia($this->ws, 'ZZ Sans relevé', null);
});

afterEach(function () {
    Carbon::setTestNow();
});

test('la liste porte les dates, le nombre et la note', function () {
    $lignes = collect($this->getJson('/api/v1/media?filter[media_type]=podcast')->assertOk()->json('data'))->keyBy('name');

    expect($lignes['ZZ Vif']['podcast']['note'])->toBe(85)
        ->and($lignes['ZZ Vif']['podcast']['premier_episode'])->toBe('2024-05-01')
        ->and($lignes['ZZ Vif']['podcast']['dernier_episode'])->toBe('2026-12-01')
        ->and($lignes['ZZ Ancien']['podcast']['nombre_episodes'])->toBe(90)
        ->and($lignes['ZZ Sans relevé']['podcast'])->toBeNull();
});

test('filtres : note minimale, encore actif, coordonnee presente, theme, region', function () {
    expect(peNoms($this, 'filter[note_min]=50'))->toBe(['ZZ Vif'])
        ->and(peNoms($this, 'filter[actif]=true'))->toBe(['ZZ Vif'])
        ->and(peNoms($this, 'filter[actif]=false'))->toBe(['ZZ Ancien', 'ZZ Sans relevé'])
        ->and(peNoms($this, 'filter[coordonnee]=true'))->toBe(['ZZ Vif'])
        ->and(peNoms($this, 'filter[coordonnee]=false'))->toBe(['ZZ Ancien', 'ZZ Sans relevé'])
        ->and(peNoms($this, 'filter[theme]=économie'))->toBe(['ZZ Vif'])
        ->and(peNoms($this, 'filter[region_code]=84'))->toBe(['ZZ Vif']);
});

test('un journaliste joignable compte comme coordonnee, un opposé non', function () {
    $id = (int) DB::table('media')->where('name', 'ZZ Ancien')->value('id');
    DB::table('journalists')->insert(['workspace_id' => $this->ws, 'media_id' => $id, 'last_name' => 'ZZ Opposé',
        'email' => 'o@zz.example.invalid', 'opt_out' => true, 'created_at' => now(), 'updated_at' => now()]);
    expect(peNoms($this, 'filter[coordonnee]=true'))->toBe(['ZZ Vif']);

    DB::table('journalists')->update(['opt_out' => false]);
    expect(peNoms($this, 'filter[coordonnee]=true'))->toBe(['ZZ Ancien', 'ZZ Vif']);
});

test('tri par note (la meilleure d’abord) et par ancienneté (le plus ancien d’abord), sans relevé en dernier', function () {
    expect(peNoms($this, 'sort=-note'))->toBe(['ZZ Vif', 'ZZ Ancien', 'ZZ Sans relevé'])
        ->and(peNoms($this, 'sort=anciennete'))->toBe(['ZZ Ancien', 'ZZ Vif', 'ZZ Sans relevé']);
});

test('la fiche porte le podcast ; le relevé d’un autre espace n’est jamais servi ni filtrant', function () {
    $voisin = (string) Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'pv-' . Str::random(8), 'name' => 'Pv'])->id;
    $id = (int) DB::table('media')->where('name', 'ZZ Sans relevé')->value('id');
    DB::table('media_podcasts')->insert(['workspace_id' => $voisin, 'media_id' => $id, 'note' => 99, 'releve_le' => '2026-12-01']);

    expect(peNoms($this, 'filter[note_min]=90'))->toBe([]);
    expect($this->getJson("/api/v1/media/{$id}")->assertOk()->json('data.podcast'))->toBeNull();

    $vif = (int) DB::table('media')->where('name', 'ZZ Vif')->value('id');
    expect($this->getJson("/api/v1/media/{$vif}")->assertOk()->json('data.podcast.note'))->toBe(85);
});

test('la table des relevés force le cloisonnement par espace', function () {
    $table = DB::selectOne("SELECT relrowsecurity, relforcerowsecurity FROM pg_class WHERE relname = 'media_podcasts'");

    expect([(bool) $table->relrowsecurity, (bool) $table->relforcerowsecurity])->toBe([true, true]);
});
