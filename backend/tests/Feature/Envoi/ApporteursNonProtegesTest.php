<?php

/**
 * « Apporteurs non protégés » : le nombre d'apporteurs sans empreinte d'adresse, même règle que `GardeApporteurs`. Données fictives.
 */

use App\Crm\Campagnes\GardeApporteurs;
use App\Support\ListeSuppression;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Envoi\Routes\BaseRoutesEnvoi;
use Tests\Support\ContratOpenApiEnvoi;
use Tests\Support\OriginesJeu;

uses(BaseRoutesEnvoi::class)->group('envoi');

/** @param  list<string>  $adresses */
function anpApporteur(array $adresses = []): void
{
    DB::table('reseau_apporteurs')->insert(['id' => (string) Str::uuid(), 'workspace_id' => DB::table('workspaces')->where('slug', 'reseau-apporteurs')->value('id'),
        'reference_externe' => 'anp-ref-' . Str::random(10), 'type' => 'particulier', 'statut' => 'actif',
        'empreintes' => '{' . implode(',', array_map(ListeSuppression::empreinte(...), $adresses)) . '}']);
}

test('santé : le nombre d’apporteurs sans empreinte, le même que celui qui suspend la prospection', function () {
    $espace = $this->espace(true);
    config(['crm.ingest.business_workspace' => $espace->slug]);
    $lire = fn () => $this->actingAs($this->compte($espace, 'admin'))->getJson('/api/v1/envoi/sante')->assertOk();

    expect($lire()->json('apporteurs_non_proteges'))->toBe(0);
    anpApporteur(['protege@anp.example.test']);
    anpApporteur();
    anpApporteur();
    $reponse = $lire();

    expect($reponse->json('apporteurs_non_proteges'))->toBe(2)
        ->and(GardeApporteurs::lire(['autre@anp.example.test'])['incomplete'])->toBeTrue()
        ->and(ContratOpenApiEnvoi::ecartsReponse('pilotage.yaml', '/envoi/sante', 'get', 200, $reponse->json()))->toBe([]);
});

test('santé, comptage en panne : la page part, la panne est dite, aucun zéro n’est rendu', function () {
    $espace = $this->espace(true);
    config(['crm.ingest.business_workspace' => $espace->slug]);
    anpApporteur();
    DB::connection()->beforeExecuting(static function (string $sql): void {
        if (str_contains($sql, 'count(*) AS n FROM reseau_apporteurs')) {
            throw new RuntimeException('panne simulée');
        }
    });
    $reponse = $this->actingAs($this->compte($espace, 'admin'))->getJson('/api/v1/envoi/sante')->assertOk();

    expect($reponse->json('apporteurs_non_proteges'))->toBeNull()
        ->and($reponse->json('apporteurs_comptage_en_panne'))->toBeTrue()
        ->and(ContratOpenApiEnvoi::ecartsReponse('pilotage.yaml', '/envoi/sante', 'get', 200, $reponse->json()))->toBe([]);
});

test('santé d’un autre espace : rien n’est dit des apporteurs', function () {
    $principal = $this->espace(true);
    $autre = $this->espace(true);
    config(['crm.ingest.business_workspace' => $principal->slug]);
    anpApporteur();

    $this->actingAs($this->compte($autre, 'admin'))->getJson('/api/v1/envoi/sante')->assertOk()->assertJsonPath('apporteurs_non_proteges', null);
});

test('liste des apporteurs : le nombre suit la règle, pas les filtres', function () {
    $espace = $this->espace(true);
    config(['crm.ingest.business_workspace' => $espace->slug, 'crm.console_v2' => true]);
    anpApporteur(['protege@anp.example.test']);
    anpApporteur();

    $this->actingAs(OriginesJeu::utilisateur($espace->id, 'owner', 'anp.owner@example.invalid'))->getJson('/api/v1/crm/reseau-apporteurs?statut=termine')->assertOk()
        ->assertJsonPath('meta.total', 0)->assertJsonPath('meta.non_proteges', 1);
});
