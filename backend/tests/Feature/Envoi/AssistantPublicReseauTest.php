<?php

namespace Tests\Feature\Envoi;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Envoi\Routes\BaseRoutesEnvoi;

/**
 * V2-36e — un brouillon adressé au réseau (apporteurs, tout le monde) garde son public, ses critères et son texte. Il ne porte
 * AUCUNE cible de prospection : il reste un brouillon, rien ne peut partir aux contacts du CRM.
 */
uses(BaseRoutesEnvoi::class)->group('envoi');

beforeEach(function () {
    $this->ws = $this->espace(true);
    $this->owner = $this->compte($this->ws, 'owner');
    DB::table('companies')->insert(['workspace_id' => $this->ws->id, 'siren' => '600000002', 'denomination' => 'Société fictive', 'email_generic' => 'propre@apr.example.test']);
});

/** @param array<string, mixed> $corps */
function aprEtape(array $corps, ?string $id = null)
{
    $test = test();
    if ($id === null) {
        $r = $test->actingAs($test->owner)->postJson('/api/v1/envoi/brouillons', ['nom' => 'Réseau'])->assertCreated();
        $id = $r->json('id');
    }
    $version = $test->actingAs($test->owner)->getJson("/api/v1/envoi/brouillons/{$id}")->assertOk()->json('version');

    return $test->actingAs($test->owner)->putJson("/api/v1/envoi/brouillons/{$id}/etapes/1", $corps, ['If-Match' => (string) $version]);
}

test('public « apporteurs » : gardé dans le brouillon, sans cible de prospection, non validable ici', function (string $public) {
    Queue::fake();
    $reseau = ['public' => $public, 'criteres' => ['etat_contrat' => ['actif']], 'periode' => null, 'texte' => 'Des nouvelles.'];
    $id = aprEtape(['cible' => ['type' => 'tous', 'reference' => 'tous']])->assertOk()->json('id');
    $r = aprEtape(['reseau' => $reseau], $id)->assertOk();

    expect($r->json('contenu.reseau'))->toBe($reseau)
        ->and($r->json('contenu.cible'))->toBeNull()
        ->and($r->json('statut'))->toBe('brouillon');
    // La colonne ne désigne plus personne : « tous les contacts » choisi avant ne doit pas survivre.
    $cible = json_decode((string) DB::table('envoi_campagnes')->where('id', $id)->value('cible'), true);
    expect($cible['type'])->toBe('liste')->and($cible['reference'])->toBe('0');

    $controle = collect($this->actingAs($this->owner)->getJson("/api/v1/envoi/brouillons/{$id}/controles")->assertOk()->json('controles'))->firstWhere('code', 'cible_non_vide');
    expect($controle['etat'])->toBe('bloquant')->and($controle['detail'])->toContain('réseau');
    $this->actingAs($this->owner)->postJson("/api/v1/envoi/brouillons/{$id}/validation/code")->assertStatus(422);
    expect(DB::table('envoi_inscriptions')->count())->toBe(0);
    Queue::assertNothingPushed();
})->with(['apporteurs', 'tout_le_monde']);

test('revenir aux contacts retire le public réseau', function () {
    $id = aprEtape(['reseau' => ['public' => 'apporteurs', 'criteres' => [], 'periode' => null, 'texte' => '']])->assertOk()->json('id');
    $r = aprEtape(['cible' => ['type' => 'tous', 'reference' => 'tous']], $id)->assertOk();

    expect($r->json('contenu.reseau'))->toBeNull()->and($r->json('contenu.cible.type'))->toBe('tous');
});

test('public réseau mal formé ou critère inconnu : 422', function (mixed $reseau) {
    aprEtape(['reseau' => $reseau])->assertStatus(422);
})->with([
    'texte libre' => ['apporteurs'],
    'public inconnu' => [['public' => 'contacts', 'criteres' => [], 'periode' => null, 'texte' => '']],
    'usage de l’espace' => [['public' => 'apporteurs', 'criteres' => ['derniere_connexion' => ['min' => 1]], 'periode' => null, 'texte' => '']],
    'clé en trop' => [['public' => 'apporteurs', 'criteres' => [], 'periode' => null, 'texte' => '', 'flux' => 'prospection']],
]);
