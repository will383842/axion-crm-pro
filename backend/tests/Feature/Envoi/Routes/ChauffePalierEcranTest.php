<?php

namespace Tests\Feature\Envoi\Routes;

use App\Envoi\Chauffe\DepotChauffe;
use App\Envoi\Chauffe\DepotIps;
use App\Envoi\Chauffe\GardeChauffe;
use App\Envoi\JourEnvoi;
use App\Support\WorkspaceContext;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ContratOpenApiEnvoi;

uses(BaseRoutesEnvoi::class)->group('envoi');

/* Les écrans Chauffe et Adresses montrent les chiffres que la garde applique, réglage du palier compris. */

test('ecran_egal_porte : au-dessus de 3, les deux écrans affichent les plafonds appliqués', function (int $palier, int $boite, int $domaine, int $ip) {
    config(['envoi.chauffe_palier_max' => $palier, 'envoi.plafond_jour' => 300, 'envoi.plafond_global_jour' => 300]);
    app()->forgetInstance(GardeChauffe::class);
    $ws = $this->espace(true);
    $depot = app(DepotChauffe::class);
    WorkspaceContext::run($ws->id, fn () => DB::table('envoi_journal_commandes')->insert([
        'workspace_id' => $ws->id, 'commande' => 'chauffe_palier_max', 'auteur' => 'test', 'jour' => '2026-01-01',
        'details' => json_encode(['avant' => 3, 'apres' => $palier]),
    ]));
    $jour = JourEnvoi::de(new DateTimeImmutable('now'));
    DB::table('envoi_domaines')->insert(['workspace_id' => $ws->id, 'nom' => 'ecran.example.test', 'achete_le' => '2026-01-01', 'flux' => 'prospection']);
    app(DepotIps::class)->ajouter($ws->id, '10.0.0.9', 'prospection', 'test');
    app(DepotIps::class)->lier($ws->id, 'ecran.example.test', '10.0.0.9', 'test');
    foreach (range(1, 4) as $n) {
        $id = (string) Str::uuid();
        WorkspaceContext::run($ws->id, fn () => DB::table('envoi_boites')->insert([
            'id' => $id, 'workspace_id' => $ws->id, 'adresse' => "b{$n}@ecran.example.test", 'hote' => 'smtp.exemple.invalid', 'port' => 587,
            'identifiants_chiffres' => 'x',
        ]));
        for ($i = 1; $i <= 55; $i++) {
            $depot->incrementer($ws->id, $id, $jour->modify("-{$i} days"), 'autre', 'envoyes', 150);
        }
    }
    for ($i = 1; $i <= 80; $i++) {
        $depot->incrementer($ws->id, '10.0.0.9', $jour->modify("-{$i} days"), 'autre', 'envoyes', 1500, 'ip');
    }
    $compte = $this->compte($ws, 'admin');
    $adresses = $this->actingAs($compte)->getJson('/api/v1/envoi/boites/adresses')->assertOk()->json('data');
    expect(array_column($adresses, 'limite_envoi'))->toBe([$boite, $boite, $boite, $boite]);
    $j = $this->actingAs($compte)->getJson('/api/v1/envoi/chauffe')->assertOk()->json();
    expect(ContratOpenApiEnvoi::ecartsReponse('infrastructure.yaml', '/envoi/chauffe', 'get', 200, $j))->toBe([]);
    $totaux = array_column($j['ressources'], 'total_palier', 'id');
    expect($totaux['domaine:ecran.example.test'])->toBe($domaine)->and($totaux['ip:10.0.0.9'])->toBe($ip)
        ->and($j['termes']['courbe_domaine'])->toBe($domaine)->and($j['termes']['courbe_ip'])->toBe($ip)
        ->and($j['termes']['plafond_boites'])->toBe(4 * $boite)->and($j['termes']['plafond_serveur'])->toBe(300)
        ->and($j['budget_du_jour'])->toBe(min($domaine, 300))
        ->and(json_encode($j))->not->toContain('palier_max');
})->with([[8, 75, 300, 300], [12, 125, 500, 1500]]);

test('ecran_egal_porte : au palier 3, l\'écran Adresses montre le quota de la boîte, plus 125', function () {
    $ws = $this->espace(true);
    WorkspaceContext::run($ws->id, fn () => DB::table('envoi_boites')->insert([
        'id' => (string) Str::uuid(), 'workspace_id' => $ws->id, 'adresse' => 'a@neuf.example.test', 'hote' => 'smtp.exemple.invalid', 'port' => 587,
        'identifiants_chiffres' => 'x',
    ]));
    expect($this->actingAs($this->compte($ws, 'admin'))->getJson('/api/v1/envoi/boites/adresses')->json('data.0.limite_envoi'))->toBe(10);
});
