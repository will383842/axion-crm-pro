<?php

namespace Tests\Feature\Envoi\Routes;

use App\Envoi\Chauffe\DepotChauffe;
use App\Envoi\JourEnvoi;
use App\Models\Workspace;
use App\Support\WorkspaceContext;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\ContratOpenApiEnvoi;

uses(BaseRoutesEnvoi::class)->group('envoi');

/** $n jours d'envoi effectifs (20 par jour) se terminant la veille d'aujourd'hui (Paris) pour la ressource. */
function chaufferRoute(Workspace $ws, string $type, string $cle, int $n): void
{
    $depot = app(DepotChauffe::class);
    $aujourdhui = JourEnvoi::de(new DateTimeImmutable('now'));
    for ($i = 1; $i <= $n; $i++) {
        $depot->incrementer($ws->id, $cle, $aujourdhui->modify("-{$i} days"), 'autre', 'envoyes', 20, $type);
    }
}

function reculsEcrits(Workspace $ws): int
{
    return WorkspaceContext::run($ws->id, fn () => DB::table('envoi_chauffe_reculs')->where('workspace_id', $ws->id)->count());
}

function rangPalier(string $p): int
{
    return (int) substr($p, 1);
}

/** @return array{ws: Workspace, autre: Workspace, boite: string} */
function semerChauffe(object $t): array
{
    $nouvel = \Closure::bind(fn () => $this->espace(true), $t, BaseRoutesEnvoi::class);
    $ws = $nouvel();
    $autre = $nouvel();
    $boite = (string) Str::uuid();
    WorkspaceContext::run($ws->id, fn () => DB::table('envoi_boites')->insert([
        'id' => $boite, 'workspace_id' => $ws->id, 'adresse' => 'a@chauffe-a.exemple.test', 'hote' => 'smtp.exemple.invalid', 'port' => 587,
        'identifiants_chiffres' => 'x',
    ]));
    chaufferRoute($ws, 'ip', 'ip-a', 8);        // P2
    chaufferRoute($ws, 'domaine', $boite, 12);  // P3
    chaufferRoute($ws, 'ip', 'ip-neuve', 1);    // P1
    chaufferRoute($autre, 'ip', 'ip-autre', 8);

    return ['ws' => $ws, 'autre' => $autre, 'boite' => $boite];
}

test('GET /envoi/chauffe suit le contrat, ne résout pas ServeurEnvoi et ne montre que son espace', function () {
    Http::preventStrayRequests();
    $s = semerChauffe($this);
    // Reculer exige `workspaces.manage` : seul le propriétaire se le voit proposer.
    $r = $this->actingAs($this->compte($s['ws'], 'owner'))->getJson('/api/v1/envoi/chauffe')->assertOk();
    $j = $r->json();
    expect($this->resolutions)->toBe(0);
    expect(ContratOpenApiEnvoi::ecartsReponse('infrastructure.yaml', '/envoi/chauffe', 'get', 200, $j))->toBe([]);
    $ids = array_column($j['ressources'], 'id');
    sort($ids);
    expect($ids)->toBe(['domaine:chauffe-a.exemple.test', 'ip:ip-a', 'ip:ip-neuve'])
        ->and(json_encode($j))->not->toContain('ip-autre')
        ->and($j['paliers'])->toHaveCount(8)->and($j['budget_du_jour'])->toBeGreaterThanOrEqual(0)
        ->and($j['plafond_boite'])->toBe(150);
    $parId = array_column($j['ressources'], null, 'id');
    expect($parId['ip:ip-a']['palier'])->toBe('P2')->and($parId['ip:ip-a']['peut_reculer'])->toBeTrue()
        ->and($parId['domaine:chauffe-a.exemple.test']['palier'])->toBe('P3')->and($parId['domaine:chauffe-a.exemple.test']['libelle'])->toBe('chauffe-a.exemple.test')
        ->and($parId['ip:ip-neuve']['palier'])->toBe('P1')->and($parId['ip:ip-neuve']['peut_reculer'])->toBeFalse();
    expect(json_encode($j))->not->toContain('a@chauffe-a');
});

test('reculer écrit un recul, le renvoie conforme, et un second appel le même jour est sans nouvel effet', function () {
    Http::preventStrayRequests();
    $s = semerChauffe($this);
    $proprio = $this->compte($s['ws'], 'owner');
    $r = $this->actingAs($proprio)->postJson('/api/v1/envoi/chauffe/ip:ip-a/reculer')->assertOk();
    expect(ContratOpenApiEnvoi::ecartsReponse('infrastructure.yaml', '/envoi/chauffe/{id}/reculer', 'post', 200, $r->json()))->toBe([]);
    expect($r->json('id'))->toBe('ip:ip-a')->and($r->json('palier'))->toBe('P1')->and(reculsEcrits($s['ws']))->toBe(1);
    $this->actingAs($proprio)->postJson('/api/v1/envoi/chauffe/ip:ip-a/reculer')->assertOk();
    expect(reculsEcrits($s['ws']))->toBe(1)->and($this->resolutions)->toBe(0);
});

test('reculer est réservé au propriétaire : administrateur, opérateur et lecteur reçoivent 403, rien n\'est écrit', function () {
    $s = semerChauffe($this);
    foreach (['admin', 'operator', 'viewer'] as $role) {
        $this->actingAs($this->compte($s['ws'], $role))->postJson('/api/v1/envoi/chauffe/ip:ip-a/reculer')->assertForbidden();
    }
    expect(reculsEcrits($s['ws']))->toBe(0);
});

test('la ressource d\'un autre espace ou inconnue répond 404 et rien n\'est écrit', function () {
    $s = semerChauffe($this);
    $proprio = $this->compte($s['ws'], 'owner');
    $this->actingAs($proprio)->postJson('/api/v1/envoi/chauffe/ip:ip-autre/reculer')->assertNotFound();
    $this->actingAs($proprio)->postJson('/api/v1/envoi/chauffe/ip:inconnue/reculer')->assertNotFound();
    $this->actingAs($proprio)->postJson('/api/v1/envoi/chauffe/n-importe-quoi/reculer')->assertNotFound();
    expect(reculsEcrits($s['ws']))->toBe(0)->and(reculsEcrits($s['autre']))->toBe(0);
});

test('une ressource en P1 : reculer rend 409 et rien n\'est écrit', function () {
    $s = semerChauffe($this);
    $this->actingAs($this->compte($s['ws'], 'owner'))->postJson('/api/v1/envoi/chauffe/ip:ip-neuve/reculer')->assertStatus(409);
    expect(reculsEcrits($s['ws']))->toBe(0);
});

test('aucun geste ne fait monter un palier : une seule action, reculer, et le palier ne monte jamais', function () {
    $s = semerChauffe($this);
    $chauffe = array_filter($this->routesEnvoi(), fn ($r) => str_starts_with($r[1], '/api/v1/envoi/chauffe'));
    sort($chauffe);
    // ENV-ECRAN-N : deux gestes, tous deux prudents (reculer, mettre en pause) ; aucune route ne monte, n'avance, ni ne lève.
    expect(array_values($chauffe))->toBe([['GET', '/api/v1/envoi/chauffe'], ['POST', '/api/v1/envoi/chauffe/exemple/pause'], ['POST', '/api/v1/envoi/chauffe/exemple/reculer']]);
    foreach ($chauffe as [, $uri]) {
        expect($uri)->not->toMatch('/monter|avancer|lever|reprendre|reprise/');
    }
    $proprio = $this->compte($s['ws'], 'owner');
    $avant = array_column($this->actingAs($proprio)->getJson('/api/v1/envoi/chauffe')->json('ressources'), 'palier', 'id');
    $this->actingAs($proprio)->postJson('/api/v1/envoi/chauffe/domaine:chauffe-a.exemple.test/reculer')->assertOk();
    $apres = array_column($this->actingAs($proprio)->getJson('/api/v1/envoi/chauffe')->json('ressources'), 'palier', 'id');
    foreach ($avant as $id => $p) {
        expect(rangPalier($apres[$id]))->toBeLessThanOrEqual(rangPalier($p));
    }
    expect(rangPalier($apres['domaine:chauffe-a.exemple.test']))->toBe(2);
});

test('les retours (pseudo-boîte) ne sont jamais une ressource : le terme du domaine reste celui de la boîte en P3', function () {
    $s = semerChauffe($this);
    app(DepotChauffe::class)->compterRetour($s['ws']->id, 'evt-1', 'reponses', JourEnvoi::de(new DateTimeImmutable('now')), 'autre');
    $j = $this->actingAs($this->compte($s['ws'], 'admin'))->getJson('/api/v1/envoi/chauffe')->assertOk()->json();
    $ids = array_column($j['ressources'], 'id');
    expect($ids)->not->toContain('domaine:' . DepotChauffe::BOITE_RETOURS)
        ->and(json_encode($j))->not->toContain('(retours)')
        ->and($j['termes']['courbe_domaine'])->toBe(50);
});

test('deux boîtes du même domaine forment une seule ressource nommée par le domaine, et un recul vaut pour le domaine', function () {
    $s = semerChauffe($this);
    $deuxieme = (string) Str::uuid();
    WorkspaceContext::run($s['ws']->id, fn () => DB::table('envoi_boites')->insert([
        'id' => $deuxieme, 'workspace_id' => $s['ws']->id, 'adresse' => 'B@Chauffe-A.exemple.test', 'hote' => 'smtp.exemple.invalid', 'port' => 587,
        'identifiants_chiffres' => 'x',
    ]));
    chaufferRoute($s['ws'], 'domaine', $deuxieme, 12);
    $proprio = $this->compte($s['ws'], 'owner');
    $liste = fn () => $this->actingAs($proprio)->getJson('/api/v1/envoi/chauffe')->assertOk()->json('ressources');
    $domaines = array_values(array_filter($liste(), fn ($r) => $r['type'] === 'domaine'));
    expect($domaines)->toHaveCount(1)->and($domaines[0]['id'])->toBe('domaine:chauffe-a.exemple.test')
        ->and($domaines[0]['jours_effectifs'])->toBe(12)
        ->and(json_encode($liste()))->not->toContain($s['boite'])->not->toContain($deuxieme);
    $this->actingAs($proprio)->postJson('/api/v1/envoi/chauffe/domaine:chauffe-a.exemple.test/reculer')->assertOk();
    $apres = array_values(array_filter($liste(), fn ($r) => $r['type'] === 'domaine'));
    expect($apres)->toHaveCount(1)->and(rangPalier($apres[0]['palier']))->toBeLessThan(3)
        ->and(WorkspaceContext::run($s['ws']->id, fn () => DB::table('envoi_chauffe_reculs')->where('ressource', 'chauffe-a.exemple.test')->count()))->toBe(1);
    $this->actingAs($proprio)->postJson('/api/v1/envoi/chauffe/domaine:' . $s['boite'] . '/reculer')->assertNotFound();
});

test('ENV-ECRAN-N : la lecture porte plaintes, rebonds durs et état de pause du domaine ; une IP n\'a ni plaintes ni pause propre', function () {
    $s = semerChauffe($this);
    $d = 'chauffe-a.exemple.test';
    $jour = JourEnvoi::de(new DateTimeImmutable('now'));
    WorkspaceContext::run($s['ws']->id, function () use ($s, $d, $jour) {
        foreach (['plaintes', 'plaintes', 'rebonds_durs'] as $i => $col) {
            DB::table('envoi_journal_commandes')->insert(['workspace_id' => $s['ws']->id, 'commande' => 'retour_applique', 'auteur' => 'test',
                'details' => json_encode(['colonne' => $col, 'domaine' => $d, 'id' => "e{$i}"]), 'jour' => $jour->format('Y-m-d')]);
        }
    });
    $j = $this->actingAs($this->compte($s['ws'], 'owner'))->getJson('/api/v1/envoi/chauffe')->assertOk()->json();
    expect(ContratOpenApiEnvoi::ecartsReponse('infrastructure.yaml', '/envoi/chauffe', 'get', 200, $j))->toBe([]);
    $parId = array_column($j['ressources'], null, 'id');
    expect($parId["domaine:{$d}"]['plaintes_7j'])->toBe(2)->and($parId["domaine:{$d}"]['rebonds_durs_7j'])->toBe(1)
        ->and($parId["domaine:{$d}"]['en_pause'])->toBeFalse()->and($parId["domaine:{$d}"]['peut_pauser'])->toBeTrue()
        ->and($parId['ip:ip-a']['plaintes_7j'])->toBeNull()->and($parId['ip:ip-a']['en_pause'])->toBeFalse()->and($parId['ip:ip-a']['peut_pauser'])->toBeFalse();
});

test('ENV-ECRAN-N : pauser met le domaine seul en pause (journal), idempotent, sans toucher aux autres ressources', function () {
    Http::preventStrayRequests();
    $s = semerChauffe($this);
    $d = 'chauffe-a.exemple.test';
    $proprio = $this->compte($s['ws'], 'owner');
    $r = $this->actingAs($proprio)->postJson("/api/v1/envoi/chauffe/domaine:{$d}/pause")->assertOk();
    expect(ContratOpenApiEnvoi::ecartsReponse('infrastructure.yaml', '/envoi/chauffe/{id}/pause', 'post', 200, $r->json()))->toBe([]);
    expect($r->json('en_pause'))->toBeTrue()->and($r->json('peut_pauser'))->toBeFalse()->and($r->json('motif_pause'))->not->toBeNull();
    $this->actingAs($proprio)->postJson("/api/v1/envoi/chauffe/domaine:{$d}/pause")->assertOk();
    $lignes = WorkspaceContext::run($s['ws']->id, fn () => DB::table('envoi_journal_commandes')->where('workspace_id', $s['ws']->id)->where('commande', 'pause_domaine')->count());
    expect($lignes)->toBe(1)->and($this->resolutions)->toBe(0);
    $apres = array_column($this->actingAs($proprio)->getJson('/api/v1/envoi/chauffe')->json('ressources'), null, 'id');
    expect($apres['ip:ip-a']['en_pause'])->toBeFalse()->and($apres["domaine:{$d}"]['en_pause'])->toBeTrue();
});

test('ENV-ECRAN-N : pauser est réservé au propriétaire (403), refuse une IP (422) et ignore l\'espace voisin (404)', function () {
    $s = semerChauffe($this);
    $d = 'chauffe-a.exemple.test';
    foreach (['admin', 'operator', 'viewer'] as $role) {
        $this->actingAs($this->compte($s['ws'], $role))->postJson("/api/v1/envoi/chauffe/domaine:{$d}/pause")->assertForbidden();
    }
    $proprio = $this->compte($s['ws'], 'owner');
    $this->actingAs($proprio)->postJson('/api/v1/envoi/chauffe/ip:ip-a/pause')->assertStatus(422);
    $this->actingAs($proprio)->postJson('/api/v1/envoi/chauffe/ip:ip-autre/pause')->assertNotFound();
    $this->actingAs($proprio)->postJson('/api/v1/envoi/chauffe/domaine:inconnu.exemple.test/pause')->assertNotFound();
    $n = WorkspaceContext::run($s['ws']->id, fn () => DB::table('envoi_journal_commandes')->where('workspace_id', $s['ws']->id)->where('commande', 'pause_domaine')->count());
    expect($n)->toBe(0);
});
