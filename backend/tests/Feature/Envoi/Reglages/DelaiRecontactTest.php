<?php

use App\Envoi\Campagnes\ReglesSollicitation;
use App\Envoi\Reglages\AssouplissementRefuse;
use App\Envoi\Reglages\ReglesPrudence;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Envoi\Routes\BaseRoutesEnvoi;
use Tests\Support\ContratOpenApiEnvoi;

/** PR-3 : délai de recontact (minimum, ne peut que monter) et pression par organisation (1 à 10). Sans migration. */
uses(BaseRoutesEnvoi::class)->group('envoi');

function reglesDelai(array $m = []): array
{
    return array_merge([
        'pause_si_refus_pct' => 2.0, 'pause_si_plaintes_pour_mille' => 1.0, 'test_du_matin_bloquant' => true,
        'frein_reponses_par_jour' => 15, 'pression_max_par_organisation_30j' => 3, 'heure_de' => '08:00',
        'heure_a' => '19:00', 'jours_ouvres_seulement' => true,
    ], $m);
}

test('défauts : délai de recontact 90 jours (celui qui s’applique), pression 3', function () {
    expect(ReglesPrudence::defauts()['delai_recontact_jours'])->toBe(90)
        ->and(ReglesPrudence::defauts()['pression_max_par_organisation_30j'])->toBe(3);
});

test('délai de recontact : bornes 30 à 365 et pression 1 à 10', function () {
    foreach ([29, 0, 366, '45', 45.5] as $v) {
        expect(ReglesPrudence::invalide(['delai_recontact_jours' => $v]))->not->toBeNull();
    }
    foreach ([30, 90, 365] as $v) {
        expect(ReglesPrudence::invalide(['delai_recontact_jours' => $v]))->toBeNull();
    }
    foreach ([0, 11] as $v) {
        expect(ReglesPrudence::invalide(['pression_max_par_organisation_30j' => $v]))->not->toBeNull();
    }
    foreach ([1, 10] as $v) {
        expect(ReglesPrudence::invalide(['pression_max_par_organisation_30j' => $v]))->toBeNull();
    }
});

test('délai de recontact : ne peut que monter (unitaire)', function () {
    $base = ['delai_recontact_jours' => 60];
    expect(ReglesPrudence::durcir($base, ['delai_recontact_jours' => 90])['delai_recontact_jours'])->toBe(90);
    expect(fn () => ReglesPrudence::durcir($base, ['delai_recontact_jours' => 45]))->toThrow(AssouplissementRefuse::class);
});

test('API : lecture par défaut, écriture, refus 422 sous 30 et au-dessus de 365, baisse refusée', function () {
    $ws = $this->espace(true);
    $owner = $this->compte($ws, 'owner');

    $lu = $this->actingAs($owner)->getJson('/api/v1/envoi/reglages/regles')->assertOk();
    expect($lu->json('delai_recontact_jours'))->toBe(90)->and($lu->json('pression_max_par_organisation_30j'))->toBe(3);

    $this->actingAs($owner)->putJson('/api/v1/envoi/reglages/regles', reglesDelai(['delai_recontact_jours' => 29]))
        ->assertStatus(422)->assertJsonPath('error', 'validation');
    $this->actingAs($owner)->putJson('/api/v1/envoi/reglages/regles', reglesDelai(['delai_recontact_jours' => 366]))->assertStatus(422);
    $this->actingAs($owner)->putJson('/api/v1/envoi/reglages/regles', reglesDelai(['pression_max_par_organisation_30j' => 11]))->assertStatus(422);

    $r = $this->actingAs($owner)->putJson('/api/v1/envoi/reglages/regles', reglesDelai(['delai_recontact_jours' => 120, 'pression_max_par_organisation_30j' => 2]))->assertOk();
    expect($r->json('delai_recontact_jours'))->toBe(120)->and($r->json('pression_max_par_organisation_30j'))->toBe(2)
        ->and(ContratOpenApiEnvoi::ecarts('conformite.yaml', 'Regles', $r->json()))->toBe([]);

    $this->actingAs($owner)->putJson('/api/v1/envoi/reglages/regles', reglesDelai(['delai_recontact_jours' => 60, 'pression_max_par_organisation_30j' => 2]))
        ->assertStatus(422)->assertJsonPath('error', 'assouplissement_refuse');
    expect(DB::table('envoi_reglages')->where('workspace_id', $ws->id)->where('cle', 'regles.delai_recontact_jours')->value('valeur'))->toBe('120');

    // un client ancien qui n'envoie pas le champ reste accepté
    $this->actingAs($owner)->putJson('/api/v1/envoi/reglages/regles', reglesDelai(['pression_max_par_organisation_30j' => 2]))->assertOk();
});

test('le délai affiché est celui que la préparation applique, jamais un autre nombre', function (array $reglages, int $personne, int $entreprise) {
    $ws = $this->espace(true);
    foreach ($reglages as $cle => $valeur) {
        DB::table('envoi_reglages')->insert(['workspace_id' => $ws->id, 'cle' => $cle, 'valeur' => $valeur, 'auteur' => 'banc']);
    }

    $lu = $this->actingAs($this->compte($ws, 'owner'))->getJson('/api/v1/envoi/reglages/regles')->assertOk();

    expect($lu->json('delai_recontact_jours'))->toBe($personne)->and($lu->json('delai_entreprise_jours'))->toBe($entreprise)
        ->and(ReglesSollicitation::delais($ws->id))->toBe([$entreprise, $personne])
        ->and(ContratOpenApiEnvoi::ecarts('conformite.yaml', 'Regles', $lu->json()))->toBe([]);
})->with([
    'rien de réglé' => [[], 90, 90],
    'ancien réglage de 45 jours, sans effet' => [['regles.delai_recontact_jours' => '45'], 90, 90],
    'relevé à 180' => [['regles.delai_recontact_jours' => '180'], 180, 90],
    'clés posées en base' => [['envoi.delai_personne_jours' => '30', 'envoi.delai_entreprise_jours' => '0'], 30, 0],
    'illisibles' => [['envoi.delai_personne_jours' => 'abc', 'envoi.delai_entreprise_jours' => '999'], 90, 90],
]);
