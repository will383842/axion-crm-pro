<?php

namespace Tests\Feature\Envoi;

use Illuminate\Support\Facades\DB;
use Tests\Feature\Envoi\Routes\BaseRoutesEnvoi;

uses(BaseRoutesEnvoi::class)->group('envoi');

/** @return list<array<string, mixed>> n constats fictifs, un par domaine (.invalid) */
function lotReputation(int $n, array $surcharges = []): array
{
    $lot = [];
    for ($i = 1; $i <= $n; $i++) {
        $lot[] = array_merge([
            'source' => 'google_postmaster',
            'ressource_type' => 'domaine',
            'ressource' => "envoi-{$i}.example.invalid",
            'jour' => now()->format('Y-m-d'),
            'reputation' => 'bonne',
            'preuve' => "Lu dans Postmaster Tools : domaine {$i} en bonne réputation ce jour.",
        ], $surcharges[$i] ?? []);
    }

    return $lot;
}

test('lot de 12 domaines : tout est enregistré, un constat mauvais retient la chauffe', function () {
    $espace = $this->espace(true);
    $owner = $this->compte($espace, 'owner');

    $r = $this->actingAs($owner)->postJson('/api/v1/envoi/reputation/constats/lot', ['constats' => lotReputation(12, [5 => ['reputation' => 'mauvaise']])]);

    $r->assertCreated()->assertJsonCount(12, 'data')->assertJsonPath('pauses_ouvertes', 1);
    expect(DB::table('envoi_reputation_constats')->where('workspace_id', $espace->id)->count())->toBe(12);
    $pauses = DB::table('envoi_pauses')->where('workspace_id', $espace->id)->whereNull('levee_le')->get();
    expect($pauses)->toHaveCount(1)->and($pauses[0]->motif)->toBe('reputation_mauvaise')->and($pauses[0]->fournisseur)->toBe('gmail');
    expect($this->resolutions)->toBe(0);
});

test('lot sans constat mauvais : aucune pause ; une pause existante n’est jamais levée', function () {
    $espace = $this->espace(true);
    $owner = $this->compte($espace, 'owner');
    $this->actingAs($owner)->postJson('/api/v1/envoi/reputation/constats/lot', ['constats' => lotReputation(2, [1 => ['reputation' => 'mauvaise']])])->assertCreated();
    $this->actingAs($owner)->postJson('/api/v1/envoi/reputation/constats/lot', ['constats' => lotReputation(3, [1 => ['jour' => now()->subDay()->format('Y-m-d')]])])
        ->assertCreated()->assertJsonPath('pauses_ouvertes', 0);

    expect(DB::table('envoi_pauses')->where('workspace_id', $espace->id)->whereNull('levee_le')->count())->toBe(1);
});

test('lot invalide : 422 et RIEN n’est écrit (13 constats, adresse e-mail en ressource, preuve trop courte)', function (array $corps) {
    $espace = $this->espace(true);

    $this->actingAs($this->compte($espace, 'owner'))->postJson('/api/v1/envoi/reputation/constats/lot', $corps)->assertStatus(422);

    expect(DB::table('envoi_reputation_constats')->count())->toBe(0)
        ->and(DB::table('envoi_pauses')->count())->toBe(0);
})->with([
    'treize' => [fn () => ['constats' => lotReputation(13)]],
    'vide' => [fn () => ['constats' => []]],
    'adresse' => [fn () => ['constats' => lotReputation(3, [2 => ['ressource' => 'nom@exemple.invalid']])]],
    'preuve courte' => [fn () => ['constats' => lotReputation(3, [3 => ['preuve' => 'court']])]],
    'doublon' => [fn () => ['constats' => array_merge(lotReputation(2), lotReputation(1))]],
]);

test('rejeu du même lot : aucune ligne en plus, une seule pause', function () {
    $espace = $this->espace(true);
    $owner = $this->compte($espace, 'owner');
    $corps = ['constats' => lotReputation(3, [2 => ['reputation' => 'mauvaise']])];

    $this->actingAs($owner)->postJson('/api/v1/envoi/reputation/constats/lot', $corps)->assertCreated();
    $this->actingAs($owner)->postJson('/api/v1/envoi/reputation/constats/lot', $corps)->assertOk()->assertJsonPath('pauses_ouvertes', 0);

    expect(DB::table('envoi_reputation_constats')->count())->toBe(3)
        ->and(DB::table('envoi_pauses')->whereNull('levee_le')->count())->toBe(1);
});

test('permissions et cloisonnement : propriétaire seul ; espace sans produit 404 ; autre espace intact', function () {
    $espace = $this->espace(true);
    $corps = ['constats' => lotReputation(1)];
    foreach (['admin', 'operator', 'viewer'] as $role) {
        $this->actingAs($this->compte($espace, $role))->postJson('/api/v1/envoi/reputation/constats/lot', $corps)->assertForbidden();
    }
    $this->actingAs($this->compte($this->espace(false), 'owner'))->postJson('/api/v1/envoi/reputation/constats/lot', $corps)->assertNotFound();
    $autre = $this->espace(true);
    $this->actingAs($this->compte($espace, 'owner'))->postJson('/api/v1/envoi/reputation/constats/lot', ['constats' => lotReputation(2, [1 => ['reputation' => 'mauvaise']])])->assertCreated();

    expect(DB::table('envoi_reputation_constats')->where('workspace_id', $autre->id)->count())->toBe(0)
        ->and(DB::table('envoi_pauses')->where('workspace_id', $autre->id)->count())->toBe(0);
});
