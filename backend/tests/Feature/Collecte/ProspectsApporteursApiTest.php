<?php

use App\Models\User;
use App\Models\Workspace;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/*
 * V2-07 — API des prospects apporteurs d'affaires. Données inventées (exemple.test, numéros fictifs).
 */
uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    config()->set('crm.provenance_tiers.cle_empreinte_telephone', str_repeat('k', 32)); // clé de test : empreintes des numéros opposés
});

function paEspace(): string
{
    return (string) Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'pa-' . Str::random(8), 'name' => 'Pa'])->id;
}

function paCompte(string $espace, string $role): User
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

    return $u;
}

/** @return array{0: string, 1: string} [site, prospect] */
function paProspect(string $espace, array $plus = [], ?string $site = null): array
{
    $site ??= (string) Str::uuid();
    if (! DB::table('collecte_sites')->where('id', $site)->exists()) {
        DB::table('collecte_sites')->insert(['id' => $site, 'workspace_id' => $espace, 'domaine' => 's-' . Str::lower(Str::random(8)) . '.exemple.test']);
    }
    $id = (string) Str::uuid();
    $url = 'https://exemple.test/agent/' . Str::lower(Str::random(8));
    DB::table('commerciaux_collectes')->insert($plus + ['id' => $id, 'workspace_id' => $espace, 'site_id' => $site, 'url' => $url, 'moteur' => 'http', 'nom' => 'Agent Test']);
    $url = DB::table('commerciaux_collectes')->where('id', $id)->value('url');
    DB::table('commerciaux_collectes_sources')->insert(['id' => (string) Str::uuid(), 'workspace_id' => $espace, 'commercial_id' => $id, 'site_id' => $site, 'url' => $url]);

    return [$site, $id];
}

test('1 sans session : 401 ; chaque route porte une permission', function () {
    $p = (string) Str::uuid();
    $this->getJson('/api/v1/prospects-apporteurs')->assertStatus(401);
    $this->getJson("/api/v1/prospects-apporteurs/{$p}")->assertStatus(401);
    $this->putJson("/api/v1/prospects-apporteurs/{$p}", [])->assertStatus(401);
    $this->postJson("/api/v1/prospects-apporteurs/{$p}/rattacher", [])->assertStatus(401);
    $this->getJson('/api/v1/prospects-apporteurs/export')->assertStatus(401);
    $vues = 0;
    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (str_starts_with($route->uri(), 'api/v1/prospects-apporteurs')) {
            $vues++;
            expect(collect($route->gatherMiddleware())->contains(fn ($m) => is_string($m) && str_starts_with($m, 'permission:')), $route->uri())->toBeTrue();
        }
    }
    expect($vues)->toBe(8); // 5 routes d'origine + POST …/opposition (V2-09) + file et décision des propositions (V2-04), toutes sous permission
});

test('2 liste par site, filtre, cloisonnée par espace, fiches fusionnées masquées', function () {
    $a = paEspace();
    $b = paEspace();
    paCompte($a, 'viewer');
    [$s1, $p1] = paProspect($a);
    paProspect($a, ['nom' => 'Autre Agent']);
    [, $pEtranger] = paProspect($b);
    [, $survivant] = paProspect($a);
    [, $doublon] = paProspect($a);
    DB::table('commerciaux_collectes')->where('id', $doublon)->update(['fusionnee_dans' => $survivant]);

    $tous = $this->getJson('/api/v1/prospects-apporteurs')->assertOk()->json('data');
    $ids = array_column($tous, 'id');
    expect($ids)->toContain($p1)->toContain($survivant)->not->toContain($pEtranger)->not->toContain($doublon);
    $liste = $this->getJson('/api/v1/prospects-apporteurs')->json('sites');
    expect(collect($liste)->firstWhere('id', $s1)['total'])->toBe(1)->and(collect($liste)->sum('total'))->toBe(count($ids));
    $this->getJson("/api/v1/prospects-apporteurs?site_id={$s1}")->assertOk()->assertJsonCount(1, 'data');
    $this->getJson('/api/v1/prospects-apporteurs?q=Autre')->assertOk()->assertJsonCount(1, 'data');
});

test('3 fiche : sources incluses ; un prospect d\'un autre espace est introuvable', function () {
    $a = paEspace();
    $b = paEspace();
    paCompte($a, 'viewer');
    [, $p] = paProspect($a);
    [, $etranger] = paProspect($b);
    $this->getJson("/api/v1/prospects-apporteurs/{$p}")->assertOk()->assertJsonPath('data.id', $p)->assertJsonCount(1, 'data.sources');
    $this->getJson("/api/v1/prospects-apporteurs/{$etranger}")->assertStatus(404);
});

test('4 corriger : champs validés, viewer refusé, autre espace 404, rien d\'autre ne bouge', function () {
    $a = paEspace();
    $b = paEspace();
    paCompte($a, 'viewer');
    [, $p] = paProspect($a);
    $this->putJson("/api/v1/prospects-apporteurs/{$p}", ['nom' => 'X'])->assertStatus(403);

    paCompte($a, 'owner');
    $this->putJson("/api/v1/prospects-apporteurs/{$p}", ['telephone' => '0102'])->assertStatus(422);
    $this->putJson("/api/v1/prospects-apporteurs/{$p}", ['code_postal' => 'abc'])->assertStatus(422);
    $this->putJson("/api/v1/prospects-apporteurs/{$p}", ['moteur' => 'http'])->assertStatus(422);
    $this->putJson("/api/v1/prospects-apporteurs/{$p}", [])->assertStatus(422);
    $this->putJson("/api/v1/prospects-apporteurs/{$p}", ['nom' => 'Agent Corrigé', 'telephone' => '+33102030405', 'code_postal' => '38000', 'departement' => '38', 'region' => 'Auvergne-Rhône-Alpes'])
        ->assertOk()->assertJsonPath('data.nom', 'Agent Corrigé');
    $l = DB::table('commerciaux_collectes')->where('id', $p)->first();
    expect($l->telephone)->toBe('+33102030405')->and($l->region_methode)->toBe('manuelle');

    [, $etranger] = paProspect($b);
    $this->putJson("/api/v1/prospects-apporteurs/{$etranger}", ['nom' => 'X'])->assertStatus(404);
});

test('5 rattacher : le doublon pointe vers la fiche principale, sources recopiées, rien n\'est effacé', function () {
    $a = paEspace();
    paCompte($a, 'owner');
    [, $principal] = paProspect($a);
    [, $doublon] = paProspect($a);
    $this->postJson("/api/v1/prospects-apporteurs/{$doublon}/rattacher", ['vers' => $doublon])->assertStatus(422);
    $this->postJson("/api/v1/prospects-apporteurs/{$doublon}/rattacher", ['vers' => (string) Str::uuid()])->assertStatus(404);
    $this->postJson("/api/v1/prospects-apporteurs/{$doublon}/rattacher", ['vers' => $principal])->assertOk();

    expect(DB::table('commerciaux_collectes')->where('id', $doublon)->value('fusionnee_dans'))->toBe($principal)
        ->and(DB::table('commerciaux_collectes')->whereIn('id', [$doublon, $principal])->count())->toBe(2)
        ->and(DB::table('commerciaux_collectes_sources')->where('commercial_id', $principal)->count())->toBe(2);
    // Rattacher une fiche déjà rattachée : elle n'est plus listée, donc introuvable.
    $this->postJson("/api/v1/prospects-apporteurs/{$doublon}/rattacher", ['vers' => $principal])->assertStatus(404);
});

test('6 export CSV : permission data.export, espace courant seulement, formules neutralisées', function () {
    $a = paEspace();
    $b = paEspace();
    paCompte($a, 'viewer');
    $this->get('/api/v1/prospects-apporteurs/export')->assertStatus(403);

    paCompte($a, 'owner');
    paProspect($a, ['nom' => '=CMD()']);
    paProspect($b, ['nom' => 'Etranger']);
    $csv = $this->get('/api/v1/prospects-apporteurs/export')->assertOk()->streamedContent();
    expect($csv)->toContain("'=CMD()")->not->toContain('Etranger');
});

test('7 une fiche opposée ou effacée n\'est ni listée, ni exportée, ni ouverte, ni modifiable, ni rattachable', function () {
    $a = paEspace();
    paCompte($a, 'owner');
    [$site, $actif] = paProspect($a, ['nom' => 'Actif Visible']);
    [, $oppose] = paProspect($a, ['nom' => 'Oppose Cache', 'telephone' => '+33612345601'], $site);
    [, $efface] = paProspect($a, ['nom' => 'Efface Cache', 'telephone' => '+33612345602'], $site);
    DB::table('commerciaux_collectes')->where('id', $oppose)->update(['oppose_le' => now()]);
    DB::table('commerciaux_collectes')->where('id', $efface)->update(['efface_le' => now()]);

    $ids = array_column($this->getJson('/api/v1/prospects-apporteurs')->assertOk()->json('data'), 'id');
    expect($ids)->toBe([$actif]);
    expect(collect($this->getJson('/api/v1/prospects-apporteurs')->json('sites'))->sum('total'))->toBe(1);
    $csv = $this->get('/api/v1/prospects-apporteurs/export')->assertOk()->streamedContent();
    expect($csv)->toContain('Actif Visible')->not->toContain('Oppose Cache')->not->toContain('+33612345601');
    foreach ([$oppose, $efface] as $id) {
        $this->getJson("/api/v1/prospects-apporteurs/{$id}")->assertNotFound();
        $this->putJson("/api/v1/prospects-apporteurs/{$id}", ['nom' => 'X'])->assertNotFound();
        $this->postJson("/api/v1/prospects-apporteurs/{$id}/rattacher", ['vers' => $actif])->assertNotFound();
        $this->postJson("/api/v1/prospects-apporteurs/{$actif}/rattacher", ['vers' => $id])->assertNotFound();
    }
    // rien n'est supprimé : les deux fiches restent en base
    expect(DB::table('commerciaux_collectes')->whereIn('id', [$oppose, $efface])->count())->toBe(2);
});

test('8 corriger : SQLSTATE CC001 de la garde (numéro opposé) rend 409 « numero oppose », rien n\'est modifié', function () {
    $a = paEspace();
    paCompte($a, 'owner');
    [, $p] = paProspect($a);
    // Garde simulée, indépendante de l'état de la migration : le numéro visé lève CC001 comme le fait la garde V2-01.
    DB::unprepared("CREATE FUNCTION pa_test_cc001() RETURNS trigger AS \$f\$ BEGIN
        IF NEW.telephone = '+33699990001' THEN RAISE EXCEPTION 'numero oppose' USING ERRCODE = 'CC001'; END IF; RETURN NEW; END \$f\$ LANGUAGE plpgsql");
    DB::unprepared('CREATE TRIGGER pa_test_cc001 BEFORE UPDATE ON commerciaux_collectes FOR EACH ROW EXECUTE FUNCTION pa_test_cc001()');

    $this->putJson("/api/v1/prospects-apporteurs/{$p}", ['telephone' => '+33699990001'])->assertStatus(409)->assertJsonPath('message', 'numero oppose');
    expect(DB::table('commerciaux_collectes')->where('id', $p)->value('telephone'))->toBeNull();
});

test('9 rattacher : les deux fiches sont verrouillées (FOR UPDATE) et l\'opposition est contrôlée dans la transaction', function () {
    $a = paEspace();
    paCompte($a, 'owner');
    [, $principal] = paProspect($a);
    [, $doublon] = paProspect($a);
    $requetes = [];
    DB::listen(function ($q) use (&$requetes) {
        $requetes[] = $q->sql;
    });
    $this->postJson("/api/v1/prospects-apporteurs/{$doublon}/rattacher", ['vers' => $principal])->assertOk();
    $verrous = array_filter($requetes, fn ($sql) => str_contains($sql, 'commerciaux_collectes"') && str_contains($sql, 'for update'));
    expect($verrous)->not->toBeEmpty();
});

test('10 rattacher : les oppositions par canal du doublon sont recopiées sur la fiche principale (si la table existe)', function () {
    $a = paEspace();
    paCompte($a, 'owner');
    [, $principal] = paProspect($a);
    [, $doublon] = paProspect($a);
    $table = 'commerciaux_collectes_oppositions_canaux';
    if (Schema::hasTable($table)) {
        DB::table($table)->insert([
            ['workspace_id' => $a, 'commercial_id' => $doublon, 'canal' => 'email', 'source' => 'test'],
            ['workspace_id' => $a, 'commercial_id' => $doublon, 'canal' => 'sms', 'source' => 'test'],
            ['workspace_id' => $a, 'commercial_id' => $principal, 'canal' => 'sms', 'source' => 'deja'],
        ]);
    }
    $this->postJson("/api/v1/prospects-apporteurs/{$doublon}/rattacher", ['vers' => $principal])->assertOk();
    if (Schema::hasTable($table)) {
        expect(DB::table($table)->where('commercial_id', $principal)->orderBy('canal')->pluck('canal')->all())->toBe(['email', 'sms'])
            ->and(DB::table($table)->where('commercial_id', $doublon)->count())->toBe(2);
    }
});

test('11 rattacher : url d\'une source du doublon déjà au registre (SQLSTATE CC001) rend 409, transaction annulée, rien n\'est modifié', function () {
    $a = paEspace();
    paCompte($a, 'owner');
    [, $principal] = paProspect($a);
    [, $doublon] = paProspect($a);
    $url = (string) DB::table('commerciaux_collectes_sources')->where('commercial_id', $doublon)->value('url');
    // L'url de la source du doublon entre au registre d'opposition (ex. autre fiche opposée ou effacée portant la même page).
    DB::statement('SELECT commerciaux_collectes_inscrire_opposition(?, NULL, ?)', [$a, $url]);
    $avant = DB::table('commerciaux_collectes_sources')->count();

    $this->postJson("/api/v1/prospects-apporteurs/{$doublon}/rattacher", ['vers' => $principal])
        ->assertStatus(409)->assertJsonPath('message', 'numero oppose');

    expect(DB::table('commerciaux_collectes')->where('id', $doublon)->value('fusionnee_dans'))->toBeNull()
        ->and(DB::table('commerciaux_collectes_sources')->count())->toBe($avant)
        ->and(DB::table('commerciaux_collectes_sources')->where('commercial_id', $principal)->count())->toBe(1);
});

test('7 corriger : version périmée refusée (verrou optimiste), version à jour acceptée', function () {
    $a = paEspace();
    paCompte($a, 'owner');
    [, $p] = paProspect($a);
    $vue = $this->getJson("/api/v1/prospects-apporteurs/{$p}")->assertOk()->json('data.updated_at');
    $this->putJson("/api/v1/prospects-apporteurs/{$p}", ['nom' => 'Premier', 'updated_at' => $vue])->assertOk();
    $this->putJson("/api/v1/prospects-apporteurs/{$p}", ['nom' => 'Second', 'updated_at' => $vue])->assertStatus(409);
    expect(DB::table('commerciaux_collectes')->where('id', $p)->value('nom'))->toBe('Premier');
});

test('8 un compte sans contacts.view_pii ne voit pas le téléphone en clair (liste, fiche, export)', function () {
    $a = paEspace();
    paCompte($a, 'viewer');
    [, $p] = paProspect($a, ['telephone' => '+33688888888']);
    expect($this->getJson('/api/v1/prospects-apporteurs')->assertOk()->getContent())->not->toContain('+33688888888');
    expect($this->getJson("/api/v1/prospects-apporteurs/{$p}")->assertOk()->getContent())->not->toContain('+33688888888');

    paCompte($a, 'owner');
    expect($this->getJson("/api/v1/prospects-apporteurs/{$p}")->assertOk()->json('data.telephone'))->toBe('+33688888888');
});

test('12 deux corrections dans la même seconde : la seconde, avec le jeton périmé, est refusée (409)', function () {
    $a = paEspace();
    paCompte($a, 'owner');
    [, $p] = paProspect($a);
    // Horloge applicative figée : sans horloge précise côté base, les trois écritures portent la même valeur à la seconde.
    Carbon::setTestNow('2026-06-01 10:00:00');
    try {
        $this->putJson("/api/v1/prospects-apporteurs/{$p}", ['nom' => 'Zéro'])->assertOk();
        $vue = $this->getJson("/api/v1/prospects-apporteurs/{$p}")->assertOk()->json('data.updated_at');
        $this->putJson("/api/v1/prospects-apporteurs/{$p}", ['nom' => 'A', 'updated_at' => $vue])->assertOk();
        $this->putJson("/api/v1/prospects-apporteurs/{$p}", ['nom' => 'B', 'updated_at' => $vue])->assertStatus(409);
    } finally {
        Carbon::setTestNow();
    }
    expect(DB::table('commerciaux_collectes')->where('id', $p)->value('nom'))->toBe('A');
});

test('13 la recherche q ne révèle pas le téléphone à un compte sans contacts.view_pii', function () {
    $a = paEspace();
    paCompte($a, 'viewer');
    paProspect($a, ['telephone' => '+33677777777', 'nom' => 'Agent Sept']);
    expect($this->getJson('/api/v1/prospects-apporteurs?q=%2B33677777777')->assertOk()->json('total'))->toBe(0);
    expect($this->getJson('/api/v1/prospects-apporteurs?q=Agent+Sept')->assertOk()->json('total'))->toBe(1);

    paCompte($a, 'owner');
    expect($this->getJson('/api/v1/prospects-apporteurs?q=%2B33677777777')->assertOk()->json('total'))->toBe(1);
});

test('14 compte avec data.export et companies.update mais sans contacts.view_pii : ni export, ni update, ni rattacher ne livrent le numéro', function () {
    $a = paEspace();
    $u = paCompte($a, 'viewer');
    $u->givePermissionTo(['data.export', 'companies.update']);
    $u->forgetCachedPermissions();
    expect($u->fresh()->can('contacts.view_pii'))->toBeFalse();
    [, $p] = paProspect($a, ['telephone' => '+33655555555']);
    [, $autre] = paProspect($a, ['telephone' => '+33644444444']);

    $csv = $this->get('/api/v1/prospects-apporteurs/export')->assertOk()->streamedContent();
    expect($csv)->toContain('Agent Test')->not->toContain('+33655555555')->not->toContain('+33644444444');

    $rep = $this->putJson("/api/v1/prospects-apporteurs/{$p}", ['nom' => 'Corrigé', 'telephone' => '+33633333333'])->assertOk()->getContent();
    expect($rep)->toContain('Corrig\\u00e9')->not->toContain('+33633333333');

    $rep = $this->postJson("/api/v1/prospects-apporteurs/{$autre}/rattacher", ['vers' => $p])->assertOk()->getContent();
    expect($rep)->not->toContain('+33633333333');
});

test('15 rattacher et corriger : une opposition connue par le seul numéro (opt_out) suit la personne', function () {
    $a = paEspace();
    paCompte($a, 'owner');
    [, $principal] = paProspect($a, ['telephone' => '+33644444444']);
    [, $doublon] = paProspect($a, ['telephone' => '+33655555555']);
    [, $corrige] = paProspect($a, ['telephone' => '+33666666666']);
    foreach (['+33655555555', '+33666666666'] as $n) {
        DB::table('opt_out')->insert(['phone' => $n, 'scope' => 'business', 'source' => 'test', 'created_at' => now()]);
    }
    $oppositions = fn (string $id): array => $this->getJson("/api/v1/prospects-apporteurs/{$id}")->assertOk()->json('data.oppositions');
    expect($oppositions($principal))->toBe([])->and($oppositions($corrige))->toBe(['appel', 'sms']);

    $this->postJson("/api/v1/prospects-apporteurs/{$doublon}/rattacher", ['vers' => $principal])->assertOk();
    $this->putJson("/api/v1/prospects-apporteurs/{$corrige}", ['telephone' => '+33677777777'])->assertOk()->assertJsonPath('data.telephone', '+33677777777');
    expect($oppositions($principal))->toBe(['appel', 'sms'])->and($oppositions($corrige))->toBe(['appel', 'sms']);
});

test('16 rattacher sans clé d\'empreinte : 503, rien n\'est écrit ; sans numéro à contrôler, le geste passe', function () {
    $a = paEspace();
    paCompte($a, 'owner');
    [, $principal] = paProspect($a);
    [, $doublon] = paProspect($a, ['telephone' => '+33655555555']);
    [, $sansNumero] = paProspect($a);
    config()->set('crm.provenance_tiers.cle_empreinte_telephone', null);
    $this->postJson("/api/v1/prospects-apporteurs/{$doublon}/rattacher", ['vers' => $principal])->assertStatus(503);
    expect(DB::table('commerciaux_collectes')->where('id', $doublon)->value('fusionnee_dans'))->toBeNull()
        ->and(DB::table('commerciaux_collectes_sources')->where('commercial_id', $principal)->count())->toBe(1);
    $this->postJson("/api/v1/prospects-apporteurs/{$sansNumero}/rattacher", ['vers' => $principal])->assertOk();
});

// 06 39 98 : numéros de fiction, que le CRM range à l'indicatif de Mayotte (+262).
test('un téléphone au format français est accepté, avec ou sans séparateurs, et gardé au format international', function (string $saisie) {
    $a = paEspace();
    [, $p] = paProspect($a);
    paCompte($a, 'operator');
    $this->putJson("/api/v1/prospects-apporteurs/{$p}", ['telephone' => $saisie])->assertOk();
    expect(DB::table('commerciaux_collectes')->where('id', $p)->value('telephone'))->toBe('+262639980088');
})->with(['06 39 98 00 88', '0639980088', '06.39.98.00.88', '+33 6 39 98 00 88', '+33639980088']);

test('un numéro français opposé reste refusé, et une saisie qui n’est pas un numéro aussi', function () {
    $a = paEspace();
    [, $p] = paProspect($a);
    [, $oppose] = paProspect($a, ['telephone' => '+262639980088']);
    paCompte($a, 'operator');
    $this->postJson("/api/v1/prospects-apporteurs/{$oppose}/opposition", ['canal' => 'appel'])->assertOk();
    $this->putJson("/api/v1/prospects-apporteurs/{$p}", ['telephone' => '06 39 98 00 88'])->assertStatus(409);
    foreach (['06 39', 'abc', '06 39 98 00 88 poste 4'] as $illisible) {
        $this->putJson("/api/v1/prospects-apporteurs/{$p}", ['telephone' => $illisible])->assertStatus(422);
    }
    expect(DB::table('commerciaux_collectes')->where('id', $p)->value('telephone'))->toBeNull();
});
