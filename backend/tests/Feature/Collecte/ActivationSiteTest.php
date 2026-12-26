<?php

/*
 * B2 et m3 (recette du 25/12/2026) — essai, activation, pause et passage d'un site par les routes de l'écran, sous `axion_app`, contre un
 * VRAI serveur HTTP local. Site, personnes et numéros inventés ; aucun réseau. L'interrupteur n'est ouvert que dans ces tests.
 */

use App\Jobs\EssaiRecetteJob;
use App\Models\User;
use App\Models\Workspace;
use App\Support\WorkspaceContext;
use Carbon\Carbon;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Tests\Support\DnsFictif;
use Tests\Support\SiteLocal;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    Carbon::setTestNow('2026-12-16 10:00:00'); // mercredi, 11 h à Paris : dans la plage du site
    Sleep::fake();
    DnsFictif::muet();
    config(['collecte.sites_reel_enabled' => true, 'crm.provenance_tiers.cle_empreinte_telephone' => str_repeat('k', 40)]);
    $this->local = SiteLocal::demarrer();
    $this->local->page('exemple.test/robots.txt', "User-agent: *\nDisallow: /fiche/3", 'text/plain')
        ->page('exemple.test/liste', '<a href="/fiche/1">1</a><a href="/fiche/2">2</a><a href="/fiche/3">3</a>');
    foreach ([1, 2, 3] as $n) {
        $this->local->page("exemple.test/fiche/{$n}", "<h1>Zoé Fictive {$n}</h1><p>06 39 98 00 0{$n}</p>");
    }
    $this->espace = (string) Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'as-' . Str::random(8), 'name' => 'As'])->id;
    $this->site = (string) Str::uuid();
    DB::table('collecte_sites')->insert(['id' => $this->site, 'workspace_id' => $this->espace, 'domaine' => 'exemple.test']);
    $this->url = "/api/v1/collecte/sites/{$this->site}";
});
afterEach(function () {
    $this->local->arreter();
    DnsFictif::reel();
    Carbon::setTestNow();
});

function asCompte(string $espace, string $role): User
{
    $u = User::create(['id' => (string) Str::uuid(), 'email' => 'u-' . Str::random(8) . '@exemple.test', 'name' => 'Compte test',
        'password_hash' => 'x', 'current_workspace_id' => $espace, 'first_login_completed_at' => now()]);
    DB::table('user_workspaces')->insert(['user_id' => $u->id, 'workspace_id' => $espace, 'role_slug' => $role]);
    setPermissionsTeamId($espace);
    $u->assignRole($role);

    return $u;
}

/** @return array<string, mixed> */
function asRecette(string $filtre = '/fiche/\d+$'): array
{
    return ['format' => 'recette.v2', 'site' => 'exemple.test', 'moteur' => 'http',
        'decouverte' => ['mode' => 'listes', 'depart' => 'http://exemple.test/liste', 'filtre_url' => $filtre],
        'fiche' => ['champs' => ['nom' => [['css' => 'h1']], 'telephone' => [['regex' => '0[1-9](?:[ .]?\d{2}){4}']]]],
        'classement' => ['cible' => 'b2b'], 'controle' => ['champs_attendus' => ['nom', 'telephone'], 'seuil_casse_pct' => 50]];
}

test('de bout en bout sous axion_app : recette, essai, activation, passage, pause ; la page interdite n\'est jamais demandée', function () {
    $this->actingAs(asCompte($this->espace, 'owner'));
    DB::statement('SET LOCAL ROLE axion_app');

    $this->getJson($this->url)->assertOk()->assertJsonPath('data.essai_refus', 'ce site n\'a pas encore de recette')->assertJsonPath('data.activation_refus', 'aucune recette pour ce site');
    $this->postJson($this->url . '/recettes', ['definition' => asRecette()])->assertCreated();
    $this->getJson($this->url)->assertJsonPath('data.essai_refus', null)->assertJsonPath('data.activation_refus', 'l\'essai de la recette (version 1) n\'est pas validé');
    $this->putJson($this->url . '/reglages', ['statut' => 'actif'])->assertStatus(422)->assertJsonPath('erreurs.statut', fn ($m) => str_contains($m, 'version 1'));

    $essai = $this->postJson($this->url . '/passages', ['mode' => 'essai'])->assertStatus(202)->json('data.id');
    $lire = fn (Closure $f) => WorkspaceContext::run($this->espace, $f); // sans espace posé, le cloisonnement cache tout
    $ligne = $lire(fn () => DB::table('collecte_passages')->where('id', $essai)->first());
    expect([$ligne->issue, $ligne->recette_version, json_decode($ligne->compteurs, true)['fiches']])->toBe(['reussi', 1, 2])
        ->and($lire(fn () => DB::table('commerciaux_collectes')->count()))->toBe(0);

    $this->putJson($this->url . '/reglages', ['statut' => 'actif'])->assertOk()->assertJsonPath('data.statut', 'actif');
    $passage = $this->postJson($this->url . '/passages', ['mode' => 'reel'])->assertStatus(202)->json('data.id');
    expect($lire(fn () => DB::table('collecte_passages')->where('id', $passage)->value('issue')))->toBe('reussi')
        ->and($lire(fn () => DB::table('commerciaux_collectes')->count()))->toBe(2)
        ->and($this->local->demandes())->toContain('exemple.test/fiche/2')->not->toContain('exemple.test/fiche/3');

    $this->putJson($this->url . '/reglages', ['statut' => 'en_pause'])->assertOk()->assertJsonPath('data.statut', 'en_pause');
    $this->postJson($this->url . '/passages', ['mode' => 'reel'])->assertStatus(409)->assertJsonPath('motif', 'le site n\'est pas actif');
    DB::statement('RESET ROLE');

    // Gestes journalisés : activation et pause, au journal du site et au journal d'audit.
    expect(DB::table('collecte_sites_journal')->where('site_id', $this->site)->where('champ', 'statut')->orderBy('id')->pluck('apres')->map(fn ($v) => json_decode($v))->all())->toEqualCanonicalizing(['actif', 'en_pause'])
        ->and(DB::table('audit_logs')->where('workspace_id', $this->espace)->where('event_type', 'REGLAGES_SITE')->count())->toBe(2);
});

test('une nouvelle version demande un nouvel essai ; une recette à réparer ne passe pas', function () {
    $this->actingAs(asCompte($this->espace, 'admin'));
    $this->postJson($this->url . '/recettes', ['definition' => asRecette()])->assertCreated();
    $this->postJson($this->url . '/passages')->assertStatus(202);
    $this->postJson($this->url . '/recettes', ['definition' => asRecette('/absente/\d+$')])->assertCreated();
    $this->putJson($this->url . '/reglages', ['statut' => 'actif'])->assertStatus(422)->assertJsonPath('erreurs.statut', fn ($m) => str_contains($m, 'version 2'));

    // La version 2 ne trouve aucune fiche : son essai échoue, elle reste refusée.
    $this->postJson($this->url . '/passages')->assertStatus(202);
    expect(DB::table('collecte_passages')->where('recette_version', 2)->value('issue'))->not->toBe('reussi');
    $this->putJson($this->url . '/reglages', ['statut' => 'actif'])->assertStatus(422);

    $this->postJson($this->url . '/recettes', ['definition' => asRecette()])->assertCreated();
    $this->postJson($this->url . '/passages')->assertStatus(202);
    $this->getJson($this->url)->assertJsonPath('data.activation_refus', null);
    DB::table('collecte_passages')->insert(['id' => (string) Str::uuid(), 'workspace_id' => $this->espace, 'systeme' => 'sites', 'site_id' => $this->site, 'recette_version' => 3, 'mode' => 'reel', 'declencheur' => 'ecran', 'issue' => 'arrete_recette_cassee']);
    $this->getJson($this->url)->assertJsonPath('data.activation_refus', 'la recette est à réparer (version 3)');
});

test('interrupteur fermé : ni activation ni passage, même après un essai réussi ; l\'écran reçoit la raison', function () {
    $this->actingAs(asCompte($this->espace, 'owner'));
    $this->postJson($this->url . '/recettes', ['definition' => asRecette()])->assertCreated();
    $this->postJson($this->url . '/passages')->assertStatus(202);
    config(['collecte.sites_reel_enabled' => false]);

    $this->getJson($this->url)->assertJsonPath('data.reel_ouvert', false)->assertJsonPath('data.essai_refus', null)->assertJsonPath('data.activation_refus', 'la collecte réelle (COLLECTE_SITES_REEL_ENABLED) est fermée');
    $this->putJson($this->url . '/reglages', ['statut' => 'actif'])->assertStatus(422);

    // Un site déjà actif ne se lit pas non plus, et se remet en pause.
    DB::table('collecte_sites')->where('id', $this->site)->update(['statut' => 'actif']);
    $this->postJson($this->url . '/passages', ['mode' => 'reel'])->assertStatus(409);
    $this->putJson($this->url . '/reglages', ['statut' => 'en_pause'])->assertOk();
});

test('rôles et espaces : opérateur et lecteur refusés (403), autre espace introuvable (404)', function () {
    foreach (['operator', 'viewer'] as $role) {
        $this->actingAs(asCompte($this->espace, $role))->putJson($this->url . '/reglages', ['statut' => 'en_pause'])->assertForbidden();
    }
    $autre = (string) Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'as-' . Str::random(8), 'name' => 'Autre'])->id;
    $this->actingAs(asCompte($autre, 'owner'));
    $this->getJson($this->url)->assertNotFound();
    $this->putJson($this->url . '/reglages', ['statut' => 'en_pause'])->assertNotFound();
    expect(DB::table('collecte_sites')->where('id', $this->site)->value('statut'))->toBe('brouillon');
});

test('la vraie raison d\'un essai impossible : archivé, navigateur, hors plage', function (Closure $preparer, string $attendu) {
    $this->actingAs(asCompte($this->espace, 'owner'));
    $this->postJson($this->url . '/recettes', ['definition' => asRecette()])->assertCreated();
    $preparer($this->site, $this->espace);

    $this->getJson($this->url)->assertJsonPath('data.essai_refus', fn ($m) => is_string($m) && str_contains($m, $attendu));
})->with([
    'archivé' => [fn (string $s) => DB::table('collecte_sites')->where('id', $s)->update(['statut' => 'archive']), 'archivé'],
    'navigateur' => [fn (string $s, string $e) => DB::table('collecte_recettes')->insert(['id' => (string) Str::uuid(), 'workspace_id' => $e, 'site_id' => $s, 'version' => 2, 'definition' => '{"format":"recette.v2"}', 'empreinte' => str_repeat('a', 64), 'moteur' => 'navigateur', 'origine' => 'ecran', 'auteur' => 'test']), 'navigateur'],
    'hors plage' => [fn () => Carbon::setTestNow('2026-12-16 20:00:00'), 'plage horaire (09:00-19:00'],
    'jour fermé' => [fn () => Carbon::setTestNow('2026-12-19 10:00:00'), 'jours autorisés'],
]);

test('m3 : la même demande rejouée ne crée qu\'une version ; une recette changée en crée une autre', function () {
    $this->actingAs(asCompte($this->espace, 'owner'));
    $cle = ['Idempotency-Key' => 'geste-0001-abcd'];
    $un = $this->postJson($this->url . '/recettes', ['definition' => asRecette()], $cle)->assertCreated()->json('data.id');
    $this->postJson($this->url . '/recettes', ['definition' => asRecette()], $cle)->assertOk()->assertJsonPath('data.id', $un)->assertJsonPath('data.version', 1);
    expect(DB::table('collecte_recettes')->count())->toBe(1);

    $this->postJson($this->url . '/recettes', ['definition' => asRecette('/absente/\d+$')], $cle)->assertCreated()->assertJsonPath('data.version', 2);
    // Une clé notée par un envoi annulé ne fait rien perdre.
    Cache::put('collecte:recette-cle:' . $this->site . ':geste-0002-abcd', (string) Str::uuid(), 60);
    $this->postJson($this->url . '/recettes', ['definition' => asRecette()], ['Idempotency-Key' => 'geste-0002-abcd'])->assertCreated()->assertJsonPath('data.version', 3);
});

test('deux essais en même temps : le second est refusé, puis permis une fois le premier fini ou mort', function () {
    $this->actingAs(asCompte($this->espace, 'operator'));
    DB::table('collecte_recettes')->insert(['id' => (string) Str::uuid(), 'workspace_id' => $this->espace, 'site_id' => $this->site, 'version' => 1, 'definition' => json_encode(asRecette()), 'empreinte' => str_repeat('a', 64), 'moteur' => 'http', 'origine' => 'ecran', 'auteur' => 'test']);
    Queue::fake();
    $requetes = [];
    DB::listen(function ($q) use (&$requetes) {
        $requetes[] = $q->sql;
    });

    $premier = $this->postJson($this->url . '/passages')->assertStatus(202)->json('data.id');
    // Le site est verrouillé avant la vérification : deux demandes simultanées ne passent pas toutes les deux.
    expect(array_filter($requetes, fn (string $sql) => str_contains($sql, '"collecte_sites"') && str_contains($sql, 'for update')))->not->toBeEmpty();
    $this->actingAs(asCompte($this->espace, 'admin'))->postJson($this->url . '/passages')->assertStatus(409)->assertJsonPath('motif', 'un essai est déjà en cours sur ce site');
    expect(DB::table('collecte_passages')->count())->toBe(1);
    Queue::assertPushed(EssaiRecetteJob::class, 1);

    // Mort : jamais clos, mais trop ancien pour bloquer.
    DB::table('collecte_passages')->where('id', $premier)->update(['debut_le' => DB::raw("now() - interval '16 minutes'")]);
    $second = $this->postJson($this->url . '/passages')->assertStatus(202)->json('data.id');
    $this->postJson($this->url . '/passages')->assertStatus(409);
    // Fini : le suivant part.
    DB::table('collecte_passages')->where('id', $second)->update(['issue' => 'echec', 'fin_le' => DB::raw('now()')]);
    $this->postJson($this->url . '/passages')->assertStatus(202);
});

test('l\'essai réussi d\'un AUTRE site n\'autorise pas l\'activation', function () {
    $this->actingAs(asCompte($this->espace, 'owner'));
    $this->postJson($this->url . '/recettes', ['definition' => asRecette()])->assertCreated();
    $autre = (string) Str::uuid();
    DB::table('collecte_sites')->insert(['id' => $autre, 'workspace_id' => $this->espace, 'domaine' => 'autre.exemple.test']);
    DB::table('collecte_recettes')->insert(['id' => (string) Str::uuid(), 'workspace_id' => $this->espace, 'site_id' => $autre, 'version' => 1, 'definition' => '{"format":"recette.v2"}', 'empreinte' => str_repeat('a', 64), 'moteur' => 'http', 'origine' => 'ecran', 'auteur' => 'test']);
    DB::table('collecte_passages')->insert(['id' => (string) Str::uuid(), 'workspace_id' => $this->espace, 'systeme' => 'sites', 'site_id' => $autre, 'recette_version' => 1, 'mode' => 'essai', 'declencheur' => 'ecran', 'issue' => 'reussi']);

    $this->putJson($this->url . '/reglages', ['statut' => 'actif'])->assertStatus(422);
});

test('« Créer avec Claude », interrupteur payant éteint : refusé (409) sans aucune lecture du site', function () {
    config(['crm.enrichissement.payant_actif' => false]);
    $this->actingAs(asCompte($this->espace, 'owner'))->postJson($this->url . '/recette-assistee', ['url' => 'http://exemple.test/fiche/1'])
        ->assertStatus(409)->assertJsonPath('motif', 'enrichissement payant désactivé');

    expect($this->local->demandes())->toBe([])->and(DB::table('collecte_recettes')->count())->toBe(0);
});
