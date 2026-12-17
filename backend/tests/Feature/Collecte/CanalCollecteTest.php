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

function ccSite(string $ws, string $statut = 'actif', string $domaine = 'exemple.test'): string
{
    $id = (string) Str::uuid();
    WorkspaceContext::set($ws);
    DB::table('collecte_sites')->insert(['id' => $id, 'workspace_id' => $ws, 'domaine' => $domaine, 'statut' => $statut]);

    return $id;
}

function ccTravail(string $ws, array $plus = []): string
{
    $id = (string) Str::uuid();
    WorkspaceContext::set($ws);
    // UNIQUE (workspace_id, domaine) : le site d'exemple est créé une fois par espace, puis réutilisé.
    $site = $plus['site_id'] ?? DB::table('collecte_sites')->where('workspace_id', $ws)->where('domaine', 'exemple.test')->value('id') ?? ccSite($ws);
    DB::table('collecte_travaux')->insert($plus + ['id' => $id, 'workspace_id' => $ws, 'systeme' => 'sites_entreprises', 'domaine' => 'exemple.test', 'site_id' => $site]);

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

test('tirer : site non actif, ou domaine différent de celui du site : échec site_inactif, jamais servi', function () {
    $ws = ccOuvrir();
    $pause = ccTravail($ws, ['site_id' => ccSite($ws, 'en_pause', 'pause.exemple.test'), 'domaine' => 'pause.exemple.test']);
    $autre = ccTravail($ws, ['site_id' => ccSite($ws, 'actif', 'vrai.exemple.test'), 'domaine' => 'autre.exemple.test']);
    $sans = ccTravail($ws, ['site_id' => null]);
    expect(ccPoster(CC_TIRER, ['executeur' => 'n'])->assertOk()->json('travail'))->toBeNull();
    foreach ([$pause, $autre, $sans] as $id) {
        $l = DB::table('collecte_travaux')->where('id', $id)->first();
        expect($l->statut)->toBe('echec')->and(json_decode($l->resultat, true))->toBe(['site_inactif' => 1]);
    }
});

test('tirer : saute un travail refusé et sert le suivant valable ; la casse du domaine est ignorée', function () {
    $ws = ccOuvrir();
    $mauvais = ccTravail($ws, ['site_id' => ccSite($ws, 'archive', 'a.exemple.test'), 'domaine' => 'a.exemple.test', 'cree_le' => now()->subHour()]);
    $bon = ccTravail($ws, ['site_id' => ccSite($ws, 'actif', 'b.exemple.test'), 'domaine' => 'B.Exemple.Test']);
    expect(ccPoster(CC_TIRER, ['executeur' => 'n'])->assertOk()->json('travail.id'))->toBe($bon);
    expect(DB::table('collecte_travaux')->where('id', $mauvais)->value('statut'))->toBe('echec');
});

test('tirer : domaine du registre d’exclusion refusé (domaine_exclu)', function () {
    $ws = ccOuvrir();
    $id = ccTravail($ws);
    DB::table('envoi_oppositions_registre')->insert(['workspace_id' => $ws, 'portee' => 'domaine', 'empreinte' => str_repeat('a', 64), 'valeur' => 'exemple.test', 'motif' => 'test', 'source' => 'manuel', 'auteur' => 'zz']);
    expect(ccPoster(CC_TIRER, ['executeur' => 'n'])->assertOk()->json('travail'))->toBeNull();
    expect(json_decode(DB::table('collecte_travaux')->where('id', $id)->value('resultat'), true))->toBe(['domaine_exclu' => 1]);
});

test('déclencheur : seules en_attente→tire et tire→termine|echec passent ; identité et états finaux figés', function () {
    $ws = ccOuvrir();
    $maj = function (string $id, array $v) {
        try {
            DB::transaction(fn () => DB::table('collecte_travaux')->where('id', $id)->update($v));

            return true;
        } catch (QueryException) {
            return false;
        }
    };
    foreach ([['statut' => 'echec'], ['statut' => 'termine'], ['domaine' => 'x.exemple.test'], ['systeme' => 'autre']] as $v) {
        expect($maj(ccTravail($ws), $v))->toBeFalse();
    }
    $id = ccTravail($ws);
    expect($maj($id, ['statut' => 'tire', 'executeur' => 'n', 'tire_le' => now()]))->toBeTrue();
    expect($maj($id, ['statut' => 'en_attente']))->toBeFalse();
    expect($maj($id, ['executeur' => 'pirate', 'statut' => 'echec']))->toBeFalse();
    expect($maj($id, ['statut' => 'echec', 'fin_le' => now()]))->toBeTrue();
    expect($maj($id, ['statut' => 'termine']))->toBeFalse();
    expect($maj($id, ['statut' => 'tire']))->toBeFalse();
});

test('reprise : un travail tiré abandonné expire en échec, un tirage récent est conservé', function () {
    $ws = ccOuvrir();
    $vieux = ccTravail($ws);
    $recent = ccTravail($ws);
    // Le déclencheur refuse de modifier tire_le après coup : statut, exécuteur et tire_le sont posés ensemble, un update par travail.
    DB::table('collecte_travaux')->where('id', $vieux)->update(['statut' => 'tire', 'executeur' => 'n', 'tire_le' => now()->subHours(3)]);
    DB::table('collecte_travaux')->where('id', $recent)->update(['statut' => 'tire', 'executeur' => 'n', 'tire_le' => now()->subMinutes(5)]);
    expect(ccPoster(CC_TIRER, ['executeur' => 'n2'])->assertOk()->json('travail'))->toBeNull();
    expect(DB::table('collecte_travaux')->where('id', $vieux)->value('statut'))->toBe('echec');
    expect(json_decode(DB::table('collecte_travaux')->where('id', $vieux)->value('resultat'), true))->toBe(['expire' => 1]);
    expect(DB::table('collecte_travaux')->where('id', $recent)->value('statut'))->toBe('tire');
    ccPoster(CC_RESULTAT, ['travail_id' => $vieux, 'issue' => 'reussi', 'compteurs' => []])->assertStatus(409);
});
