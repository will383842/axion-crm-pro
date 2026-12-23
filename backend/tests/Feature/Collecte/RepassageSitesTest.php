<?php

/*
 * V3-10 — re-passage des sites collectés : dernière vue, « plus sur le site », retour, passages incomplets, chute anormale,
 * rejeu, cloisonnement. Site factice local (`Http::fake`, domaine d'exemple), fiches et numéros inventés.
 */

use App\Jobs\PassageRecetteJob;
use App\Models\User;
use App\Support\WorkspaceContext;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    config(['collecte.sites_reel_enabled' => true, 'crm.provenance_tiers.cle_empreinte_telephone' => str_repeat('k', 40)]);
});

/** @return array{0: string, 1: string} [espace, site actif avec sa recette] */
function rpSite(string $domaine = 'exemple.test', ?string $ws = null): array
{
    if ($ws === null) {
        $ws = (string) Str::uuid();
        DB::table('workspaces')->insert(['id' => $ws, 'name' => 'Rp', 'slug' => 'rp-' . substr($ws, 0, 8), 'created_at' => now(), 'updated_at' => now()]);
    }
    WorkspaceContext::set($ws);
    $site = (string) Str::uuid();
    DB::table('collecte_sites')->insert(['id' => $site, 'workspace_id' => $ws, 'domaine' => $domaine, 'statut' => 'essai']);
    DB::table('collecte_recettes')->insert(['id' => (string) Str::uuid(), 'workspace_id' => $ws, 'site_id' => $site, 'version' => 1, 'format' => 'recette.v2', 'moteur' => 'http', 'origine' => 'developpeur', 'auteur' => 'test', 'empreinte' => str_repeat('a', 64), 'definition' => json_encode([
        'format' => 'recette.v2', 'site' => $domaine, 'moteur' => 'http',
        'decouverte' => ['mode' => 'pagination', 'filtre_url' => '/fiche/\d+$', 'pagination' => ['modele' => "https://{$domaine}/liste?p={n}", 'max_pages' => 50, 'arret_si_vide' => true]],
        'fiche' => ['champs' => ['nom' => [['css' => 'h1']], 'telephone' => [['regex' => '0[1-9](?:[ .]?\d{2}){4}']]]],
        'controle' => ['champs_attendus' => ['nom', 'telephone'], 'seuil_casse_pct' => 50],
    ])]);
    DB::table('collecte_sites')->where('id', $site)->update(['statut' => 'actif']);

    return [$ws, $site];
}

/** @param  array<int, int|string>  $fiches  numéro de fiche (=> code HTTP ou numéro de téléphone si différent du défaut) */
function rpFauxSite(array $fiches, string $domaine = 'exemple.test', string $robots = '', array $codes = []): void
{
    Http::swap(new Factory);
    $liens = '';
    $faux = ["https://{$domaine}/robots.txt" => Http::response($robots, $robots === '' ? 404 : 200, ['Content-Type' => 'text/plain']), "https://{$domaine}/liste?p=2" => Http::response('', 200, ['Content-Type' => 'text/html'])];
    foreach ($fiches as $n) {
        $liens .= '<a href="/fiche/' . $n . '">f</a>';
        $faux["https://{$domaine}/fiche/{$n}"] = Http::response('<html><body><h1>Agent ' . $n . '</h1><p>04 00 00 00 ' . sprintf('%02d', $n) . '</p></body></html>', $codes[$n] ?? 200, ['Content-Type' => 'text/html']);
    }
    $faux["https://{$domaine}/liste?p=1"] = Http::response($liens, 200, ['Content-Type' => 'text/html']);
    Http::fake($faux);
}

/** Lance un passage (file synchrone) et rend sa ligne de journal, compteurs décodés. */
function rpPasser(string $ws, string $site, ?string $passageId = null): stdClass
{
    WorkspaceContext::set($ws);
    $avant = DB::table('collecte_passages')->where('site_id', $site)->pluck('id')->all();
    (new PassageRecetteJob($site, $passageId, 'ecran'))->pourEspace($ws)->handle();
    WorkspaceContext::set($ws);
    // Horloge SQL figée par la transaction de test : on reconnaît la ligne du passage à son identifiant, pas à sa date.
    $p = DB::table('collecte_passages')->where('site_id', $site)
        ->when($passageId !== null, fn ($q) => $q->where('id', $passageId), fn ($q) => $q->whereNotIn('id', $avant))->first();
    $p->c = json_decode($p->compteurs, true);

    return $p;
}

/** @return list<string> noms des fiches « plus sur le site » */
function rpAbsentes(): array
{
    return DB::table('commerciaux_collectes')->whereNotNull('absente_depuis')->orderBy('nom')->pluck('nom')->all();
}

it('passage complet : chaque fiche revue est datée, la fiche non revue est « plus sur le site » et garde ses données', function () {
    [$ws, $site] = rpSite();
    rpFauxSite([1, 2, 3, 4]);
    rpPasser($ws, $site);
    expect(DB::table('commerciaux_collectes_vues')->whereNotNull('vue_le')->count())->toBe(4)->and(rpAbsentes())->toBe([]);

    rpFauxSite([1, 2, 3]);
    $p = rpPasser($ws, $site);

    expect($p->issue)->toBe('reussi')->and($p->c['presence_complete'])->toBe(1)->and($p->c['disparues'])->toBe(1)
        ->and($p->c['mis_a_jour'])->toBe(3)
        ->and(rpAbsentes())->toBe(['Agent 4']);
    $f = DB::table('commerciaux_collectes')->where('nom', 'Agent 4')->first();
    expect($f->telephone)->toBe('+33400000004')->and($f->oppose_le)->toBeNull()->and($f->efface_le)->toBeNull()
        ->and(DB::table('commerciaux_collectes')->count())->toBe(4);
});

it('retour d\'une fiche : la marque est retirée et le compte rendu le dit', function () {
    [$ws, $site] = rpSite();
    rpFauxSite([1, 2, 3, 4]);
    rpPasser($ws, $site);
    rpFauxSite([1, 2, 3]);
    rpPasser($ws, $site);
    rpFauxSite([1, 2, 3, 4]);
    $p = rpPasser($ws, $site);

    expect($p->c['revenues'])->toBe(1)->and($p->c['disparues'])->toBe(0)->and(rpAbsentes())->toBe([]);
});

it('passage partiel (plafond), en erreur ou bloqué par robots.txt : personne n\'est marqué et le compte rendu le dit', function (string $cas) {
    [$ws, $site] = rpSite();
    rpFauxSite([1, 2, 3, 4]);
    rpPasser($ws, $site);

    match ($cas) {
        'plafond' => [DB::table('collecte_sites')->where('id', $site)->update(['plafond_passage' => 3]), rpFauxSite([1, 2, 3])],
        'erreur' => rpFauxSite([1, 2, 3], codes: [2 => 500]),
        'robots' => rpFauxSite([1, 2, 3], robots: "User-agent: *\nDisallow: /fiche/2"),
    };
    $p = rpPasser($ws, $site);

    expect($p->c['presence_complete'])->toBe(0)->and($p->motif_arret)->not->toBeNull()->and(rpAbsentes())->toBe([])
        ->and(DB::table('commerciaux_collectes_vues')->whereNotNull('disparue_le')->count())->toBe(0);
})->with(['plafond', 'erreur', 'robots']);

it('une page supprimée (404) encore listée est une disparition ; une liste coupée au maximum de pages n\'en prouve aucune', function () {
    [$ws, $site] = rpSite();
    rpFauxSite([1, 2, 3, 4]);
    rpPasser($ws, $site);
    rpFauxSite([1, 2, 3, 4], codes: [4 => 404]);
    expect(rpPasser($ws, $site)->c['disparues'])->toBe(1);

    $recette = json_decode((string) DB::table('collecte_recettes')->where('site_id', $site)->value('definition'), true);
    $recette['decouverte']['pagination']['max_pages'] = 1;
    DB::table('collecte_recettes')->insert(['id' => (string) Str::uuid(), 'workspace_id' => $ws, 'site_id' => $site, 'version' => 2, 'format' => 'recette.v2', 'moteur' => 'http', 'origine' => 'developpeur', 'auteur' => 'test', 'empreinte' => str_repeat('b', 64), 'definition' => json_encode($recette)]);
    rpFauxSite([1, 2]);
    $p = rpPasser($ws, $site);

    expect($p->motif_arret)->toBe('disparitions_non_marquees:max_pages')->and(rpAbsentes())->toBe(['Agent 4']);
});

it('chute anormale du nombre de fiches : personne n\'est marqué', function () {
    [$ws, $site] = rpSite();
    rpFauxSite(range(1, 10));
    rpPasser($ws, $site);
    rpFauxSite(range(1, 6));
    $p = rpPasser($ws, $site);

    expect($p->issue)->toBe('reussi')->and($p->c['chute_anormale'])->toBe(1)->and($p->c['disparues'])->toBe(0)
        ->and($p->motif_arret)->toBe('disparitions_non_marquees:chute_anormale')->and(rpAbsentes())->toBe([]);
});

it('même personne sur deux sites : « plus sur le site » seulement quand aucun des deux ne la montre', function () {
    [$ws, $a] = rpSite('exemple.test');
    [, $b] = rpSite('autre.exemple.test', $ws);
    rpFauxSite([1, 2, 3, 4], 'exemple.test');
    rpPasser($ws, $a);
    rpFauxSite([4, 5, 6, 7], 'autre.exemple.test');
    rpPasser($ws, $b);
    expect(DB::table('commerciaux_collectes')->count())->toBe(7);

    rpFauxSite([1, 2, 3], 'exemple.test');
    rpPasser($ws, $a);
    expect(rpAbsentes())->toBe([]);

    rpFauxSite([5, 6, 7], 'autre.exemple.test');
    rpPasser($ws, $b);
    expect(rpAbsentes())->toBe(['Agent 4']);
});

it('rejeu du même passage : rien ne change ; une fiche opposée reste écartée et n\'est pas touchée', function () {
    [$ws, $site] = rpSite();
    rpFauxSite([1, 2, 3, 4]);
    rpPasser($ws, $site);
    DB::table('commerciaux_collectes')->where('nom', 'Agent 3')->update(['oppose_le' => now()]);
    rpFauxSite([1, 2]);
    $p = rpPasser($ws, $site);
    $avant = DB::table('commerciaux_collectes_vues')->orderBy('commercial_id')->get()->toJson();
    expect(rpAbsentes())->toBe(['Agent 4']);

    rpFauxSite([1]);
    rpPasser($ws, $site, $p->id); // passage déjà clos : aucun marquage

    expect(rpAbsentes())->toBe(['Agent 4'])
        ->and(DB::table('commerciaux_collectes_vues')->whereNotNull('disparue_le')->count())->toBe(1)
        ->and(DB::table('commerciaux_collectes_vues')->orderBy('commercial_id')->count())->toBe(count(json_decode($avant)))
        ->and(DB::table('commerciaux_collectes')->where('nom', 'Agent 3')->value('absente_depuis'))->toBeNull();
});

it('cloisonnement : un passage ne marque ni ne lit rien dans un autre espace', function () {
    [$ws1, $s1] = rpSite('exemple.test');
    rpFauxSite([1, 2, 3, 4]);
    rpPasser($ws1, $s1);
    [$ws2, $s2] = rpSite('exemple.test');
    rpFauxSite([1, 2, 3, 4]);
    rpPasser($ws2, $s2);
    rpFauxSite([1, 2, 3]);
    rpPasser($ws2, $s2);

    expect(DB::table('commerciaux_collectes')->where('workspace_id', $ws2)->whereNotNull('absente_depuis')->count())->toBe(1)
        ->and(DB::table('commerciaux_collectes')->where('workspace_id', $ws1)->whereNotNull('absente_depuis')->count())->toBe(0)
        ->and(DB::table('commerciaux_collectes_vues')->where('workspace_id', $ws1)->whereNotNull('disparue_le')->count())->toBe(0);
});

it('planification du re-passage : éteinte par défaut, un seul serveur, sans chevauchement', function () {
    expect(config('collecte.repassage_planifie'))->toBeFalse();
    $e = collect(app(Schedule::class)->events())->first(fn ($e) => $e->description === 'collecte-sites-repassage');
    expect($e)->not->toBeNull()->and($e->onOneServer)->toBeTrue()->and($e->withoutOverlapping)->toBeTrue()
        ->and($e->filtersPass(app()))->toBeFalse();
});

it('API : filtre « plus sur le site » dans la liste, dates sur la fiche', function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    [$ws, $site] = rpSite();
    rpFauxSite([1, 2, 3, 4]);
    rpPasser($ws, $site);
    rpFauxSite([1, 2, 3]);
    rpPasser($ws, $site);
    $u = User::create([
        'id' => (string) Str::uuid(), 'email' => 'u-' . Str::random(8) . '@exemple.test', 'name' => 'Compte test',
        'password_hash' => password_hash('MotDePasseDeTest2026!', PASSWORD_BCRYPT, ['cost' => 4]),
        'current_workspace_id' => $ws, 'first_login_completed_at' => now(),
    ]);
    DB::table('user_workspaces')->insert(['user_id' => $u->id, 'workspace_id' => $ws, 'role_slug' => 'viewer']);
    setPermissionsTeamId($ws);
    $u->assignRole('viewer');
    Sanctum::actingAs($u);

    $absentes = $this->getJson('/api/v1/prospects-apporteurs?presence=absent')->assertOk();
    expect($absentes->json('total'))->toBe(1)->and($absentes->json('data.0.nom'))->toBe('Agent 4')
        ->and($this->getJson('/api/v1/prospects-apporteurs?presence=present')->json('total'))->toBe(3);
    $fiche = $this->getJson('/api/v1/prospects-apporteurs/' . $absentes->json('data.0.id'))->assertOk();
    expect($fiche->json('data.derniere_vue_le'))->not->toBeNull()->and($fiche->json('data.absente_depuis'))->not->toBeNull();
});
