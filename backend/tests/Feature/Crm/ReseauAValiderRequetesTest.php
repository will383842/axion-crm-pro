<?php

/**
 * « Contacts à valider », détail d'une ligne : les fiches proches protégées se lisent en UNE requête d'étiquettes,
 * pas une par fiche ni par champ. Données fictives.
 */

use App\Models\Workspace;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\BancMicroCrm as B;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    B::ouvrir();
    Http::fake(['*' => Http::response(['ok' => true])]);
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->ws = (string) Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'axion-ia', 'name' => 'WS', 'settings' => []])->id;
    config(['crm.ingest.business_workspace' => 'axion-ia']);
    $this->actingAs(B::compte($this->ws));
});

it('trois fiches proches : une seule lecture des étiquettes de protection', function (): void {
    $ids = array_map(fn (string $siren): int => B::fiche($this->ws, ['siren' => $siren]), ['732829320', '552100554', '542051180']);
    $candidats = array_map(static fn (int $id): array => ['entite' => 'entreprise', 'id' => $id, 'motif' => 'nom_ville_fort', 'score' => 0.9, 'a_la_corbeille' => false], $ids);
    $enr = B::file($this->ws, ['candidats' => json_encode($candidats), 'action_proposee' => 'a_arbitrer', 'statut' => 'a_arbitrer']);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $this->getJson("/api/v1/crm/reseau/a-valider/{$enr}")->assertOk()->assertJsonCount(3, 'data.entreprises_candidates')->assertJsonPath('data.entreprises_candidates.0.protegee', false);
    $lectures = array_filter(DB::getQueryLog(), static fn (array $q): bool => str_contains($q['query'], 'inner join "tags"') && str_contains($q['query'], 'from "company_tag"'));
    DB::disableQueryLog();

    expect($lectures)->toHaveCount(1);
});
