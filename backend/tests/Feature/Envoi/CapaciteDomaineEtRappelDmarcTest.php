<?php

/**
 * Deux écarts entre écrans, données fictives :
 *  - le total « possibles » ne dépasse pas la limite du domaine, comme la porte d'envoi ;
 *  - « Santé » montre le même rappel DMARC que la page « Domaines ».
 */

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Envoi\Routes\BaseRoutesEnvoi;

uses(BaseRoutesEnvoi::class);

beforeEach(fn () => Carbon::setTestNow('2026-11-11 10:00:00'));
afterEach(fn () => Carbon::setTestNow());

function cdrBoite(string $ws, string $adresse): void
{
    DB::table('envoi_boites')->insert(['id' => (string) Str::uuid(), 'workspace_id' => $ws, 'adresse' => $adresse, 'hote' => 'smtp.example.test', 'port' => 587,
        'identifiants_chiffres' => 'x', 'etat' => 'active', 'limite_jour' => 30, 'limite_heure' => 5]);
}

test('cinq boîtes d’un même domaine : le total possible est la limite du domaine, pas leur somme', function () {
    config(['envoi.plafond_jour' => 1000, 'envoi.plafond_global_jour' => 1000]);
    $ws = $this->espace(true);
    foreach (range(1, 5) as $n) {
        cdrBoite($ws->id, "b{$n}@cdr.example");
    }
    $r = $this->actingAs($this->compte($ws, 'owner'))->getJson('/api/v1/envoi/boites')->assertOk()->json();

    $quota = $r['data'][0]['quota_jour'];
    expect($quota)->toBeGreaterThan(0)->and($r['volume_jour'])->toBe(['possibles' => 3 * $quota, 'limite' => 'boites']);
});

test('« Santé » montre le rappel DMARC noté, comme « Domaines »', function () {
    $ws = $this->espace(true);
    $id = DB::table('envoi_domaines')->insertGetId(['workspace_id' => $ws->id, 'nom' => 'cdr.example', 'achete_le' => '2026-01-01']);
    DB::table('envoi_domaines_parametres_dns')->insert(['workspace_id' => $ws->id, 'domaine' => 'cdr.example', 'role' => 'dmarc', 'valeur_lue' => 'v=DMARC1; p=none']);
    DB::table('envoi_domaines_rappels_dmarc')->insert(['workspace_id' => $ws->id, 'domaine_id' => $id, 'politique' => 'none', 'auteur' => 'essai', 'rappel_le' => '2026-12-01 08:00:00+00']);
    $this->actingAs($this->compte($ws, 'owner'));

    $domaines = $this->getJson('/api/v1/envoi/domaines')->assertOk()->json('data.0.dmarc_prochaine_etape');
    $sante = $this->getJson('/api/v1/envoi/sante')->assertOk()->json('domaines.0.dmarc_prochaine_etape');

    expect($domaines['le'])->not->toBeNull()->and($sante)->toBe($domaines);
});
