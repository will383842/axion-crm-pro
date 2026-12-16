<?php

/**
 * V2-51 / V2-52 / V2-53 — catégories de médias, type « podcast », rattrapage,
 * filtre et compteurs par catégorie. Données FICTIVES (dépôt public).
 */

use App\Crm\Presse\DoublonsPresse;
use App\Crm\Taxonomy;
use App\Models\User;
use App\Models\Workspace;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function compteMediasPodcast(): array
{
    test()->seed(PermissionsAndRolesSeeder::class);
    $ws = Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'zz-' . Str::random(8), 'name' => 'ZZ']);
    $u = User::create([
        'id' => (string) Str::uuid(), 'email' => 'zz-' . Str::random(6) . '@podcast.test', 'name' => 'ZZ',
        'password_hash' => password_hash('MotDePasseDeTest2026!', PASSWORD_BCRYPT, ['cost' => 4]),
        'current_workspace_id' => $ws->id, 'first_login_completed_at' => now(),
    ]);
    setPermissionsTeamId($ws->id);
    $u->assignRole('admin');

    return [$u, (string) $ws->id];
}

function mediaZZ(string $ws, string $nom, string $type): void
{
    DB::table('media')->insert(['workspace_id' => $ws, 'name' => $nom, 'media_type' => $type, 'created_at' => now(), 'updated_at' => now()]);
}

test('chaque type de média est dans UNE seule catégorie, et podcast a la sienne', function () {
    $tous = array_merge(...array_column(Taxonomy::MEDIA_CATEGORIES, 'types'));
    expect($tous)->toEqualCanonicalizing(array_keys(Taxonomy::MEDIA_TYPE_VERS_ETIQUETTE))
        ->and(count($tous))->toBe(count(array_unique($tous)))
        ->and(Taxonomy::MEDIA_CATEGORIES['podcast']['types'])->toBe(['podcast'])
        ->and(DoublonsPresse::typesCouverts())->toBeTrue();
});

test('la base accepte le type podcast et refuse toujours un type inconnu', function () {
    [, $ws] = compteMediasPodcast();
    mediaZZ($ws, 'ZZ Podcast Un', 'podcast');
    expect(DB::table('media')->where('media_type', 'podcast')->count())->toBe(1);
    expect(fn () => DB::transaction(fn () => mediaZZ($ws, 'ZZ Inconnu', 'hologramme')))->toThrow(QueryException::class);
});

test('rattrapage : compte sans écrire, puis change le type sans rien effacer', function () {
    [, $ws] = compteMediasPodcast();
    mediaZZ($ws, 'ZZ Le Podcast du matin', 'portail_web');
    mediaZZ($ws, 'ZZ Journal Quotidien', 'presse_quotidien');

    Artisan::call('crm:presse:rattraper-podcasts', ['--espace' => $ws]);
    expect(DB::table('media')->where('media_type', 'podcast')->count())->toBe(0);

    Artisan::call('crm:presse:rattraper-podcasts', ['--espace' => $ws, '--appliquer' => true]);
    expect(DB::table('media')->where('media_type', 'podcast')->pluck('name')->all())->toBe(['ZZ Le Podcast du matin'])
        ->and(DB::table('media')->count())->toBe(2);
});

test('rattrapage : un 2e espace n\'est ni compté ni modifié', function () {
    [, $ws] = compteMediasPodcast();
    $autre = (string) Str::uuid();
    Workspace::create(['id' => $autre, 'slug' => 'zz-autre-' . Str::random(6), 'name' => 'ZZ Autre']);
    mediaZZ($ws, 'ZZ Podcast Mien', 'blog');
    mediaZZ($autre, 'ZZ Podcast Autre', 'blog');

    Artisan::call('crm:presse:rattraper-podcasts', ['--espace' => $ws]);
    expect(Artisan::output())->toContain('1 média(s) à rattraper');

    Artisan::call('crm:presse:rattraper-podcasts', ['--espace' => $ws, '--appliquer' => true]);
    expect(DB::table('media')->where('workspace_id', $ws)->value('media_type'))->toBe('podcast')
        ->and(DB::table('media')->where('workspace_id', $autre)->value('media_type'))->toBe('blog');
});

test('filtre par catégorie et compteurs par catégorie', function () {
    [$u, $ws] = compteMediasPodcast();
    mediaZZ($ws, 'ZZ Pod A', 'podcast');
    mediaZZ($ws, 'ZZ Pod B', 'podcast');
    mediaZZ($ws, 'ZZ Radio', 'radio');
    mediaZZ($ws, 'ZZ Quotidien', 'presse_quotidien');
    Cache::flush();

    $liste = $this->actingAs($u)->getJson('/api/v1/media?filter[categorie]=podcast')->assertOk()->json();
    $noms = collect($liste['data'] ?? [])->pluck('name')->sort()->values()->all();
    expect($noms)->toBe(['ZZ Pod A', 'ZZ Pod B']);

    $this->actingAs($u)->getJson('/api/v1/media?filter[categorie]=inexistante')->assertOk()
        ->assertJsonCount(0, 'data');

    $stats = $this->actingAs($u)->getJson('/api/v1/media/stats')->assertOk()->json();
    $c = $stats['data']['par_categorie'] ?? $stats['par_categorie'] ?? [];
    expect($c['podcast'])->toBe(2)->and($c['radio'])->toBe(1)->and($c['presse-ecrite'])->toBe(1)->and($c['web'])->toBe(0);
});
