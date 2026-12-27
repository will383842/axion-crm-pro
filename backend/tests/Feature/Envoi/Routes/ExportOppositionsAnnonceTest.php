<?php

namespace Tests\Feature\Envoi\Routes;

/**
 * L'écran des demandes de droits n'affiche « Exporter le registre des oppositions » que si le serveur l'annonce : il l'annonce exactement quand
 * `GET /envoi/opposition/export` servirait le compte (produit Envoi actif, `workspaces.manage` ET `data.export`). Données inventées.
 */
uses(BaseRoutesEnvoi::class)->group('envoi');

const LISTE_DEMANDES = '/api/v1/rgpd/requests';

test('propriétaire d’un espace qui a le produit Envoi : l’export est annoncé, la liste garde sa forme, et la route répond', function () {
    $owner = $this->compte($this->espace(true), 'owner');
    $this->actingAs($owner)->getJson(LISTE_DEMANDES)->assertOk()
        ->assertJsonPath('export_oppositions', true)
        ->assertJsonStructure(['data', 'current_page', 'last_page', 'total']);
    $this->actingAs($owner)->get('/api/v1/envoi/opposition/export')->assertOk();
});

test('sans les droits de la route : pas d’annonce', function (string $role) {
    $compte = $this->compte($this->espace(true), $role);
    $this->actingAs($compte)->getJson(LISTE_DEMANDES)->assertOk()->assertJsonPath('export_oppositions', false);
    $this->actingAs($compte)->get('/api/v1/envoi/opposition/export')->assertForbidden();
})->with(['admin', 'operator', 'viewer']);

test('espace sans le produit Envoi : pas d’annonce, même pour le propriétaire', function () {
    $owner = $this->compte($this->espace(false), 'owner');
    $this->actingAs($owner)->getJson(LISTE_DEMANDES)->assertOk()->assertJsonPath('export_oppositions', false);
    $this->actingAs($owner)->get('/api/v1/envoi/opposition/export')->assertNotFound();
});
