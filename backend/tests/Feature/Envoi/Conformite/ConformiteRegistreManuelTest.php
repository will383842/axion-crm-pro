<?php

namespace Tests\Feature\Envoi\Conformite;

use App\Envoi\Conformite\RegistreOppositionManuel;
use Tests\Feature\Envoi\Routes\BaseRoutesEnvoi;
use Tests\Support\ContratOpenApiEnvoi;

/**
 * Le registre affiché et l'export « preuve » portent AUSSI les inscriptions manuelles et importées
 * (`envoi_oppositions_registre`), pas seulement les désinscriptions par lien. Données fictives.
 */
uses(BaseRoutesEnvoi::class)->group('envoi');

beforeEach(function () {
    $this->espace = $this->espace(true);
    $this->proprio = $this->compte($this->espace, 'owner');
    $registre = app(RegistreOppositionManuel::class);
    $registre->inscrire($this->espace->id, 'adresse', 'paul@zz-man.example.invalid', 'Demande RGPD', 'test');
    $registre->inscrire($this->espace->id, 'domaine', 'zz-refus.example.invalid', 'Courrier reçu', 'test');
    $autre = $this->espace(true);
    $registre->inscrire($autre->id, 'domaine', 'zz-autre-espace.example.invalid', 'Courrier reçu', 'test');
});

test('une inscription manuelle apparaît dans le registre, masquée pour une adresse, et compte au résumé', function () {
    $json = $this->actingAs($this->proprio)->getJson('/api/v1/envoi/opposition')->assertOk()->json();

    expect($json['resume'])->toMatchArray(['total' => 2, 'ce_mois' => 2, 'ce_mois_par_lien' => 0, 'domaines_entiers' => 1])
        ->and($json['meta']['total'])->toBe(2)
        ->and(array_column($json['data'], 'source'))->toBe(['manuel', 'manuel'])
        ->and(array_column($json['data'], 'portee'))->toEqualCanonicalizing(['adresse', 'domaine']);
    foreach ($json['data'] as $ligne) {
        expect(ContratOpenApiEnvoi::ecarts('commun.yaml', 'Opposition', $ligne))->toBe([]);
    }
    expect(json_encode($json))->toContain('zz-refus.example.invalid')
        ->not->toContain('paul@')->not->toContain('zz-autre-espace');
});

test('recherche : adresse entière ou domaine ; sans le droit de voir les coordonnées, aucun résultat', function () {
    $q = fn (string $r) => $this->actingAs($this->proprio)->getJson('/api/v1/envoi/opposition?q=' . $r)->assertOk()->json('meta.total');
    expect($q('paul@zz-man.example.invalid'))->toBe(1)->and($q('zz-refus'))->toBe(1)->and($q('inconnu'))->toBe(0);

    $restreint = $this->compte($this->espace, 'viewer');
    setPermissionsTeamId($this->espace->id);
    $restreint->givePermissionTo('users.manage');
    $this->actingAs($restreint)->getJson('/api/v1/envoi/opposition?q=paul@zz-man.example.invalid')->assertOk()->assertJsonPath('meta.total', 0);
});

test('pagination : lien et manuel dans une seule suite', function () {
    $p2 = $this->actingAs($this->proprio)->getJson('/api/v1/envoi/opposition?par_page=1&page=2')->assertOk()->json();
    expect($p2['data'])->toHaveCount(1)->and($p2['meta'])->toMatchArray(['total' => 2, 'pages' => 2]);
});

test('l’export « preuve » porte les inscriptions manuelles de SON espace', function () {
    $corps = $this->actingAs($this->proprio)->get('/api/v1/envoi/opposition/export')->assertOk()->streamedContent();

    expect($corps)->toContain('paul@zz-man.example.invalid')->toContain('zz-refus.example.invalid')
        ->toContain('manuel')->not->toContain('zz-autre-espace');
});

test('le compteur des réglages compte aussi les inscriptions manuelles', function () {
    $this->actingAs($this->proprio)->getJson('/api/v1/envoi/reglages/apercu')->assertOk()->assertJsonPath('oppositions', 2);
});
