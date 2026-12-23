<?php

use App\Crm\Collecte\OppositionParCanal;
use App\Models\User;
use App\Models\Workspace;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/*
 * V2-09 — fiche prospect apporteur : provenance (compteur « vu sur N sites »), opposition par canal (définitive). Données inventées.
 */
uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    config()->set('crm.provenance_tiers.cle_empreinte_telephone', str_repeat('k', 32));
});

function pfiEspace(): string
{
    return (string) Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'pfi-' . Str::random(8), 'name' => 'Pfi'])->id;
}

function pfiCompte(string $espace, string $role): void
{
    $u = User::create([
        'id' => (string) Str::uuid(), 'email' => 'u-' . Str::random(8) . '@exemple.test', 'name' => 'Compte test',
        'password_hash' => password_hash('MotDePasseDeTest2026!', PASSWORD_BCRYPT, ['cost' => 4]),
        'current_workspace_id' => $espace, 'first_login_completed_at' => now(),
    ]);
    DB::table('user_workspaces')->insert(['user_id' => $u->id, 'workspace_id' => $espace, 'role_slug' => $role]);
    setPermissionsTeamId($espace);
    $u->assignRole($role);
    Sanctum::actingAs($u);
}

function pfiSite(string $espace): string
{
    $site = (string) Str::uuid();
    DB::table('collecte_sites')->insert(['id' => $site, 'workspace_id' => $espace, 'domaine' => 's-' . Str::lower(Str::random(8)) . '.exemple.test']);

    return $site;
}

function pfiProspect(string $espace, ?string $site = null): string
{
    $site ??= pfiSite($espace);
    $id = (string) Str::uuid();
    DB::table('commerciaux_collectes')->insert(['id' => $id, 'workspace_id' => $espace, 'site_id' => $site,
        'url' => 'https://exemple.test/a/' . Str::lower(Str::random(8)), 'moteur' => 'http', 'nom' => 'Agent Test', 'telephone' => '+33612345670']);

    return $id;
}

test('la fiche rend « vu sur N sites » et les canaux opposés', function () {
    $e = pfiEspace();
    pfiCompte($e, 'viewer');
    $p = pfiProspect($e);
    foreach ([pfiSite($e), pfiSite($e)] as $autre) {
        DB::table('commerciaux_collectes_sources')->insert(['id' => (string) Str::uuid(), 'workspace_id' => $e, 'commercial_id' => $p, 'site_id' => $autre, 'url' => 'https://exemple.test/s/' . Str::random(6), 'vu_le' => now()]);
    }
    DB::table('commerciaux_collectes_oppositions_canaux')->insert(['workspace_id' => $e, 'commercial_id' => $p, 'canal' => 'sms', 'source' => 'test']);
    $r = $this->getJson("/api/v1/prospects-apporteurs/{$p}")->assertOk();
    expect($r->json('data.vu_sur_sites'))->toBe(3)->and($r->json('data.oppositions'))->toBe(['sms']);
});

test('opposition : un canal posé, idempotent, journalisé, rien n\'est effacé', function () {
    $e = pfiEspace();
    pfiCompte($e, 'admin');
    $p = pfiProspect($e);
    $this->postJson("/api/v1/prospects-apporteurs/{$p}/opposition", ['canal' => 'appel'])->assertOk()->assertJsonPath('data.oppositions', ['appel']);
    $this->postJson("/api/v1/prospects-apporteurs/{$p}/opposition", ['canal' => 'appel'])->assertOk();
    expect(DB::table('commerciaux_collectes_oppositions_canaux')->where('commercial_id', $p)->count())->toBe(1);
    expect(DB::table('commerciaux_collectes')->where('id', $p)->value('telephone'))->toBe('+33612345670');
});

test('opposition : canal inconnu 422 ; viewer 403 ; autre espace 404 ; pas de route de retrait', function () {
    $e = pfiEspace();
    $autre = pfiEspace();
    $etranger = pfiProspect($autre);
    pfiCompte($e, 'viewer');
    $p = pfiProspect($e);
    $this->postJson("/api/v1/prospects-apporteurs/{$p}/opposition", ['canal' => 'appel'])->assertStatus(403);
    pfiCompte($e, 'admin');
    $this->postJson("/api/v1/prospects-apporteurs/{$p}/opposition", ['canal' => 'courrier'])->assertStatus(422);
    $this->postJson("/api/v1/prospects-apporteurs/{$etranger}/opposition", ['canal' => 'appel'])->assertStatus(404);
    $this->deleteJson("/api/v1/prospects-apporteurs/{$p}/opposition")->assertStatus(405);
});

test('correction du téléphone vers un numéro en opt_out : appel et sms restent fermés sur la fiche', function () {
    $e = pfiEspace();
    pfiCompte($e, 'admin');
    $p = pfiProspect($e);
    DB::table('opt_out')->insert(['phone' => '+33698765432', 'scope' => 'business', 'source' => 'test', 'reason' => 'test']);

    $this->putJson("/api/v1/prospects-apporteurs/{$p}", ['telephone' => '+33698765432'])->assertOk();

    $oppositions = $this->getJson("/api/v1/prospects-apporteurs/{$p}")->assertOk()->json('data.oppositions');
    expect($oppositions)->toContain('appel')->toContain('sms');
    expect(DB::table('commerciaux_collectes')->where('id', $p)->value('telephone'))->toBe('+33698765432'); // rien n'est effacé
});

test('correction du téléphone vers un numéro du registre d’envoi : appel et sms restent fermés', function () {
    config()->set('crm.provenance_tiers.cle_empreinte_telephone', str_repeat('k', 32));
    $e = pfiEspace();
    pfiCompte($e, 'admin');
    $p = pfiProspect($e);
    (new OppositionParCanal)->inscrireTelephone($e, '+33698765433', 'test', 'test');

    $this->putJson("/api/v1/prospects-apporteurs/{$p}", ['telephone' => '+33698765433'])->assertOk();

    $oppositions = $this->getJson("/api/v1/prospects-apporteurs/{$p}")->assertOk()->json('data.oppositions');
    expect($oppositions)->toContain('appel')->toContain('sms');
});

test('opposition appel puis téléphone corrigé : l’ancien ET le nouveau numéro restent fermés, la fiche garde l’opposition', function () {
    $e = pfiEspace();
    pfiCompte($e, 'admin');
    $p = pfiProspect($e); // téléphone d'origine +33612345670
    $this->postJson("/api/v1/prospects-apporteurs/{$p}/opposition", ['canal' => 'appel'])->assertOk();

    $this->putJson("/api/v1/prospects-apporteurs/{$p}", ['telephone' => '+33698765440'])->assertOk();

    $service = new OppositionParCanal;
    expect($service->canauxOpposes($e, null, '+33612345670'))->toContain('appel')->toContain('sms'); // ancien numéro revu par la collecte
    expect($service->canauxOpposes($e, null, '+33698765440'))->toContain('appel');
    expect($this->getJson("/api/v1/prospects-apporteurs/{$p}")->json('data.oppositions'))->toContain('appel');

    // Combinaison : un second numéro libre ne rouvre rien (fermé, jamais ouvert).
    $this->putJson("/api/v1/prospects-apporteurs/{$p}", ['telephone' => '+33698765441', 'nom' => 'Agent Corrigé'])->assertOk();
    expect($this->getJson("/api/v1/prospects-apporteurs/{$p}")->json('data.oppositions'))->toContain('appel');
    expect($service->canauxOpposes($e, null, '+33698765440'))->toContain('appel');
});

test('opposition email : posée, conservée après un changement de téléphone', function () {
    $e = pfiEspace();
    pfiCompte($e, 'admin');
    $p = pfiProspect($e);
    $this->postJson("/api/v1/prospects-apporteurs/{$p}/opposition", ['canal' => 'email'])->assertOk()->assertJsonPath('data.oppositions', ['email']);
    $this->putJson("/api/v1/prospects-apporteurs/{$p}", ['telephone' => '+33698765442'])->assertOk();
    expect($this->getJson("/api/v1/prospects-apporteurs/{$p}")->json('data.oppositions'))->toBe(['email']);
});

test('téléphone vidé : 422 net, rien n’est effacé', function () {
    $e = pfiEspace();
    pfiCompte($e, 'admin');
    $p = pfiProspect($e);
    $this->putJson("/api/v1/prospects-apporteurs/{$p}", ['telephone' => null])->assertStatus(422);
    expect(DB::table('commerciaux_collectes')->where('id', $p)->value('telephone'))->toBe('+33612345670');
});

test('numéro non normalisable : 422, jamais 500, rien n’est écrit', function () {
    $e = pfiEspace();
    pfiCompte($e, 'admin');
    $p = pfiProspect($e);
    $this->putJson("/api/v1/prospects-apporteurs/{$p}", ['nom' => 'Autre', 'telephone' => '+3361234'])->assertStatus(422);
    expect(DB::table('commerciaux_collectes')->where('id', $p)->value('nom'))->toBe('Agent Test');
});

test('clé d’empreinte absente : 503 explicite, rien n’est écrit', function () {
    config()->set('crm.provenance_tiers.cle_empreinte_telephone', '');
    $e = pfiEspace();
    pfiCompte($e, 'admin');
    $p = pfiProspect($e);
    $this->putJson("/api/v1/prospects-apporteurs/{$p}", ['nom' => 'Autre', 'telephone' => '+33698765443'])->assertStatus(503);
    expect(DB::table('commerciaux_collectes')->where('id', $p)->value('nom'))->toBe('Agent Test');
});

test('la fiche montre un canal déjà fermé ailleurs (opt_out global, registre de l’espace) mais pas le registre d’un AUTRE espace', function () {
    $e = pfiEspace();
    $autre = pfiEspace();
    pfiCompte($e, 'admin');
    $p = pfiProspect($e);
    // Registre d'un autre espace : sans effet ici.
    (new OppositionParCanal)->inscrireTelephone($autre, '+33612345670', 'test', 'test');
    expect($this->getJson("/api/v1/prospects-apporteurs/{$p}")->json('data.oppositions'))->toBe([]);
    // Registre de CET espace : fermé.
    (new OppositionParCanal)->inscrireTelephone($e, '+33612345670', 'test', 'test');
    expect($this->getJson("/api/v1/prospects-apporteurs/{$p}")->json('data.oppositions'))->toBe(['appel', 'sms']);
});

test('opt_out global : fermé dans tous les espaces', function () {
    $e = pfiEspace();
    pfiCompte($e, 'viewer');
    $p = pfiProspect($e);
    DB::table('opt_out')->insert(['phone' => '+33612345670', 'scope' => 'business', 'source' => 'test', 'reason' => 'test']);
    expect($this->getJson("/api/v1/prospects-apporteurs/{$p}")->json('data.oppositions'))->toBe(['appel', 'sms']);
});
