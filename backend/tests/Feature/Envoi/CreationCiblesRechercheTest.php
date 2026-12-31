<?php

namespace Tests\Feature\Envoi;

use App\Envoi\Creation\AssistantCreation;
use App\Envoi\Creation\RechercheCibles;
use App\Support\WorkspaceContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Envoi\Routes\BaseRoutesEnvoi;

/**
 * Cibles de l'assistant : recherche d'une étiquette ou d'un segment au-delà des 50 premiers par nom, sur le nom et sur le
 * libellé simple affiché, sans accents ni casse. Préfixe `cer`. Données fictives.
 */
uses(BaseRoutesEnvoi::class)->group('envoi');

beforeEach(function () {
    $espace = $this->espace(true);
    $this->ws = $espace->id;
    $this->admin = $this->compte($espace, 'admin');
});

function cerEtiquette(string $ws, string $slug, ?string $nom = null, int $membres = 0): void
{
    $tag = (int) DB::table('tags')->insertGetId(['workspace_id' => $ws, 'slug' => $slug, 'name' => $nom ?? $slug]);
    for ($i = 0; $i < $membres; $i++) {
        $fiche = (int) DB::table('companies')->insertGetId(['workspace_id' => $ws, 'denomination' => 'Fiche fictive', 'siren' => (string) random_int(100_000_000, 999_999_999)]);
        DB::table('company_tag')->insert(['workspace_id' => $ws, 'company_id' => $fiche, 'tag_id' => $tag]);
    }
}

/**
 * Références rendues pour un type, lues sous le rôle applicatif (RLS), comme en service.
 *
 * @return list<string>
 */
function cerLire(string $ws, string $type, ?string $q = null, ?string $etiquette = null): array
{
    WorkspaceContext::set($ws);
    DB::statement('SET LOCAL ROLE "' . str_replace('"', '""', (string) config('database.connections.pgsql_app.username')) . '"');
    try {
        $cibles = app(AssistantCreation::class)->cibles($ws, $q, null, null, $etiquette);

        return array_values(array_column(array_filter($cibles, static fn (array $c): bool => $c['type'] === $type), 'reference'));
    } finally {
        DB::statement('RESET ROLE');
    }
}

function cerCinquantePremieres(string $ws): void
{
    for ($i = 1; $i <= 50; $i++) {
        cerEtiquette($ws, sprintf('aa-%02d', $i));
    }
}

test('cer 1 : une étiquette au-delà des 50 premières se trouve, sans accents ni casse', function () {
    cerCinquantePremieres($this->ws);
    cerEtiquette($this->ws, 'departement-07', 'Département 07');

    expect(cerLire($this->ws, 'etiquette'))->toHaveCount(50);
    expect(cerLire($this->ws, 'etiquette', 'DEPARTEMENT 07'))->toBe(['departement-07']);
    expect(cerLire($this->ws, 'etiquette', 'départ'))->toBe(['departement-07']);
});

test('cer 2 : la recherche porte sur le libellé simple affiché comme sur le nom', function () {
    cerEtiquette($this->ws, 'src:scraping-direction-finder', 'Collecte — Direction finder (LLM sur pages publiques)');

    expect(cerLire($this->ws, 'etiquette', 'dirigeants'))->toBe(['src:scraping-direction-finder']);
    expect(cerLire($this->ws, 'etiquette', 'collecte recherche des'))->toBe(['src:scraping-direction-finder']);
    expect(cerLire($this->ws, 'etiquette', 'finder'))->toBe(['src:scraping-direction-finder']);
    expect(cerLire($this->ws, 'etiquette', '%'))->toBe([]);
});

test('cer 3 : les étiquettes vides passent après les autres, 50 au plus', function () {
    cerCinquantePremieres($this->ws);
    cerEtiquette($this->ws, 'zz-remplie', null, 1);

    $lues = cerLire($this->ws, 'etiquette');
    expect($lues)->toHaveCount(50);
    expect(array_slice($lues, 0, 2))->toBe(['zz-remplie', 'aa-01']);
    expect(cerLire($this->ws, 'etiquette', 'a'))->toHaveCount(50);
});

test('cer 4 : l’étiquette déjà choisie reste proposée, hors des 50 et hors de la recherche ; jamais celle d’un autre espace', function () {
    cerCinquantePremieres($this->ws);
    cerEtiquette($this->ws, 'departement-07', 'Département 07');
    $autre = $this->espace(false)->id;
    cerEtiquette($autre, 'departement-99', 'Département 99');

    expect(cerLire($this->ws, 'etiquette', null, 'departement-07'))->toHaveCount(51)->toContain('departement-07');
    expect(cerLire($this->ws, 'etiquette', 'aa-01', 'departement-07'))->toBe(['departement-07', 'aa-01']);
    expect(cerLire($this->ws, 'etiquette', 'departement', 'departement-99'))->toBe(['departement-07']);
});

test('cer 5 : un segment au-delà des 50 premiers se trouve de la même façon', function () {
    $ligne = ['workspace_id' => $this->ws, 'criteria' => '{}', 'member_count' => 3, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()];
    for ($i = 1; $i <= 50; $i++) {
        DB::table('email_audiences')->insert($ligne + ['name' => sprintf('Aa %02d', $i)]);
    }
    $id = (string) DB::table('email_audiences')->insertGetId($ligne + ['name' => 'Écoles fictives']);

    expect(cerLire($this->ws, 'audience'))->toHaveCount(50)->not->toContain($id);
    expect(cerLire($this->ws, 'audience', 'ecoles'))->toBe([$id]);
});

test('cer 6 : le type demandé seul est rendu par la route', function () {
    cerEtiquette($this->ws, 'departement-07', 'Département 07');
    DB::table('listes_manuelles')->insert(['workspace_id' => $this->ws, 'nom' => 'Département fictif', 'created_at' => now(), 'updated_at' => now()]);

    $this->actingAs($this->admin)->getJson('/api/v1/envoi/creation/cibles?q=departement&type=etiquette')
        ->assertOk()->assertJsonPath('data.0.reference', 'departement-07')->assertJsonCount(1, 'data');
});

test('cer 7 : débit limité, 90 lectures par minute et par compte', function () {
    $limite = RateLimiter::limiter('envoi-cibles')(Request::create('/x', 'GET'));

    expect($limite->maxAttempts)->toBe(90);
    expect(Route::getRoutes()->match(Request::create('/api/v1/envoi/creation/cibles', 'GET'))->gatherMiddleware())->toContain('throttle:envoi-cibles');
});

test('cer 8 : les libellés simples du serveur sont ceux de l’écran', function () {
    $ecran = (string) file_get_contents(base_path('../frontend/src/lib/etiquettes.ts'));
    preg_match_all("/^  '?([a-z0-9-]+)'?: '(.+)',$/m", $ecran, $lignes);

    expect(RechercheCibles::SOURCES)->toBe(array_combine($lignes[1], $lignes[2]));
});
