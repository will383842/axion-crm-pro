<?php

/**
 * V2-31b — lien « Voir dans le CRM Pro » : de l'uuid du site à l'identifiant de la fiche apporteur, rien d'autre. Références inventées.
 */

use App\Support\WorkspaceContext;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\Support\OriginesJeu;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const RLI_UUID = '00000000-0000-4000-8000-0000000000a1';
const RLI_INCONNU = '00000000-0000-4000-8000-0000000000ff';
const RLI_ROUTE = '/api/v1/crm/reseau/lien/';

function rliConnecter(?string $role): void
{
    $u = OriginesJeu::utilisateur(test()->axion->id, $role ?? 'viewer', 'rli.' . ($role ?? 'aucun') . '@example.invalid');
    if ($role === null) {
        $u->syncRoles([]);
    }
    OriginesJeu::rattacher($u, test()->espace, $role);
    test()->actingAs($u->fresh());
}

function rliApporteur(string $espace, string $reference): string
{
    return (string) DB::table('reseau_apporteurs')->insertGetId(['workspace_id' => $espace, 'reference_externe' => $reference, 'type' => 'societe', 'statut' => 'actif'], 'id');
}

beforeEach(function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    config(['crm.console_v2' => true]);
    $this->axion = OriginesJeu::espace('axion-ia');
    $this->espace = (string) DB::table('workspaces')->where('slug', 'reseau-apporteurs')->value('id');
    $this->id = rliApporteur($this->espace, 'site:apporteur:' . RLI_UUID);
});

test('V2-31b chaque rôle qui lit la fiche suit le lien, et ne reçoit que l’identifiant', function (string $role) {
    rliConnecter($role);
    $this->getJson('/api/v1/crm/reseau-apporteurs/' . $this->id)->assertOk();
    $this->getJson(RLI_ROUTE . RLI_UUID)->assertOk()->assertExactJson(['data' => ['id' => $this->id]]);
})->with(['owner', 'admin', 'operator', 'viewer']);

test('V2-31b sans droit, connu ou inconnu : le même 404 que pour un inconnu', function () {
    rliConnecter('viewer');
    $attendu = $this->getJson(RLI_ROUTE . RLI_INCONNU)->assertStatus(404)->getContent();
    expect($attendu)->toBe('{"erreur":"introuvable"}');

    rliConnecter(null);
    $this->getJson('/api/v1/crm/reseau-apporteurs/' . $this->id)->assertStatus(403);
    foreach ([RLI_UUID, RLI_INCONNU, 'pas-un-uuid'] as $uuid) {
        expect($this->getJson(RLI_ROUTE . $uuid)->assertStatus(404)->getContent())->toBe($attendu);
    }
});

test('V2-31b mal formé : 404 identique, sans lecture de la table', function (string $brut) {
    rliConnecter('owner');
    DB::enableQueryLog();
    expect($this->getJson(RLI_ROUTE . rawurlencode($brut))->assertStatus(404)->getContent())->toBe('{"erreur":"introuvable"}');
    expect(collect(DB::getQueryLog())->pluck('query')->filter(fn (string $q): bool => str_contains($q, 'reseau_apporteurs'))->all())->toBe([]);
})->with([
    'texte' => ['pas-un-uuid'],
    'majuscules' => [strtoupper(RLI_UUID)],
    'sans tirets' => [str_replace('-', '', RLI_UUID)],
    'saut de ligne' => [RLI_UUID . "\n"],
    'référence entière' => ['site:apporteur:' . RLI_UUID],
    'joker' => ['00000000-0000-4000-8000-0000000000%'],
]);

test('V2-31b recherche exacte : ni préfixe voisin ni suffixe', function () {
    rliConnecter('owner');
    foreach (['site:partenaire:' . RLI_INCONNU, RLI_INCONNU, 'site:apporteur:' . RLI_INCONNU . '-bis'] as $reference) {
        rliApporteur($this->espace, $reference);
    }
    $this->getJson(RLI_ROUTE . RLI_INCONNU)->assertStatus(404)->assertExactJson(['erreur' => 'introuvable']);
});

test('V2-31b référence reçue en majuscules par la synchro : trouvée ; la référence exacte passe d’abord', function () {
    rliConnecter('owner');
    $uuid = '00000000-0000-4000-8000-0000000000ab';
    $majuscules = rliApporteur($this->espace, 'site:apporteur:' . strtoupper($uuid));
    $this->getJson(RLI_ROUTE . $uuid)->assertOk()->assertExactJson(['data' => ['id' => $majuscules]]);
    $exacte = rliApporteur($this->espace, 'site:apporteur:' . $uuid);
    $this->getJson(RLI_ROUTE . $uuid)->assertOk()->assertExactJson(['data' => ['id' => $exacte]]);
});

test('V2-31b fiche d’un autre espace : 404 identique, même si c’est l’espace courant', function () {
    rliApporteur($this->axion->id, 'site:apporteur:' . RLI_INCONNU);
    rliConnecter('owner');
    expect($this->getJson(RLI_ROUTE . RLI_INCONNU)->assertStatus(404)->getContent())->toBe('{"erreur":"introuvable"}');
});

test('V2-31b sous le rôle applicatif (RLS) : trouvé dans l’espace du réseau, invisible depuis un autre', function () {
    rliConnecter('viewer');
    DB::statement('SET LOCAL ROLE "' . str_replace('"', '""', (string) config('database.connections.pgsql_app.username')) . '"');
    $this->getJson(RLI_ROUTE . RLI_UUID)->assertOk()->assertJsonPath('data.id', $this->id);
    expect(WorkspaceContext::run($this->axion->id, fn (): int => DB::table('reseau_apporteurs')->count()))->toBe(0);
    DB::statement('RESET ROLE');
});

test('V2-31b espace du réseau absent, ou console fermée : 404', function () {
    rliConnecter('owner');
    DB::table('workspaces')->where('id', $this->espace)->update(['deleted_at' => now()]);
    expect($this->getJson(RLI_ROUTE . RLI_UUID)->assertStatus(404)->getContent())->toBe('{"erreur":"introuvable"}');
    config(['crm.console_v2' => false]);
    $this->getJson(RLI_ROUTE . RLI_UUID)->assertStatus(404);
});

test('V2-31b sans connexion : 401, que l’uuid soit connu ou non', function () {
    $connu = $this->getJson(RLI_ROUTE . RLI_UUID)->assertStatus(401)->getContent();
    expect($this->getJson(RLI_ROUTE . RLI_INCONNU)->assertStatus(401)->getContent())->toBe($connu);
});

test('V2-31b lecture seule : rien n’est écrit, ni en base ni au journal, et aucune écriture n’est routée', function () {
    rliConnecter('owner');
    $avant = [DB::table('reseau_apporteurs')->get()->toJson(), DB::table('audit_logs')->count()];
    Log::spy();
    $this->getJson(RLI_ROUTE . RLI_UUID)->assertOk();
    $this->getJson(RLI_ROUTE . RLI_INCONNU)->assertStatus(404);
    foreach (['debug', 'info', 'notice', 'warning', 'error'] as $niveau) {
        Log::shouldNotHaveReceived($niveau);
    }
    expect([DB::table('reseau_apporteurs')->get()->toJson(), DB::table('audit_logs')->count()])->toBe($avant);
    $this->postJson(RLI_ROUTE . RLI_UUID)->assertStatus(405);
});

test('V2-31b débit limité à 60 demandes par minute, comme les routes voisines', function () {
    rliConnecter('viewer');
    foreach (range(1, 60) as $_) {
        $this->getJson(RLI_ROUTE . RLI_INCONNU)->assertStatus(404);
    }
    $this->getJson(RLI_ROUTE . RLI_UUID)->assertStatus(429);
});

test('V2-31b compteur propre : une autre route limitée à 60 ne l’entame pas, et il ne l’entame pas', function () {
    rliConnecter('owner');
    $autre = fn () => $this->postJson('/api/v1/crm/reseau-segments/apercu', []);
    foreach (range(1, 60) as $_) {
        $autre();
    }
    expect($autre()->status())->toBe(429);
    foreach (range(1, 60) as $_) {
        $this->getJson(RLI_ROUTE . RLI_UUID)->assertOk();
    }
    $this->getJson(RLI_ROUTE . RLI_UUID)->assertStatus(429);
});
