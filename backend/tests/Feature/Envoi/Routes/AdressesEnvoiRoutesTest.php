<?php

namespace Tests\Feature\Envoi\Routes;

use App\Envoi\Boites\AdressesEnvoi;
use App\Envoi\Chauffe\DepotChauffe;
use App\Envoi\JourEnvoi;
use App\Support\WorkspaceContext;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\ContratOpenApiEnvoi;

uses(BaseRoutesEnvoi::class)->group('envoi');

/*
 * ENV-ECRAN-BOITES — `GET /envoi/boites/adresses` : une ligne par boîte (domaine, palier, envoyés/quota du jour, plaintes, rebonds durs,
 * état active / en_pause / bloquee / marquee_spam + motif). Lecture seule, aucun serveur d'envoi, cloisonné par espace.
 */

function aeBoite(string $ws, string $adresse, string $etat = 'active', ?string $motif = null): string
{
    $id = (string) Str::uuid();
    WorkspaceContext::run($ws, fn () => DB::table('envoi_boites')->insert([
        'id' => $id, 'workspace_id' => $ws, 'adresse' => $adresse, 'hote' => 'smtp.exemple.invalid', 'port' => 587,
        'identifiants_chiffres' => 'x', 'etat' => $etat, 'pause_motif' => $motif,
    ]));

    return $id;
}

function aeRetour(string $ws, string $colonne, string $domaine, string $cle): void
{
    $jour = JourEnvoi::de(new DateTimeImmutable('now'))->format('Y-m-d');
    WorkspaceContext::run($ws, fn () => DB::table('envoi_journal_commandes')->insert([
        'workspace_id' => $ws, 'commande' => 'retour_applique', 'auteur' => 'test', 'jour' => $jour,
        'details' => json_encode(['colonne' => $colonne, 'domaine' => $domaine]), 'cle_idempotence' => $cle,
    ]));
}

test('chaque boîte a sa ligne : domaine, palier, envoyés sur le quota de la boîte, plaintes, rebonds durs, état active', function () {
    Http::preventStrayRequests();
    $ws = $this->espace(true);
    aeBoite($ws->id, 'a@ae-un.exemple.test');
    aeBoite($ws->id, 'b@ae-un.exemple.test');
    aeRetour($ws->id, 'plaintes', 'ae-un.exemple.test', 'ae-1');
    aeRetour($ws->id, 'rebonds_durs', 'ae-un.exemple.test', 'ae-2');
    $r = $this->actingAs($this->compte($ws, 'admin'))->getJson('/api/v1/envoi/boites/adresses')->assertOk();
    expect(ContratOpenApiEnvoi::ecartsReponse('infrastructure.yaml', '/envoi/boites/adresses', 'get', 200, $r->json()))->toBe([]);
    $lignes = $r->json('data');
    expect($lignes)->toHaveCount(2)->and($this->resolutions)->toBe(0);
    foreach ($lignes as $l) {
        expect($l['domaine'])->toBe('ae-un.exemple.test')->and($l['limite_envoi'])->toBe(10)->and($l['palier'])->toBe('P1')
            ->and($l['plaintes_7j'])->toBe(1)->and($l['rebonds_durs_7j'])->toBe(1)->and($l['etat'])->toBe('active')->and($l['motif'])->toBeNull()
            ->and($l['peut_pauser'])->toBeTrue()->and($l['peut_reculer'])->toBeFalse();
    }
});

test('trois refus 5.7.x sur 24 h : les boîtes du domaine sont « bloquee » avec le motif', function () {
    $ws = $this->espace(true);
    aeBoite($ws->id, 'a@ae-bloque.exemple.test');
    aeBoite($ws->id, 'a@ae-sain.exemple.test');
    foreach ([1, 2, 3] as $i) {
        aeRetour($ws->id, 'refus_5_7x', 'ae-bloque.exemple.test', "ae-r{$i}");
    }
    $l = array_column($this->actingAs($this->compte($ws, 'admin'))->getJson('/api/v1/envoi/boites/adresses')->json('data'), null, 'adresse');
    expect($l['a@ae-bloque.exemple.test']['etat'])->toBe('bloquee')->and($l['a@ae-bloque.exemple.test']['motif'])->toContain('5.7.x')
        ->and($l['a@ae-sain.exemple.test']['etat'])->toBe('active');
});

test('deux refus 5.7.x seulement : pas bloquée (borne basse)', function () {
    $ws = $this->espace(true);
    aeBoite($ws->id, 'a@ae-deux.exemple.test');
    aeRetour($ws->id, 'refus_5_7x', 'ae-deux.exemple.test', 'ae-d1');
    aeRetour($ws->id, 'refus_5_7x', 'ae-deux.exemple.test', 'ae-d2');
    expect($this->actingAs($this->compte($ws, 'admin'))->getJson('/api/v1/envoi/boites/adresses')->json('data.0.etat'))->toBe('active');
});

test('une pause « indésirable chez un témoin » rend la boîte « marquee_spam », et prime sur « bloquee »', function () {
    $ws = $this->espace(true);
    aeBoite($ws->id, 'a@ae-spam.exemple.test');
    foreach ([1, 2, 3] as $i) {
        aeRetour($ws->id, 'refus_5_7x', 'ae-spam.exemple.test', "ae-s{$i}");
    }
    app(DepotChauffe::class)->ouvrirPause($ws->id, 'indesirable_chez_un_temoin', 'gmail', new DateTimeImmutable('now'));
    $l = $this->actingAs($this->compte($ws, 'admin'))->getJson('/api/v1/envoi/boites/adresses')->json('data.0');
    expect($l['etat'])->toBe('marquee_spam')->and($l['motif'])->toContain('indésirable');
});

test('une boîte suspendue est « en_pause » avec son motif, et ne peut plus être mise en pause', function () {
    $ws = $this->espace(true);
    aeBoite($ws->id, 'a@ae-pause.exemple.test', 'en_pause', 'suspension_manuelle');
    $l = $this->actingAs($this->compte($ws, 'admin'))->getJson('/api/v1/envoi/boites/adresses')->json('data.0');
    expect($l['etat'])->toBe('en_pause')->and($l['motif'])->not->toBeNull()->and($l['peut_pauser'])->toBeFalse();
});

test('un espace ne voit jamais les boîtes de l\'autre', function () {
    $ws = $this->espace(true);
    $autre = $this->espace(true);
    aeBoite($ws->id, 'a@ae-mien.exemple.test');
    aeBoite($autre->id, 'a@ae-autre.exemple.test');
    aeRetour($autre->id, 'plaintes', 'ae-mien.exemple.test', 'ae-x');
    $r = $this->actingAs($this->compte($ws, 'admin'))->getJson('/api/v1/envoi/boites/adresses')->assertOk();
    expect(json_encode($r->json()))->not->toContain('ae-autre')->and($r->json('data.0.plaintes_7j'))->toBe(0);
});

test('lecture réservée (users.manage) : un lecteur reçoit 403 ; aucune route « monter » sur les boîtes', function () {
    $ws = $this->espace(true);
    $this->actingAs($this->compte($ws, 'viewer'))->getJson('/api/v1/envoi/boites/adresses')->assertForbidden();
    foreach ($this->routesEnvoi() as [$methode, $uri]) {
        if (str_starts_with($uri, '/api/v1/envoi/boites')) {
            expect($uri)->not->toMatch('/monter|avancer|reprendre|reprise/');
        }
    }
});

function aeChauffe(string $ws, string $domaine, int $jours): void
{
    $depot = app(DepotChauffe::class);
    $aujourdhui = JourEnvoi::de(new DateTimeImmutable('now'));
    for ($i = 1; $i <= $jours; $i++) {
        $depot->incrementer($ws, $domaine, $aujourdhui->modify("-{$i} days"), 'autre', 'envoyes', 20, 'domaine');
    }
}

test('« Reculer » n\'est proposé qu\'au propriétaire : un administrateur voit peut_reculer=false (la route exige workspaces.manage)', function () {
    $ws = $this->espace(true);
    aeBoite($ws->id, 'a@ae-droit.exemple.test');
    aeChauffe($ws->id, 'ae-droit.exemple.test', 12); // palier > P1 : un recul serait possible pour le propriétaire

    $admin = $this->actingAs($this->compte($ws, 'admin'))->getJson('/api/v1/envoi/boites/adresses')->assertOk()->json('data.0');
    expect($admin['palier'])->not->toBe('P1')->and($admin['peut_reculer'])->toBeFalse();

    $proprio = $this->actingAs($this->compte($ws, 'owner'))->getJson('/api/v1/envoi/boites/adresses')->assertOk()->json('data.0');
    expect($proprio['peut_reculer'])->toBeTrue();

    // cohérence avec la route : ce que l'écran propose, la route l'accepte ; ce qu'il cache, elle le refuse
    $this->actingAs($this->compte($ws, 'admin'))->postJson('/api/v1/envoi/chauffe/domaine:ae-droit.exemple.test/reculer')->assertForbidden();
});

test('« envoyés aujourd\'hui » suit le jour reçu (le même que le reste de la réponse), pas now()', function () {
    $ws = $this->espace(true);
    $boite = aeBoite($ws->id, 'a@ae-jour.exemple.test');
    WorkspaceContext::run($ws->id, fn () => DB::table('envoi_injections_smtp')->insert([
        'workspace_id' => $ws->id, 'boite_id' => $boite, 'cle_idempotence' => 'ae-jour-1', 'etat' => 'accepte', 'cree_le' => now(),
    ]));
    $service = app(AdressesEnvoi::class);
    $aujourdhui = JourEnvoi::de(new DateTimeImmutable('now'));

    expect($service->lister($ws->id, $aujourdhui)[0]['envoyes_aujourdhui'])->toBe(1)
        ->and($service->lister($ws->id, $aujourdhui->modify('+1 day'))[0]['envoyes_aujourdhui'])->toBe(0)
        ->and($service->lister($ws->id, $aujourdhui->modify('-1 day'))[0]['envoyes_aujourdhui'])->toBe(0);
});
