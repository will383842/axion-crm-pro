<?php

namespace Tests\Feature\Envoi\Routes;

use App\Envoi\Imap\DepotAccesImap;
use App\Support\WorkspaceContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use PHPUnit\Framework\ExpectationFailedException;
use Tests\Support\ContratOpenApiEnvoi;

/** PR-11 (C6) — PUT /envoi/boites/{id}/acces-imap : secret de relève saisi depuis la console. Données fictives, aucun réseau. */
uses(BaseRoutesEnvoi::class)->group('envoi');

/** ASCII seul : un caractère accentué serait écrit \u00e9 par json_encode et rendrait les assertions « absent » aveugles. */
const AI_SECRET = 'secret-de-test-invente-pr11';

/** @return array{0: object, 1: string} espace et boîte */
function aiBoite(object $t, ?object $ws = null): array
{
    $ws ??= \Closure::bind(fn () => $this->espace(true), $t, BaseRoutesEnvoi::class)();
    $id = (string) Str::uuid();
    WorkspaceContext::run($ws->id, function () use ($ws, $id) {
        DB::table('envoi_domaines')->insert(['workspace_id' => $ws->id, 'nom' => "ai-$id.exemple.test", 'achete_le' => '2026-10-01']);
        DB::table('envoi_boites')->insert(['id' => $id, 'workspace_id' => $ws->id, 'adresse' => "a@ai-$id.exemple.test", 'hote' => 'smtp.example.test', 'port' => 587, 'identifiants_chiffres' => 'x']);
    });

    return [$ws, $id];
}

/** @return array<string, mixed> */
function aiCorps(array $plus = []): array
{
    return array_merge(['hote' => 'imap.gmail.com', 'port' => 993, 'identifiant' => 'releve@boites.example.test', 'secret' => AI_SECRET], $plus);
}

function aiNbLignes(string $ws): int
{
    return DB::table('envoi_boites_acces_imap')->where('workspace_id', $ws)->count();
}

test('sans session ⇒ 401 ; viewer et admin ⇒ 403 ; rien n\'est écrit', function () {
    [$ws, $id] = aiBoite($this);
    $this->putJson("/api/v1/envoi/boites/$id/acces-imap", aiCorps())->assertUnauthorized();
    foreach (['viewer', 'admin'] as $role) {
        $this->actingAs($this->compte($ws, $role), 'sanctum');
        $this->putJson("/api/v1/envoi/boites/$id/acces-imap", aiCorps())->assertForbidden();
    }
    expect(aiNbLignes($ws->id))->toBe(0);
});

test('propriétaire : 200 au contrat, accès posé et chiffré, le secret n\'est dans aucune réponse ni journal', function () {
    Log::spy();
    [$ws, $id] = aiBoite($this);
    $this->actingAs($this->compte($ws, 'owner'), 'sanctum');
    $r = $this->putJson("/api/v1/envoi/boites/$id/acces-imap", aiCorps())->assertOk();
    expect(ContratOpenApiEnvoi::ecartsReponse('infrastructure.yaml', '/envoi/boites/{id}/acces-imap', 'put', 200, $r->json()))->toBe([])
        ->and($r->getContent())->not->toContain(AI_SECRET)
        ->and(app(DepotAccesImap::class)->decrire($ws->id, $id))->toBe(['hote' => 'imap.gmail.com', 'port' => 993, 'dossier' => 'INBOX'])
        ->and(app(DepotAccesImap::class)->parametres($ws->id, $id)['password'])->toBe(AI_SECRET);
    $stocke = json_encode(DB::table('envoi_boites_acces_imap')->get());
    $audit = DB::table('audit_logs')->get()->map(fn ($x) => json_encode($x, JSON_UNESCAPED_SLASHES))->implode("\n");
    expect($stocke)->not->toContain(AI_SECRET)->and($audit)->not->toContain(AI_SECRET)->toContain("envoi/boites/$id/acces-imap");
    Log::shouldNotHaveReceived('error', fn ($m, $c = []) => str_contains($m . json_encode($c), AI_SECRET));
    // Aucune lecture du secret par l'API : ni GET sur la route, ni champ dans la fiche de la boîte.
    $this->getJson("/api/v1/envoi/boites/$id/acces-imap")->assertStatus(405);
    expect($this->getJson("/api/v1/envoi/boites/$id")->getContent())->not->toContain(AI_SECRET)->not->toContain('identifiant_chiffre');
    expect($this->resolutions)->toBe(0);
});

test('témoin : si le secret figurait dans une réponse JSON, les assertions le verraient', function () {
    expect(AI_SECRET)->toMatch('/^[\x20-\x7e]+$/');
    $fuite = response()->json(['echo' => AI_SECRET])->getContent();
    expect($fuite)->toContain(AI_SECRET)
        ->and(json_encode(['echo' => AI_SECRET], JSON_UNESCAPED_SLASHES))->toContain(AI_SECRET);
    expect(fn () => expect($fuite)->not->toContain(AI_SECRET))->toThrow(ExpectationFailedException::class);
});

test('une erreur de validation ne renvoie jamais le secret', function () {
    [$ws, $id] = aiBoite($this);
    $this->actingAs($this->compte($ws, 'owner'), 'sanctum');
    $r = $this->putJson("/api/v1/envoi/boites/$id/acces-imap", aiCorps(['hote' => 'imap.autre.example.test']))->assertStatus(422);
    expect($r->getContent())->not->toContain(AI_SECRET);
});

test('validation : hôte hors liste, port, identifiant, secret vide ou trop long ⇒ 422, rien d\'écrit', function (array $plus) {
    [$ws, $id] = aiBoite($this);
    $this->actingAs($this->compte($ws, 'owner'), 'sanctum');
    $this->putJson("/api/v1/envoi/boites/$id/acces-imap", aiCorps($plus))->assertStatus(422);
    expect(aiNbLignes($ws->id))->toBe(0);
})->with([
    'hôte hors liste' => [['hote' => 'imap.autre.example.test']],
    'hôte absent' => [['hote' => null]],
    'port 143' => [['port' => 143]],
    'port texte' => [['port' => 'abc']],
    'identifiant sans arobase' => [['identifiant' => 'releve']],
    'secret vide' => [['secret' => '']],
    'secret trop long' => [['secret' => str_repeat('a', 513)]],
]);

test('boîte d\'un autre espace ou inconnue ⇒ 404, rien d\'écrit ; identifiant non UUID ⇒ 404', function () {
    [$ws] = aiBoite($this);
    [$autre, $idAutre] = aiBoite($this);
    $this->actingAs($this->compte($ws, 'owner'), 'sanctum');
    $this->putJson("/api/v1/envoi/boites/$idAutre/acces-imap", aiCorps())->assertNotFound();
    $this->putJson('/api/v1/envoi/boites/' . Str::uuid() . '/acces-imap', aiCorps())->assertNotFound();
    $this->putJson('/api/v1/envoi/boites/pas-un-uuid/acces-imap', aiCorps())->assertNotFound();
    expect(aiNbLignes($ws->id))->toBe(0)->and(aiNbLignes($autre->id))->toBe(0);
});

test('la route porte permission:workspaces.manage et un throttle', function () {
    $route = app('router')->getRoutes()->match(Request::create('/api/v1/envoi/boites/' . Str::uuid() . '/acces-imap', 'PUT'));
    expect($route->gatherMiddleware())->toContain('permission:workspaces.manage')->toContain('throttle:envoi-infra-ecriture');
});

test('chaque nouvel hôte est accepté ; variantes refusées en 422 sans écriture ; Microsoft refusé en clair', function () {
    [$ws, $id] = aiBoite($this);
    $this->actingAs($this->compte($ws, 'owner'), 'sanctum');
    $nouveaux = ['imap.mail.ovh.net', 'ssl0.ovh.net', 'imap.zoho.com', 'imappro.zoho.com', 'imap.zoho.eu', 'imappro.zoho.eu', 'mail.infomaniak.com'];
    foreach ($nouveaux as $hote) {
        $this->putJson("/api/v1/envoi/boites/$id/acces-imap", aiCorps(['hote' => $hote]))->assertOk();
    }
    // Les espaces de bord sont retirés par Laravel (TrimStrings) avant la validation : seul un espace intérieur arrive ici.
    foreach (['IMAP.zoho.eu', 'imap.zoho .eu', 'imap.zoho.eu.', 'a.ssl0.ovh.net', 'imap.zoho.eu.example.test', 'fauximap.zoho.eu'] as $hote) {
        $this->putJson("/api/v1/envoi/boites/$id/acces-imap", aiCorps(['hote' => $hote]))->assertUnprocessable()->assertJsonValidationErrors('hote');
    }
    $this->putJson("/api/v1/envoi/boites/$id/acces-imap", aiCorps(['hote' => 'outlook.office365.com']))->assertUnprocessable()
        ->assertJsonPath('errors.hote', ['Microsoft n\'accepte plus la connexion par mot de passe : choisissez un autre hébergeur.']);
    expect(aiNbLignes($ws->id))->toBe(count($nouveaux));
});
