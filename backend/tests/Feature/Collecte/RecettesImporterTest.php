<?php

use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/* V1-45 — `crm:collecte:recettes-importer --appliquer` avec la base et la RLS active. Domaines inventés (exemple.test). */
uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    Http::preventStrayRequests();
    $GLOBALS['riFichiers'] = [];
});
afterEach(function () {
    foreach ($GLOBALS['riFichiers'] ?? [] as $f) {
        @unlink($f);
    }
});

function riEspace(): string
{
    return (string) Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'ri-' . Str::random(8), 'name' => 'Ri'])->id;
}

function riSite(string $espace, string $domaine = 'exemple.test', array $plus = []): string
{
    $id = (string) Str::uuid();
    DB::table('collecte_sites')->insert(['id' => $id, 'workspace_id' => $espace, 'domaine' => $domaine, 'statut' => 'brouillon', 'delai_ms' => 1000, ...$plus]);

    return $id;
}

/** Bascule la transaction du test sur le rôle applicatif non-propriétaire : la RLS (ENABLE + FORCE) s'applique réellement. */
function riSousRls(): void
{
    DB::statement('SET LOCAL ROLE axion_app');
}

function recFichier(array $entrees): string
{
    $f = tempnam(sys_get_temp_dir(), 'ri');
    file_put_contents($f, json_encode(['format' => 'recettes-privees.v1', 'sites' => $entrees]));
    $GLOBALS['riFichiers'][] = $f;

    return $f;
}

function riEntree(array $surcharge = [], string $domaine = 'exemple.test'): array
{
    $brut = str_replace('exemple.test', $domaine, (string) file_get_contents(base_path('../docs/collecte/recettes-privees.exemple.json')));

    return array_replace(json_decode($brut, true)['sites'][0], $surcharge);
}

test('--appliquer sous la RLS : écrit la version suivante dans le bon espace, avec trace d\'audit', function () {
    $a = riEspace();
    $b = riEspace();
    $sa = riSite($a);
    riSite($b); // même domaine dans un autre espace : jamais touché
    $f = recFichier([riEntree()]);
    riSousRls();

    $this->artisan('crm:collecte:recettes-importer', ['chemin' => $f, '--appliquer' => true, '--espace' => $a, '--sans-reseau' => true])->assertExitCode(0);
    $this->artisan('crm:collecte:recettes-importer', ['chemin' => $f, '--appliquer' => true, '--espace' => $a, '--sans-reseau' => true])->assertExitCode(0);

    DB::statement('RESET ROLE');
    expect(DB::table('collecte_recettes')->where('workspace_id', $a)->where('site_id', $sa)->orderBy('version')->pluck('version')->all())->toBe([1, 2])
        ->and(DB::table('collecte_recettes')->where('workspace_id', $a)->where('version', 2)->value('version_parente'))->toBe(1)
        ->and(DB::table('collecte_recettes')->where('workspace_id', $b)->count())->toBe(0)
        ->and(DB::table('audit_logs')->where('event_type', 'COLLECTE_RECETTE_IMPORT')->where('workspace_id', $a)->count())->toBe(2);
});

test('--appliquer : espace invalide ou inconnu, site absent, archivé ou clic non autorisé → rien d\'écrit', function () {
    $a = riEspace();
    $archive = riSite($a, 'ancien.test', ['statut' => 'archive']);
    riSite($a, 'sansclic.test');
    $nav = riEntree([], 'sansclic.test');
    $nav['recette']['moteur'] = 'navigateur';
    $nav['recette']['fiche']['etapes'] = [['action' => 'cliquer', 'selecteur' => 'button.voir', 'si_present' => true]];
    $nav['clic_autorise'] = true;

    $f = recFichier([riEntree()]);
    riSousRls();
    $this->artisan('crm:collecte:recettes-importer', ['chemin' => $f, '--appliquer' => true, '--espace' => 'pas-un-uuid'])->assertExitCode(2);
    $this->artisan('crm:collecte:recettes-importer', ['chemin' => $f, '--appliquer' => true, '--espace' => (string) Str::uuid()])->assertExitCode(2);
    $this->artisan('crm:collecte:recettes-importer', ['chemin' => $f, '--appliquer' => true, '--espace' => $a, '--sans-reseau' => true])
        ->expectsOutputToContain('site absent ou archivé')->assertExitCode(0);
    $g = recFichier([riEntree([], 'ancien.test')]);
    $this->artisan('crm:collecte:recettes-importer', ['chemin' => $g, '--appliquer' => true, '--espace' => $a, '--sans-reseau' => true])
        ->expectsOutputToContain('site absent ou archivé')->assertExitCode(0);
    $h = recFichier([$nav]);
    $this->artisan('crm:collecte:recettes-importer', ['chemin' => $h, '--appliquer' => true, '--espace' => $a, '--sans-reseau' => true])
        ->expectsOutputToContain('clic n\'est pas autorisé')->assertExitCode(0);

    DB::statement('RESET ROLE');
    expect(DB::table('collecte_recettes')->count())->toBe(0)->and($archive)->not->toBe('');
});

test('essai réseau : jamais sans espace, jamais sur un site archivé ou inconnu', function () {
    $a = riEspace();
    riSite($a, 'ancien.test', ['statut' => 'archive']);
    $f = recFichier([riEntree()]); // exemple.test : non enregistré
    $g = recFichier([riEntree([], 'ancien.test')]);
    riSousRls();

    $this->artisan('crm:collecte:recettes-importer', ['chemin' => $f])->expectsOutputToContain('aucune lecture réseau')->assertExitCode(0);
    $this->artisan('crm:collecte:recettes-importer', ['chemin' => $f, '--espace' => $a])->expectsOutputToContain('site absent ou archivé')->assertExitCode(0);
    $this->artisan('crm:collecte:recettes-importer', ['chemin' => $g, '--espace' => $a])->expectsOutputToContain('site absent ou archivé')->assertExitCode(0);

    Http::assertNothingSent();
    DB::statement('RESET ROLE');
    expect(DB::table('collecte_recettes')->count())->toBe(0)->and(DB::table('collecte_passages')->count())->toBe(0);
});

test('essai à blanc sur un site enregistré : plafond du jour atteint → aucune lecture, rien n\'est écrit', function () {
    $a = riEspace();
    riSite($a, 'exemple.test', ['plafond_jour' => 1]);
    Cache::put('collecte:lectures-jour:' . DB::table('collecte_sites')->value('id') . ':' . now('Europe/Paris')->format('Ymd'), 5);
    $f = recFichier([riEntree()]);
    Http::fake(['*' => Http::response('', 404)]);
    riSousRls();

    $this->artisan('crm:collecte:recettes-importer', ['chemin' => $f, '--espace' => $a])->assertExitCode(0);

    Http::assertNothingSent();
    DB::statement('RESET ROLE');
    expect(DB::table('collecte_recettes')->count())->toBe(0)->and(DB::table('collecte_passages')->count())->toBe(0);
});
