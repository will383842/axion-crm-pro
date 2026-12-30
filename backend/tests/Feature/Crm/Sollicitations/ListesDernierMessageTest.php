<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\SollicitationsFixtures as S;
use Tests\TestCase;

/* Colonne « Dernier message » des listes Entreprises, Contacts et Contacts (console). Données fictives, aucun envoi. */
uses(TestCase::class, RefreshDatabase::class);

/** @return array{0: array{ws: string, auteur: string}, 1: array{0: int, 1: int}, 2: array{0: int, 1: int}} espace, fiche servie, fiche jamais sollicitée */
function ldmMonde(object $test): array
{
    $m = S::monde();
    $slug = DB::table('workspaces')->where('id', $m['ws'])->value('slug');
    config(['crm.console_v2' => true, 'crm.ingest.business_workspace' => $slug]);
    $servie = S::fiche($m);
    $jamais = S::fiche($m);
    DB::table('companies')->whereIn('id', [$servie[0], $jamais[0]])->update(['relation_type' => 'prospect', 'lifecycle_stage' => 'qualifie']);
    S::servie($m, S::sequence($m, 'Campagne ZZ'), $servie, '2026-11-01 10:00:00+00', 'reponse');
    $test->actingAs(S::utilisateur($m, 'owner'));

    return [$m, $servie, $jamais];
}

/** @return array<int, mixed> identifiant de ligne => dernier message */
function ldmLignes(object $test, string $url): array
{
    return array_column($test->getJson($url)->assertOk()->json('data'), 'dernier_message', 'id');
}

test('les trois listes rendent le dernier message de la page, et null pour qui n\'a rien reçu', function () {
    [, $servie, $jamais] = ldmMonde($this);
    $attendu = ['date' => '2026-11-01T10:00:00+00:00', 'campagne' => 'Campagne ZZ', 'resultat' => 'repondu'];

    foreach (['/api/v1/companies?vue=liste' => 0, '/api/v1/contacts?x=1' => 1, '/api/v1/crm/contacts-hub?x=1' => 0] as $url => $cle) {
        $lignes = ldmLignes($this, $url);
        expect($lignes)->toHaveKeys([$servie[$cle], $jamais[$cle]])
            ->and($lignes[$servie[$cle]])->toBe($attendu)
            ->and($lignes[$jamais[$cle]])->toBeNull();
    }
});

test('une seule lecture du registre par page', function () {
    ldmMonde($this);
    $lectures = 0;
    DB::listen(function ($requete) use (&$lectures) {
        $lectures += str_contains($requete->sql, 'envoi_registre_envois') ? 1 : 0;
    });
    $this->getJson('/api/v1/companies?vue=liste')->assertOk();

    expect($lectures)->toBe(1);
});

test('lecture en panne : la liste reste servie et le dit', function () {
    [, $servie] = ldmMonde($this);
    DB::statement('ALTER TABLE envoi_registre_envois RENAME TO zz_registre_en_panne');

    foreach (['/api/v1/companies?vue=liste', '/api/v1/contacts?x=1', '/api/v1/crm/contacts-hub?x=1'] as $url) {
        $lu = $this->getJson($url)->assertOk()->json();
        expect($lu['data'])->toHaveCount(2)->and($lu['meta']['sollicitations_illisibles'] ?? null)->toBeTrue()
            ->and(array_filter(array_column($lu['data'], 'dernier_message')))->toBe([]);
    }
});

test('Envoi non actif pour l\'espace : aucune lecture du registre, ni sur les listes ni sur la fiche', function () {
    [$m, $servie] = ldmMonde($this);
    DB::table('workspaces')->where('id', $m['ws'])->update(['settings' => '{}']);
    $lectures = 0;
    DB::listen(function ($requete) use (&$lectures) {
        $lectures += str_contains($requete->sql, 'envoi_registre_envois') ? 1 : 0;
    });

    expect(ldmLignes($this, '/api/v1/companies?vue=liste')[$servie[0]])->toBeNull()
        ->and($this->getJson("/api/v1/companies/{$servie[0]}")->assertOk()->json())->not->toHaveKey('envois')
        ->and($lectures)->toBe(0);
});
