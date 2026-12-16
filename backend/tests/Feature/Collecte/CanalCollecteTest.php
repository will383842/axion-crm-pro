<?php

use App\Support\WorkspaceContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
 * V2-17b — canal signé collecte/v1 : l'exécuteur TIRE un travail, renvoie son résultat.
 * Drapeau fermé par défaut (503), signature + horodatage + nonce, rejeu refusé. Aucun passage réel, données fictives.
 */
uses(TestCase::class, RefreshDatabase::class);

const CC_SECRET = 'fictif-collecte-' . 'zz';

function ccOuvrir(): string
{
    config(['crm.collecte.enabled' => true, 'crm.collecte.hmac_secret' => CC_SECRET, 'crm.collecte.workspace_slug' => 'cc-test']);
    $ws = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $ws, 'name' => 'Cc', 'slug' => 'cc-test', 'created_at' => now(), 'updated_at' => now()]);

    return $ws;
}

function ccTravail(string $ws, array $plus = []): string
{
    $id = (string) Str::uuid();
    WorkspaceContext::set($ws);
    DB::table('collecte_travaux')->insert($plus + ['id' => $id, 'workspace_id' => $ws, 'systeme' => 'sites_entreprises', 'domaine' => 'exemple.test']);

    return $id;
}

function ccPoster(string $chemin, array $corps, array $plus = [])
{
    $json = json_encode($corps, JSON_THROW_ON_ERROR);
    $ts = (string) ($plus['ts'] ?? time());
    $nonce = $plus['nonce'] ?? (string) Str::uuid();
    $sig = $plus['sig'] ?? hash_hmac('sha256', "{$ts}.POST {$chemin}.{$nonce}.{$json}", $plus['secret'] ?? CC_SECRET);

    return test()->call('POST', $chemin, [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_COLLECTE_TIMESTAMP' => $ts, 'HTTP_X_COLLECTE_NONCE' => $nonce, 'HTTP_X_COLLECTE_SIGNATURE' => $sig,
    ], $json);
}

const CC_TIRER = '/api/internal/collecte/v1/tirer';
const CC_RESULTAT = '/api/internal/collecte/v1/resultat';

test('drapeau fermé par défaut : 503 et rien n’est écrit', function () {
    expect(config('crm.collecte.enabled'))->toBeFalse();
    ccPoster(CC_TIRER, ['executeur' => 'x'])->assertStatus(503);
});

test('signature fausse, secret vide, horodatage périmé : 401', function () {
    ccOuvrir();
    ccPoster(CC_TIRER, ['executeur' => 'x'], ['secret' => 'autre'])->assertStatus(401);
    ccPoster(CC_TIRER, ['executeur' => 'x'], ['ts' => time() - 4000])->assertStatus(401);
    config(['crm.collecte.hmac_secret' => '']);
    ccPoster(CC_TIRER, ['executeur' => 'x'], ['secret' => ''])->assertStatus(401);
});

test('rejeu d’une requête déjà acceptée : refusé', function () {
    ccOuvrir();
    $p = ['ts' => time(), 'nonce' => (string) Str::uuid()];
    ccPoster(CC_TIRER, ['executeur' => 'x'], $p)->assertOk();
    ccPoster(CC_TIRER, ['executeur' => 'x'], $p)->assertStatus(401);
});

test('tirer : rend un travail en attente puis le marque tiré, sinon null', function () {
    $ws = ccOuvrir();
    $id = ccTravail($ws);
    $r = ccPoster(CC_TIRER, ['executeur' => 'node-1'])->assertOk();
    expect($r->json('travail.id'))->toBe($id)->and($r->json('travail.domaine'))->toBe('exemple.test');
    expect(DB::table('collecte_travaux')->where('id', $id)->value('statut'))->toBe('tire');
    expect(ccPoster(CC_TIRER, ['executeur' => 'node-1'])->assertOk()->json('travail'))->toBeNull();
});

test('résultat : accepté une fois, un second résultat sur le même travail est refusé (409)', function () {
    $ws = ccOuvrir();
    $id = ccTravail($ws);
    ccPoster(CC_TIRER, ['executeur' => 'node-1'])->assertOk();
    $corps = ['travail_id' => $id, 'issue' => 'reussi', 'compteurs' => ['pages' => 3, 'fiches' => 2]];
    ccPoster(CC_RESULTAT, $corps)->assertOk();
    expect(DB::table('collecte_travaux')->where('id', $id)->value('statut'))->toBe('termine');
    ccPoster(CC_RESULTAT, $corps)->assertStatus(409);
});

test('résultat : travail jamais tiré, issue inconnue, compteur non numérique ou adresse e-mail : refusés', function () {
    $ws = ccOuvrir();
    $id = ccTravail($ws);
    ccPoster(CC_RESULTAT, ['travail_id' => $id, 'issue' => 'reussi', 'compteurs' => []])->assertStatus(409);
    ccPoster(CC_TIRER, ['executeur' => 'n'])->assertOk();
    ccPoster(CC_RESULTAT, ['travail_id' => $id, 'issue' => 'bizarre', 'compteurs' => []])->assertStatus(422);
    ccPoster(CC_RESULTAT, ['travail_id' => $id, 'issue' => 'reussi', 'compteurs' => ['a' => 'x@y.test']])->assertStatus(422);
    ccPoster(CC_RESULTAT, ['travail_id' => (string) Str::uuid(), 'issue' => 'echec', 'compteurs' => []])->assertStatus(404);
});

test('un travail d’un autre espace n’est jamais servi', function () {
    ccOuvrir();
    $autre = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $autre, 'name' => 'Autre', 'slug' => 'autre-cc', 'created_at' => now(), 'updated_at' => now()]);
    ccTravail($autre);
    expect(ccPoster(CC_TIRER, ['executeur' => 'n'])->assertOk()->json('travail'))->toBeNull();
});

test('les travaux ne s’effacent jamais (DELETE refusé)', function () {
    $ws = ccOuvrir();
    $id = ccTravail($ws);
    expect(fn () => DB::table('collecte_travaux')->where('id', $id)->delete())->toThrow(QueryException::class);
});

test('tirer et résultat filtrent aussi explicitement sur workspace_id, en plus de la RLS', function () {
    $ws = ccOuvrir();
    $id = ccTravail($ws);
    $sql = [];
    DB::listen(function ($q) use (&$sql) {
        $sql[] = ['sql' => $q->sql, 'bindings' => $q->bindings];
    });
    ccPoster(CC_TIRER, ['executeur' => 'n'])->assertOk();
    ccPoster(CC_RESULTAT, ['travail_id' => $id, 'issue' => 'reussi', 'compteurs' => ['pages' => 1]])->assertOk();
    $cibles = array_filter($sql, fn ($q) => str_contains($q['sql'], 'collecte_travaux') && preg_match('/^\s*(select|update)/i', $q['sql']) === 1);
    expect($cibles)->not->toBeEmpty();
    foreach ($cibles as $q) {
        expect($q['sql'])->toContain('workspace_id')->and($q['bindings'])->toContain($ws);
    }
});
