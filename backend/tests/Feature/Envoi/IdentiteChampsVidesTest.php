<?php

namespace Tests\Feature\Envoi;

use Tests\Feature\Envoi\Routes\BaseRoutesEnvoi;

/**
 * Le middleware global change une chaîne vide en `null` : un champ laissé vide (par exemple le bloc d'information, que
 * l'écran ne permet pas de saisir) ne doit pas rendre l'identité de l'expéditeur impossible à enregistrer.
 */
uses(BaseRoutesEnvoi::class)->group('envoi');

beforeEach(function () {
    $this->espace = $this->espace(true);
    $this->proprio = $this->compte($this->espace, 'owner');
    $this->corps = [
        'raison_sociale' => 'ZZ Recette SAS', 'forme' => 'SAS', 'adresse_postale' => '1 rue Fictive', 'signature' => '',
        'lien_desinscription' => true, 'lien_rendez_vous' => null, 'bloc_information' => '',
    ];
});

test('des champs vides s’enregistrent, et reviennent vides', function () {
    $this->actingAs($this->proprio)->putJson('/api/v1/envoi/reglages/identite', $this->corps)
        ->assertOk()->assertJsonPath('raison_sociale', 'ZZ Recette SAS')->assertJsonPath('signature', '')->assertJsonPath('bloc_information', '');
});

test('un champ absent ou d’un autre type reste refusé', function () {
    $sans = $this->corps;
    unset($sans['bloc_information']);
    $this->actingAs($this->proprio)->putJson('/api/v1/envoi/reglages/identite', $sans)->assertUnprocessable();
    $this->actingAs($this->proprio)->putJson('/api/v1/envoi/reglages/identite', ['signature' => 3] + $this->corps)->assertUnprocessable();
});
