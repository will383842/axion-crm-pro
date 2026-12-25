<?php

use App\Crm\Collecte\Moteur\LecturesDuJour;
use App\Jobs\PassageRecetteJob;
use App\Models\User;
use App\Models\Workspace;
use Carbon\Carbon;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
 * V2-15b — lancer / pause / reprise / arrêt d'un passage réel. Données inventées (exemple.test), file simulée,
 * aucun appel réseau, aucun envoi.
 */
uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    config(['collecte.sites_reel_enabled' => true]);
    Queue::fake();
});

afterEach(fn () => Carbon::setTestNow());

function cpCompte(string $espace, string $role): User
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

/** Espace + site ACTIF + recette v1 + essai réussi : un lancement réel est possible. @return array{0: string, 1: string} */
function cpSitePret(?string $espace = null, bool $essai = true): array
{
    $espace ??= (string) Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'cp-' . Str::random(8), 'name' => 'Cp'])->id;
    $site = (string) Str::uuid();
    DB::table('collecte_sites')->insert(['id' => $site, 'workspace_id' => $espace, 'domaine' => 's-' . Str::lower(Str::random(8)) . '.exemple.test', 'statut' => 'actif']);
    $def = json_encode(['format' => 'recette.v2']);
    DB::table('collecte_recettes')->insert([
        'id' => (string) Str::uuid(), 'workspace_id' => $espace, 'site_id' => $site, 'version' => 1, 'definition' => $def,
        'empreinte' => hash('sha256', $def), 'moteur' => 'http', 'origine' => 'ecran', 'auteur' => 'test',
    ]);
    if ($essai) {
        cpPassage($espace, $site, ['mode' => 'essai', 'issue' => 'reussi', 'recette_version' => 1, 'debut_le' => now()->subMinute(), 'fin_le' => now()]);
    }

    return [$espace, $site];
}

/** @param array<string, mixed> $champs */
function cpPassage(string $espace, string $site, array $champs = []): string
{
    $id = (string) Str::uuid();
    if (isset($champs['fin_le']) && ! isset($champs['debut_le'])) {
        $champs['debut_le'] = now()->subMinute(); // la contrainte exige fin >= début ; le défaut de la base serait plus tardif que now() de PHP
    }
    DB::table('collecte_passages')->insert($champs + [
        'id' => $id, 'workspace_id' => $espace, 'systeme' => 'sites', 'site_id' => $site, 'mode' => 'reel', 'declencheur' => 'ecran', 'recette_version' => 1,
    ]);

    return $id;
}

test('1 sans session : 401 sur le lancement et sur pause, reprise, arrêt', function () {
    $x = (string) Str::uuid();
    $this->postJson("/api/v1/collecte/sites/{$x}/passages", ['mode' => 'reel'])->assertStatus(401);
    foreach (['pause', 'reprise', 'arret'] as $a) {
        $this->postJson("/api/v1/collecte/passages/{$x}/{$a}")->assertStatus(401);
    }
});

test('2 chaque route de pilotage porte une permission', function () {
    $vues = 0;
    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (preg_match('#^api/v1/collecte/(passages/|sites/\{site\}/passages)#', $route->uri()) && in_array('POST', $route->methods(), true)) {
            $vues++;
            expect(collect($route->gatherMiddleware())->contains(fn ($m) => is_string($m) && str_starts_with($m, 'permission:')), $route->uri())->toBeTrue();
        }
    }
    expect($vues)->toBe(4);
});

test('3 opérateur : 403 sur lancer un passage réel, rien n\'est écrit ; viewer : 403 partout', function () {
    [$e, $s] = cpSitePret();
    $op = cpCompte($e, 'operator');
    $this->actingAs($op)->postJson("/api/v1/collecte/sites/{$s}/passages", ['mode' => 'reel'])->assertForbidden();
    expect(DB::table('collecte_passages')->where('site_id', $s)->where('mode', 'reel')->count())->toBe(0);
    Queue::assertNothingPushed();

    $v = cpCompte($e, 'viewer');
    $this->actingAs($v)->postJson("/api/v1/collecte/sites/{$s}/passages", ['mode' => 'reel'])->assertForbidden();
    $p = cpPassage($e, $s);
    foreach (['pause', 'reprise', 'arret'] as $a) {
        $this->actingAs($v)->postJson("/api/v1/collecte/passages/{$p}/{$a}")->assertForbidden();
    }
});

test('4 propriétaire : 409 avec motif si l\'essai n\'est pas validé', function () {
    [$e, $s] = cpSitePret(null, false);
    $o = cpCompte($e, 'owner');
    $this->actingAs($o)->postJson("/api/v1/collecte/sites/{$s}/passages", ['mode' => 'reel'])
        ->assertStatus(409)->assertJsonPath('motif', 'l\'essai de la recette (version 1) n\'est pas validé');
    expect(DB::table('collecte_passages')->where('site_id', $s)->count())->toBe(0);
    Queue::assertNothingPushed();
});

test('5 propriétaire : 409 si l\'interrupteur est fermé, si le site n\'est pas actif, si la recette est à réparer, si un passage est ouvert', function () {
    [$e, $s] = cpSitePret();
    $o = cpCompte($e, 'owner');

    config(['collecte.sites_reel_enabled' => false]);
    $this->actingAs($o)->postJson("/api/v1/collecte/sites/{$s}/passages", ['mode' => 'reel'])->assertStatus(409)->assertJsonPath('motif', fn ($m) => str_contains($m, 'fermée'));
    config(['collecte.sites_reel_enabled' => true]);

    DB::table('collecte_sites')->where('id', $s)->update(['statut' => 'en_pause']);
    $this->actingAs($o)->postJson("/api/v1/collecte/sites/{$s}/passages", ['mode' => 'reel'])->assertStatus(409)->assertJsonPath('motif', 'le site n\'est pas actif');
    DB::table('collecte_sites')->where('id', $s)->update(['statut' => 'actif']);

    $casse = cpPassage($e, $s, ['issue' => 'arrete_recette_cassee', 'fin_le' => now()]);
    $this->actingAs($o)->postJson("/api/v1/collecte/sites/{$s}/passages", ['mode' => 'reel'])->assertStatus(409)->assertJsonPath('motif', fn ($m) => str_contains($m, 'à réparer'));
    DB::table('collecte_passages')->where('id', $casse)->update(['issue' => 'reussi']);

    cpPassage($e, $s); // en cours
    $this->actingAs($o)->postJson("/api/v1/collecte/sites/{$s}/passages", ['mode' => 'reel'])->assertStatus(409)->assertJsonPath('motif', 'un passage est déjà ouvert pour ce site');
    Queue::assertNothingPushed();
});

test('6 propriétaire : lancement accepté (202), passage réel écrit, job posé ; la même clé ne crée rien de plus', function () {
    [$e, $s] = cpSitePret();
    $o = cpCompte($e, 'owner');
    $r = $this->actingAs($o)->withHeaders(['Idempotency-Key' => 'clic-0001-abcd'])->postJson("/api/v1/collecte/sites/{$s}/passages", ['mode' => 'reel'])
        ->assertStatus(202)->assertJsonPath('data.mode', 'reel');
    $id = $r->json('data.id');
    $ligne = DB::table('collecte_passages')->where('id', $id)->first();
    expect($ligne->mode)->toBe('reel')->and($ligne->declencheur)->toBe('ecran')->and($ligne->lance_par)->toBe($o->id)->and((int) $ligne->recette_version)->toBe(1);
    Queue::assertPushed(PassageRecetteJob::class, 1);

    $this->actingAs($o)->withHeaders(['Idempotency-Key' => 'clic-0001-abcd'])->postJson("/api/v1/collecte/sites/{$s}/passages", ['mode' => 'reel'])
        ->assertStatus(202)->assertJsonPath('data.id', $id)->assertJsonPath('data.rejoue', true);
    expect(DB::table('collecte_passages')->where('site_id', $s)->where('mode', 'reel')->count())->toBe(1);
    Queue::assertPushed(PassageRecetteJob::class, 1);

    $this->actingAs($o)->withHeaders(['Idempotency-Key' => 'court'])->postJson("/api/v1/collecte/sites/{$s}/passages", ['mode' => 'reel'])->assertStatus(422);
});

test('7 pause puis reprise : le même passage repart, aucun doublon ; arrêt définitif', function () {
    [$e, $s] = cpSitePret();
    $op = cpCompte($e, 'operator');
    $o = cpCompte($e, 'owner');
    $p = cpPassage($e, $s);

    $this->actingAs($o)->postJson("/api/v1/collecte/passages/{$p}/reprise")->assertStatus(409); // pas en pause
    $this->actingAs($op)->postJson("/api/v1/collecte/passages/{$p}/pause")->assertOk()->assertJsonPath('data.issue', 'pause');
    $this->actingAs($op)->postJson("/api/v1/collecte/passages/{$p}/pause")->assertStatus(409);

    // La reprise redéclenche une lecture RÉELLE : réservée au propriétaire, comme le lancement. L'opérateur : 403, rien ne bouge.
    $this->actingAs($op)->postJson("/api/v1/collecte/passages/{$p}/reprise")->assertForbidden();
    expect(DB::table('collecte_passages')->where('id', $p)->value('issue'))->toBe('pause');
    Queue::assertNothingPushed();

    $this->actingAs($o)->postJson("/api/v1/collecte/passages/{$p}/reprise")->assertOk()->assertJsonPath('data.issue', 'en_cours')->assertJsonPath('data.id', $p);
    expect(DB::table('collecte_passages')->where('site_id', $s)->where('mode', 'reel')->count())->toBe(1);
    Queue::assertPushed(PassageRecetteJob::class, fn ($j) => $j->passageId === $p);
    $this->actingAs($o)->postJson("/api/v1/collecte/passages/{$p}/reprise")->assertStatus(409); // pas de deuxième reprise

    // Pause et arrêt restent ouverts à l'opérateur (ils n'engagent aucune lecture).
    $this->actingAs($op)->postJson("/api/v1/collecte/passages/{$p}/arret")->assertOk()->assertJsonPath('data.issue', 'arrete_manuel');
    expect(DB::table('collecte_passages')->where('id', $p)->value('fin_le'))->not->toBeNull();
    $this->actingAs($o)->postJson("/api/v1/collecte/passages/{$p}/reprise")->assertStatus(409);
    $this->actingAs($op)->postJson("/api/v1/collecte/passages/{$p}/arret")->assertStatus(409);
});

test('7 bis collecte éteinte : la fiche du site le dit, la reprise est refusée et le passage reste en pause', function () {
    [$e, $s] = cpSitePret();
    $o = cpCompte($e, 'owner');
    $p = cpPassage($e, $s, ['issue' => 'pause', 'motif_arret' => 'pause_demandee']);
    $this->actingAs($o)->getJson("/api/v1/collecte/sites/{$s}")->assertOk()->assertJsonPath('data.reel_ouvert', true);

    config(['collecte.sites_reel_enabled' => false]);
    $this->actingAs($o)->getJson("/api/v1/collecte/sites/{$s}")->assertOk()->assertJsonPath('data.reel_ouvert', false);
    expect($this->actingAs($o)->postJson("/api/v1/collecte/passages/{$p}/reprise")->assertStatus(409)->json('motif'))->toContain('fermée')
        ->and(DB::table('collecte_passages')->where('id', $p)->value('issue'))->toBe('pause');
    Queue::assertNothingPushed();
    $this->actingAs($o)->postJson("/api/v1/collecte/passages/{$p}/arret")->assertOk(); // arrêter reste toujours possible
});

test('8 un passage d\'un autre espace est introuvable ; un essai ne se pilote pas ici', function () {
    [$e, $s] = cpSitePret();
    [$autre, $sa] = cpSitePret();
    $pAutre = cpPassage($autre, $sa);
    $op = cpCompte($e, 'operator');
    $this->actingAs($op)->postJson("/api/v1/collecte/passages/{$pAutre}/pause")->assertNotFound();
    $essai = cpPassage($e, $s, ['mode' => 'essai']);
    $this->actingAs($op)->postJson("/api/v1/collecte/passages/{$essai}/pause")->assertStatus(409);
});

test('9 le job ne réécrit jamais une pause ou un arrêt demandé à l\'écran', function () {
    config(['collecte.sites_reel_enabled' => false]); // le job refuse tout de suite : sa clôture ne doit rien écraser
    [$e, $s] = cpSitePret();
    $p = cpPassage($e, $s, ['issue' => 'pause', 'motif_arret' => 'pause_demandee']);
    (new PassageRecetteJob($s, $p, 'ecran'))->pourEspace($e)->handle();
    $l = DB::table('collecte_passages')->where('id', $p)->first();
    expect($l->issue)->toBe('pause')->and($l->motif_arret)->toBe('pause_demandee')->and($l->fin_le)->toBeNull();
});

test('10 pause puis reprise rapide : le second job (verrou pris par le premier) n\'écrit pas « pause » sur le passage repris', function () {
    config(['collecte.sites_reel_enabled' => true]);
    [$e, $s] = cpSitePret();
    $o = cpCompte($e, 'owner');
    $op = cpCompte($e, 'operator');
    $p = cpPassage($e, $s);
    $verrou = Cache::lock('collecte:site-lecture:' . $s, 60); // le premier job lit encore (il ne voit la pause qu'en fin de tranche)
    expect($verrou->get())->toBeTrue();
    Cache::put('collecte:site-lecture-passage:' . $s, $p, 60); // noté par le premier job, qui lit CE passage

    $this->actingAs($op)->postJson("/api/v1/collecte/passages/{$p}/pause")->assertOk();
    $this->actingAs($o)->postJson("/api/v1/collecte/passages/{$p}/reprise")->assertOk();
    (new PassageRecetteJob($s, $p, 'ecran'))->pourEspace($e)->handle(); // le second job : verrou pris

    $l = DB::table('collecte_passages')->where('id', $p)->first();
    expect($l->issue)->toBe('en_cours')->and($l->fin_le)->toBeNull()->and($l->motif_arret)->not->toBe('lecture_en_cours');
    $verrou->release();
});

test('11 verrou pris par un AUTRE passage du site : le passage reste mis en pause « lecture_en_cours » (comportement conservé)', function () {
    config(['collecte.sites_reel_enabled' => true]);
    [$e, $s] = cpSitePret();
    cpPassage($e, $s, ['issue' => 'pause', 'motif_arret' => 'pause_demandee', 'fin_le' => now()]); // un autre passage, déjà clos : ne compte pas
    $autre = cpPassage($e, $s); // un autre passage en cours qui tient le verrou
    $p = cpPassage($e, $s, ['debut_le' => now()->subMinutes(2)]);
    $verrou = Cache::lock('collecte:site-lecture:' . $s, 60);
    expect($verrou->get())->toBeTrue();

    (new PassageRecetteJob($s, $p, 'ecran'))->pourEspace($e)->handle();

    $l = DB::table('collecte_passages')->where('id', $p)->first();
    expect($l->issue)->toBe('pause')->and($l->motif_arret)->toBe('lecture_en_cours')->and($autre)->not->toBe($p);
    $verrou->release();
});

test('12 verrou pris par une analyse (aucun passage) pendant la reprise : le passage repasse en pause « lecture_en_cours », jamais « en cours » sans job', function () {
    config(['collecte.sites_reel_enabled' => true]);
    [$e, $s] = cpSitePret();
    $o = cpCompte($e, 'owner');
    $p = cpPassage($e, $s, ['issue' => 'pause', 'motif_arret' => 'pause_demandee', 'fin_le' => now()]);
    $verrou = Cache::lock('collecte:site-lecture:' . $s, 60); // l'analyse (ou la création assistée) lit : verrou sans jeton de passage
    expect($verrou->get())->toBeTrue();

    $this->actingAs($o)->postJson("/api/v1/collecte/passages/{$p}/reprise")->assertOk();
    (new PassageRecetteJob($s, $p, 'ecran'))->pourEspace($e)->handle();

    $l = DB::table('collecte_passages')->where('id', $p)->first();
    expect($l->issue)->toBe('pause')->and($l->motif_arret)->toBe('lecture_en_cours');
    $verrou->release();
});

test('13 le VRAI job note son passage dans le verrou du site pendant qu\'il lit (jeton posé par le code, pas à la main)', function () {
    config(['collecte.sites_reel_enabled' => true]);
    Carbon::setTestNow('2026-12-16 10:00:00'); // dans la plage horaire du rythme
    [$e, $s] = cpSitePret();
    $p = cpPassage($e, $s);
    DB::table('collecte_sites')->where('id', $s)->update(['domaine' => 'exemple.test']);
    $def = json_encode([
        'format' => 'recette.v2', 'site' => 'exemple.test', 'moteur' => 'http',
        'decouverte' => ['mode' => 'pagination', 'filtre_url' => '/fiche/\d+$', 'pagination' => ['modele' => 'https://exemple.test/liste?p={n}', 'max_pages' => 2, 'arret_si_vide' => true]],
        'fiche' => ['champs' => [
            'nom' => [['css' => 'h1']],
            'telephone' => [['regex' => '0[1-9](?:[ .]?\d{2}){4}']],
            'email' => [['attr' => 'a.mel@href']],
        ]],
        'controle' => ['champs_attendus' => ['nom', 'telephone'], 'seuil_casse_pct' => 50],
    ]);
    DB::table('collecte_recettes')->insert([ // table en ajout seul : une version 2
        'id' => (string) Str::uuid(), 'workspace_id' => $e, 'site_id' => $s, 'version' => 2, 'definition' => $def,
        'empreinte' => hash('sha256', $def), 'moteur' => 'http', 'origine' => 'ecran', 'auteur' => 'test',
    ]);
    $vu = [];
    Http::fake(function () use (&$vu, $s, $p) {
        $vu[] = LecturesDuJour::tenuPar($s, $p);

        return Http::response('', 404);
    });

    (new PassageRecetteJob($s, $p, 'ecran'))->pourEspace($e)->handle();

    expect($vu)->not->toBeEmpty()->and(array_unique($vu))->toBe([true])
        ->and(LecturesDuJour::tenuPar($s, $p))->toBeFalse(); // le jeton est levé à la fin de la lecture
});

test('14 verrou pris pendant un passage PLANIFIÉ : rien ne reste ouvert, le propriétaire peut lancer à la main (202)', function () {
    config(['collecte.sites_reel_enabled' => true]);
    Carbon::setTestNow('2026-12-16 10:00:00'); // dans la plage du site
    [$e, $s] = cpSitePret();
    LecturesDuJour::sous($s, fn () => (new PassageRecetteJob($s))->pourEspace($e)->handle());

    $l = DB::table('collecte_passages')->where('site_id', $s)->where('declencheur', 'planifie')->sole();
    expect($l->issue)->toBe('arrete_manuel')->and($l->motif_arret)->toBe('lecture_en_cours')->and($l->dedup_key)->toBeNull();
    $this->actingAs(cpCompte($e, 'owner'))->postJson("/api/v1/collecte/sites/{$s}/passages", ['mode' => 'reel'])->assertStatus(202);
});
