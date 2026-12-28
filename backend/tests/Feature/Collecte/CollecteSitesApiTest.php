<?php

use App\Models\User;
use App\Models\Workspace;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
 * V1-42 — API des sites de collecte. Données inventées (exemple.test), aucun appel réseau.
 */
uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    config(['collecte.sites_reel_enabled' => false]);
});

afterEach(function () {
    Carbon::setTestNow();
});

/** @return array{0: string, 1: Workspace} */
function csEspace(): array
{
    $e = Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'cs-' . Str::random(8), 'name' => 'Cs']);

    return [(string) $e->id, $e];
}

/** Compte membre de l'espace avec ce rôle (Spatie ET user_workspaces, comme en production). */
function csCompte(string $espace, string $role): User
{
    $u = User::create([
        'id' => (string) Str::uuid(), 'email' => 'u-' . Str::random(8) . '@exemple.test', 'name' => 'Compte test',
        'password_hash' => password_hash('MotDePasseDeTest2026!', PASSWORD_BCRYPT, ['cost' => 4]),
        'current_workspace_id' => $espace, 'first_login_completed_at' => now(),
    ]);
    DB::table('user_workspaces')->insert(['user_id' => $u->id, 'workspace_id' => $espace, 'role_slug' => $role]);
    setPermissionsTeamId($espace);
    $u->assignRole($role);

    return $u;
}

function csSite(string $espace, string $statut = 'brouillon'): string
{
    $id = (string) Str::uuid();
    DB::table('collecte_sites')->insert(['id' => $id, 'workspace_id' => $espace, 'domaine' => 's-' . Str::lower(Str::random(8)) . '.exemple.test', 'statut' => $statut]);

    return $id;
}

test('1 sans session : 401 sur chaque route', function () {
    $s = (string) Str::uuid();
    $this->getJson('/api/v1/collecte/sites')->assertStatus(401);
    $this->postJson('/api/v1/collecte/sites', [])->assertStatus(401);
    $this->getJson("/api/v1/collecte/sites/{$s}")->assertStatus(401);
    $this->putJson("/api/v1/collecte/sites/{$s}/reglages", [])->assertStatus(401);
    $this->postJson("/api/v1/collecte/sites/{$s}/archiver")->assertStatus(401);
    $this->getJson("/api/v1/collecte/sites/{$s}/passages")->assertStatus(401);
    $this->postJson("/api/v1/collecte/sites/{$s}/passages", [])->assertStatus(401);
    $this->getJson('/api/v1/collecte/depense-claude')->assertStatus(401);
});

test('2 chaque route collecte porte une permission', function () {
    $vues = 0;
    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (str_starts_with($route->uri(), 'api/v1/collecte/')) {
            $vues++;
            expect(collect($route->gatherMiddleware())->contains(fn ($m) => is_string($m) && str_starts_with($m, 'permission:')), $route->uri())->toBeTrue();
        }
    }
    // Filet modifié : pourquoi — train-1 : +2 routes (V1-32/34 : collecte/systemes et collecte/systemes/{cle}/passages, #864) ; V1-43b/43c : +2 routes (analyse, recette assistée). Toutes avec permission, aucune retirée.
    // V2-16b : +3 routes (état de la réparation, réparer avec Claude, valider la réparation), toutes avec permission.
    // V3-12 : +1 route (collecte/systemes/{cle}/lancer), avec permission.
    // Filet modifié : pourquoi — V4-18 : +2 routes (collecte/github et collecte/github/{cle}/lancer), avec permission.
    // Filet modifié : pourquoi — +1 route (collecte/sites/{site}/desarchiver), avec permission.
    expect($vues)->toBe(25); // + 3 pilotages de passage (V2-15b : pause, reprise, arrêt)
});

test('3 viewer : lit la liste, les réglages, les passages et la dépense ; ne change rien', function () {
    [$e] = csEspace();
    $v = csCompte($e, 'viewer');
    $s = csSite($e);

    $this->actingAs($v)->getJson('/api/v1/collecte/sites')->assertOk()->assertJsonPath('data.0.id', $s);
    $this->actingAs($v)->getJson("/api/v1/collecte/sites/{$s}")->assertOk()->assertJsonPath('data.respect_robots', true);
    $this->actingAs($v)->getJson("/api/v1/collecte/sites/{$s}/passages")->assertOk();
    $this->actingAs($v)->getJson('/api/v1/collecte/depense-claude')->assertOk();

    $this->actingAs($v)->postJson('/api/v1/collecte/sites', ['domaine' => 'x.exemple.test'])->assertForbidden();
    $this->actingAs($v)->putJson("/api/v1/collecte/sites/{$s}/reglages", ['delai_ms' => 5000])->assertForbidden();
    $this->actingAs($v)->postJson("/api/v1/collecte/sites/{$s}/archiver")->assertForbidden();
    $this->actingAs($v)->postJson("/api/v1/collecte/sites/{$s}/passages", ['mode' => 'essai'])->assertForbidden();
    expect(DB::table('collecte_sites')->where('id', $s)->value('delai_ms'))->toBe(3000);
    expect(DB::table('collecte_passages')->count())->toBe(0);
});

test('4 opérateur : essaie (202) mais ne règle, n\'ajoute ni n\'archive pas', function () {
    [$e] = csEspace();
    $o = csCompte($e, 'operator');
    $s = csSite($e);

    $this->actingAs($o)->postJson("/api/v1/collecte/sites/{$s}/passages", ['mode' => 'essai'])
        ->assertStatus(202)->assertJsonPath('data.mode', 'essai');
    expect(DB::table('collecte_passages')->where('site_id', $s)->where('mode', 'essai')->where('lance_par', $o->id)->count())->toBe(1);

    $this->actingAs($o)->putJson("/api/v1/collecte/sites/{$s}/reglages", ['delai_ms' => 5000])->assertForbidden();
    $this->actingAs($o)->postJson('/api/v1/collecte/sites', ['domaine' => 'x.exemple.test'])->assertForbidden();
    $this->actingAs($o)->postJson("/api/v1/collecte/sites/{$s}/archiver")->assertForbidden();
    expect(DB::table('collecte_sites')->where('id', $s)->value('statut'))->toBe('brouillon');
});

test('5 propriétaire : règle, avec audit et journal ; un réglage invalide donne 422 sans écriture', function () {
    [$e] = csEspace();
    $p = csCompte($e, 'owner');
    $s = csSite($e);

    $this->actingAs($p)->putJson("/api/v1/collecte/sites/{$s}/reglages", ['delai_ms' => 5000, 'clic_autorise' => true])
        ->assertOk()->assertJsonPath('statut', 'modifie')->assertJsonPath('data.delai_ms', 5000)->assertJsonPath('data.clic_autorise', true);
    expect(DB::table('audit_logs')->where('workspace_id', $e)->where('event_type', 'REGLAGES_SITE')->count())->toBe(1);
    expect(DB::table('collecte_sites_journal')->where('site_id', $s)->count())->toBe(2);

    $this->actingAs($p)->putJson("/api/v1/collecte/sites/{$s}/reglages", ['delai_ms' => 10])
        ->assertStatus(422)->assertJsonPath('erreurs.delai_ms', fn ($m) => is_string($m));
    $this->actingAs($p)->putJson("/api/v1/collecte/sites/{$s}/reglages", [])->assertStatus(422);
    expect(DB::table('collecte_sites')->where('id', $s)->value('delai_ms'))->toBe(5000);
});

test('6 admin : réglage ordinaire accepté, réglage réservé au propriétaire refusé (403)', function () {
    [$e] = csEspace();
    $a = csCompte($e, 'admin');
    $s = csSite($e);

    $this->actingAs($a)->putJson("/api/v1/collecte/sites/{$s}/reglages", ['delai_ms' => 4000])->assertOk();
    $this->actingAs($a)->putJson("/api/v1/collecte/sites/{$s}/reglages", ['respect_robots' => false])
        ->assertForbidden()->assertJsonPath('erreurs.respect_robots', fn ($m) => is_string($m));
    expect((bool) DB::table('collecte_sites')->where('id', $s)->value('respect_robots'))->toBeTrue();
});

test('7 statut actif refusé (422) tant que COLLECTE_SITES_REEL_ENABLED est fermé', function () {
    [$e] = csEspace();
    $p = csCompte($e, 'owner');
    $s = csSite($e);

    $this->actingAs($p)->putJson("/api/v1/collecte/sites/{$s}/reglages", ['statut' => 'actif'])->assertStatus(422);
    expect(DB::table('collecte_sites')->where('id', $s)->value('statut'))->toBe('brouillon');
});

test('8 ajout : site créé en brouillon avec audit ; doublon 409 ; domaine invalide 422', function () {
    [$e] = csEspace();
    $p = csCompte($e, 'owner');

    $r = $this->actingAs($p)->postJson('/api/v1/collecte/sites', ['domaine' => ' Nouveau.Exemple.Test ', 'nom' => 'Site inventé'])
        ->assertStatus(201)->assertJsonPath('data.domaine', 'nouveau.exemple.test')->assertJsonPath('data.statut', 'brouillon');
    $id = $r->json('data.id');
    expect(DB::table('collecte_sites')->where('id', $id)->value('cree_par'))->toBe((string) $p->id);
    expect(DB::table('audit_logs')->where('workspace_id', $e)->where('event_type', 'COLLECTE_SITE_AJOUT')->count())->toBe(1);

    $this->actingAs($p)->postJson('/api/v1/collecte/sites', ['domaine' => 'nouveau.exemple.test'])->assertStatus(409);
    foreach (['http://x.exemple.test', 'x.exemple.test/chemin', 'pasundomaine', '', 'a b.exemple.test'] as $mauvais) {
        $this->actingAs($p)->postJson('/api/v1/collecte/sites', ['domaine' => $mauvais])->assertStatus(422);
    }
    expect(DB::table('collecte_sites')->where('workspace_id', $e)->count())->toBe(1);
});

test('9 archiver : statut archive, rien d\'effacé, audit ; absent de la liste sauf ?archives=1 ; sortie d\'archive réservée au propriétaire', function () {
    [$e] = csEspace();
    $p = csCompte($e, 'owner');
    $a = csCompte($e, 'admin');
    $s = csSite($e);
    DB::table('collecte_passages')->insert(['id' => (string) Str::uuid(), 'workspace_id' => $e, 'systeme' => 'sites', 'site_id' => $s, 'mode' => 'essai', 'declencheur' => 'ecran']);

    $this->actingAs($a)->postJson("/api/v1/collecte/sites/{$s}/archiver")->assertOk()->assertJsonPath('data.statut', 'archive');
    expect(DB::table('collecte_sites')->where('id', $s)->count())->toBe(1);
    expect(DB::table('collecte_passages')->where('site_id', $s)->count())->toBe(1);
    expect(DB::table('audit_logs')->where('workspace_id', $e)->where('event_type', 'REGLAGES_SITE')->count())->toBe(1);
    $this->actingAs($a)->postJson("/api/v1/collecte/sites/{$s}/archiver")->assertOk()->assertJsonPath('statut', 'inchange');

    $this->actingAs($a)->getJson('/api/v1/collecte/sites')->assertOk()->assertJsonCount(0, 'data');
    $this->actingAs($a)->getJson('/api/v1/collecte/sites?archives=1')->assertOk()->assertJsonCount(1, 'data');
    $this->actingAs($a)->putJson("/api/v1/collecte/sites/{$s}/reglages", ['statut' => 'brouillon'])->assertForbidden();
    $this->actingAs($p)->putJson("/api/v1/collecte/sites/{$s}/reglages", ['statut' => 'brouillon'])->assertOk();
});

test('10 passage réel : l\'opérateur reçoit 403 (propriétaire seul) ; le propriétaire 409 avec motif tant que COLLECTE_SITES_REEL_ENABLED est fermé, rien écrit', function () {
    [$e] = csEspace();
    $o = csCompte($e, 'operator');
    $p = csCompte($e, 'owner');
    $s = csSite($e);

    // Opérateur : 403, interrupteur fermé ou ouvert, jamais de ligne écrite.
    $this->actingAs($o)->postJson("/api/v1/collecte/sites/{$s}/passages", ['mode' => 'reel'])->assertStatus(403);
    // Propriétaire : le refus est un 409 lisible, interrupteur fermé.
    $this->actingAs($p)->postJson("/api/v1/collecte/sites/{$s}/passages", ['mode' => 'reel'])
        ->assertStatus(409)->assertJsonPath('motif', fn ($m) => str_contains($m, 'COLLECTE_SITES_REEL_ENABLED'));
    expect(DB::table('collecte_passages')->count())->toBe(0);
    expect(DB::table('audit_logs')->where('event_type', 'COLLECTE_SITE_ESSAI')->count())->toBe(0);

    // Interrupteur ouvert : l'opérateur reste à 403 ; le propriétaire est refusé (409) tant que le site n'est pas prêt
    // (notice, registre, essai réussi) ; jamais de ligne écrite.
    config(['collecte.sites_reel_enabled' => true]);
    $this->actingAs($o)->postJson("/api/v1/collecte/sites/{$s}/passages", ['mode' => 'reel'])->assertStatus(403);
    $this->actingAs($p)->postJson("/api/v1/collecte/sites/{$s}/passages", ['mode' => 'reel'])->assertStatus(409)->assertJsonStructure(['motif']);
    expect(DB::table('collecte_passages')->count())->toBe(0);
    $this->actingAs($o)->postJson("/api/v1/collecte/sites/{$s}/passages", ['mode' => 'nimporte'])->assertStatus(422);
});

test('11 essai : audit écrit ; site archivé refusé (409)', function () {
    [$e] = csEspace();
    $o = csCompte($e, 'operator');
    $s = csSite($e);
    $arch = csSite($e, 'archive');

    $this->actingAs($o)->postJson("/api/v1/collecte/sites/{$s}/passages")->assertStatus(202);
    expect(DB::table('audit_logs')->where('workspace_id', $e)->where('event_type', 'COLLECTE_SITE_ESSAI')->count())->toBe(1);
    $this->actingAs($o)->postJson("/api/v1/collecte/sites/{$arch}/passages", ['mode' => 'essai'])->assertStatus(409);
});

test('12 passages d\'un site : les siens seulement, du plus récent au plus ancien', function () {
    [$e] = csEspace();
    $v = csCompte($e, 'viewer');
    $s = csSite($e);
    $autre = csSite($e);
    $ancien = (string) Str::uuid();
    $recent = (string) Str::uuid();
    foreach ([[$ancien, $s, '2026-12-01 10:00:00'], [$recent, $s, '2026-12-10 10:00:00'], [(string) Str::uuid(), $autre, '2026-12-11 10:00:00']] as [$id, $site, $debut]) {
        DB::table('collecte_passages')->insert(['id' => $id, 'workspace_id' => $e, 'systeme' => 'sites', 'site_id' => $site, 'mode' => 'essai', 'declencheur' => 'ecran', 'debut_le' => $debut]);
    }

    $r = $this->actingAs($v)->getJson("/api/v1/collecte/sites/{$s}/passages")->assertOk()->assertJsonCount(2, 'data');
    expect(array_column($r->json('data'), 'id'))->toBe([$recent, $ancien]);
    $this->actingAs($v)->getJson("/api/v1/collecte/sites/{$s}/passages?limite=1")->assertJsonCount(1, 'data');
});

test('13 dépense Claude du mois : somme du mois courant seulement, de cet espace seulement', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-16 12:00:00', 'UTC'));
    [$e] = csEspace();
    [$autreEspace] = csEspace();
    $v = csCompte($e, 'viewer');
    $s = csSite($e);
    $sAutre = csSite($autreEspace);

    $ajouter = function (string $esp, string $site, int $version, ?int $cout, string $le) {
        DB::table('collecte_recettes')->insert([
            'id' => (string) Str::uuid(), 'workspace_id' => $esp, 'site_id' => $site, 'version' => $version, 'definition' => '{}',
            'empreinte' => str_repeat('a', 64), 'moteur' => 'http', 'origine' => 'claude', 'cout_claude_micro' => $cout, 'auteur' => 'test', 'cree_le' => $le,
        ]);
    };
    $ajouter($e, $s, 1, 1500, '2026-12-02 08:00:00+00');
    $ajouter($e, $s, 2, 2500, '2026-12-15 08:00:00+00');
    $ajouter($e, $s, 3, null, '2026-12-15 09:00:00+00');
    $ajouter($e, $s, 4, 9999, '2026-11-30 23:59:59+00');
    $ajouter($autreEspace, $sAutre, 1, 7777, '2026-12-05 08:00:00+00');

    $this->actingAs($v)->getJson('/api/v1/collecte/depense-claude')->assertOk()
        ->assertJsonPath('data.mois', '2026-12')->assertJsonPath('data.total_micro', 4000)
        ->assertJsonPath('data.par_site.0.site_id', $s)->assertJsonPath('data.par_site.0.cout_claude_micro', 4000);
});

test('14 cloisonnement : un site d\'un autre espace est introuvable partout, rien écrit', function () {
    [$e1] = csEspace();
    [$e2] = csEspace();
    $p1 = csCompte($e1, 'owner');
    $siteAutre = csSite($e2);

    $this->actingAs($p1)->getJson('/api/v1/collecte/sites')->assertOk()->assertJsonCount(0, 'data');
    $this->actingAs($p1)->getJson("/api/v1/collecte/sites/{$siteAutre}")->assertNotFound();
    $this->actingAs($p1)->getJson("/api/v1/collecte/sites/{$siteAutre}/passages")->assertNotFound();
    $this->actingAs($p1)->putJson("/api/v1/collecte/sites/{$siteAutre}/reglages", ['delai_ms' => 5000])->assertNotFound();
    $this->actingAs($p1)->postJson("/api/v1/collecte/sites/{$siteAutre}/archiver")->assertNotFound();
    $this->actingAs($p1)->postJson("/api/v1/collecte/sites/{$siteAutre}/passages", ['mode' => 'essai'])->assertNotFound();
    expect(DB::table('collecte_sites')->where('id', $siteAutre)->value('statut'))->toBe('brouillon');
    expect(DB::table('collecte_passages')->count())->toBe(0);
    expect(DB::table('audit_logs')->where('workspace_id', $e2)->count())->toBe(0);

    // Même domaine permis dans deux espaces : l'ajout ne voit pas l'autre espace.
    $domaine = DB::table('collecte_sites')->where('id', $siteAutre)->value('domaine');
    $this->actingAs($p1)->postJson('/api/v1/collecte/sites', ['domaine' => $domaine])->assertStatus(201);
});

test('15 un propriétaire dont l\'appartenance est révoquée ne change rien (403), même avec le droit Spatie', function () {
    [$e] = csEspace();
    $p = csCompte($e, 'owner');
    $s = csSite($e);
    DB::table('user_workspaces')->where('user_id', $p->id)->update(['revoked_at' => now()]);

    $this->actingAs($p)->putJson("/api/v1/collecte/sites/{$s}/reglages", ['delai_ms' => 5000])->assertForbidden();
    $this->actingAs($p)->postJson('/api/v1/collecte/sites', ['domaine' => 'rev.exemple.test'])->assertForbidden();
    $this->actingAs($p)->postJson("/api/v1/collecte/sites/{$s}/passages", ['mode' => 'essai'])->assertForbidden();
    expect(DB::table('collecte_sites')->where('id', $s)->value('delai_ms'))->toBe(3000);
    expect(DB::table('collecte_passages')->where('site_id', $s)->count())->toBe(0);
});

test('16 ajout : les domaines de réseau interne sont refusés (422), .test reste permis', function () {
    [$e] = csEspace();
    $p = csCompte($e, 'owner');

    foreach (['x.localhost', 'x.local', 'x.internal', 'x.lan', 'x.home.arpa', 'home.arpa', 'x.intranet', 'x.corp', 'a.b.corp'] as $interne) {
        $this->actingAs($p)->postJson('/api/v1/collecte/sites', ['domaine' => $interne])->assertStatus(422)->assertJsonStructure(['erreurs' => ['domaine']]);
    }
    expect(DB::table('collecte_sites')->where('workspace_id', $e)->count())->toBe(0);
    $this->actingAs($p)->postJson('/api/v1/collecte/sites', ['domaine' => 'ok.exemple.test'])->assertStatus(201);
});
