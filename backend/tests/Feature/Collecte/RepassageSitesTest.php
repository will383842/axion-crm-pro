<?php

/*
 * V3-10 — re-passage des sites collectés : dernière vue, « plus sur le site », retour, passages incomplets, chute anormale,
 * rejeu, cloisonnement. Site factice local (`Http::fake`, domaine d'exemple), fiches et numéros inventés.
 */

use App\Crm\Collecte\Moteur\LecturesDuJour;
use App\Crm\Collecte\Moteur\Rythme;
use App\Crm\Collecte\ReglagesSite;
use App\Jobs\EssaiRecetteJob;
use App\Jobs\PassageRecetteJob;
use App\Models\User;
use App\Support\WorkspaceContext;
use Cron\CronExpression;
use Database\Seeders\PermissionsAndRolesSeeder;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    Carbon::setTestNow('2026-12-16 10:00:00'); // dans la plage horaire par défaut du site (09:00-19:00, Paris)
    Sleep::fake(); // attente entre deux requêtes notée au lieu d'être dormie ; vraie attente : TransportRythmeTest
    config(['collecte.sites_reel_enabled' => true, 'crm.provenance_tiers.cle_empreinte_telephone' => str_repeat('k', 40)]);
});

afterEach(fn () => Carbon::setTestNow());

/** @return array{0: string, 1: string} [espace, site actif avec sa recette] */
function rpSite(string $domaine = 'exemple.test', ?string $ws = null): array
{
    if ($ws === null) {
        $ws = (string) Str::uuid();
        DB::table('workspaces')->insert(['id' => $ws, 'name' => 'Rp', 'slug' => 'rp-' . substr($ws, 0, 8), 'created_at' => now(), 'updated_at' => now()]);
    }
    WorkspaceContext::set($ws);
    $site = (string) Str::uuid();
    DB::table('collecte_sites')->insert(['id' => $site, 'workspace_id' => $ws, 'domaine' => $domaine, 'statut' => 'essai', 'delai_ms' => 1000, 'concurrence' => 2]);
    DB::table('collecte_recettes')->insert(['id' => (string) Str::uuid(), 'workspace_id' => $ws, 'site_id' => $site, 'version' => 1, 'format' => 'recette.v2', 'moteur' => 'http', 'origine' => 'developpeur', 'auteur' => 'test', 'empreinte' => str_repeat('a', 64), 'definition' => json_encode([
        'format' => 'recette.v2', 'site' => $domaine, 'moteur' => 'http',
        'decouverte' => ['mode' => 'pagination', 'filtre_url' => '/fiche/\d+$', 'pagination' => ['modele' => "https://{$domaine}/liste?p={n}", 'max_pages' => 50, 'arret_si_vide' => true]],
        'fiche' => ['champs' => ['nom' => [['css' => 'h1']], 'telephone' => [['regex' => '0[1-9](?:[ .]?\d{2}){4}']]]],
        'controle' => ['champs_attendus' => ['nom', 'telephone'], 'seuil_casse_pct' => 50],
    ])]);
    DB::table('collecte_sites')->where('id', $site)->update(['statut' => 'actif']);

    return [$ws, $site];
}

/**
 * Les fiches non listées répondent 404, sauf réponse donnée dans `$pages` (chemin => réponse), qui l'emporte sur tout le reste.
 *
 * @param  list<int>  $fiches  numéros des fiches listées en page 1
 * @param  array<int, int>  $codes  numéro de fiche listée => code HTTP
 * @param  array<string, mixed>  $pages
 */
function rpFauxSite(array $fiches, string $domaine = 'exemple.test', string $robots = '', array $codes = [], array $pages = []): void
{
    Http::swap(new Factory);
    $liens = '';
    $faux = ["https://{$domaine}/robots.txt" => Http::response($robots, $robots === '' ? 404 : 200, ['Content-Type' => 'text/plain']), "https://{$domaine}/liste?p=2" => Http::response('', 200, ['Content-Type' => 'text/html'])];
    foreach ($fiches as $n) {
        $liens .= '<a href="/fiche/' . $n . '">f</a>';
        $faux["https://{$domaine}/fiche/{$n}"] = rpPage($n, $codes[$n] ?? 200);
    }
    $faux["https://{$domaine}/liste?p=1"] = Http::response($liens, 200, ['Content-Type' => 'text/html']);
    foreach ($pages as $chemin => $reponse) {
        $faux["https://{$domaine}{$chemin}"] = $reponse;
    }
    Http::fake($faux + ["https://{$domaine}/*" => Http::response('', 404, ['Content-Type' => 'text/html'])]);
}

function rpPage(int $n, int $code = 200): PromiseInterface
{
    return Http::response('<html><body><h1>Agent ' . $n . '</h1><p>04 00 00 00 ' . sprintf('%02d', $n) . '</p></body></html>', $code, ['Content-Type' => 'text/html']);
}

/** Nombre de requêtes reçues par le site factice pour ce chemin (depuis le dernier `rpFauxSite`). */
function rpLectures(string $chemin): int
{
    return Http::recorded(fn ($requete) => str_ends_with($requete->url(), $chemin))->count();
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
    Sleep::assertSequence(array_fill(0, 6, Sleep::for(1000)->milliseconds())); // politesse : 2 passages de 7 requêtes, par fenêtres de 2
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
    expect(rpPasser($ws, $site)->c['disparues'])->toBe(1)->and(rpLectures('/fiche/4'))->toBe(1);

    $recette = json_decode((string) DB::table('collecte_recettes')->where('site_id', $site)->value('definition'), true);
    $recette['decouverte']['pagination']['max_pages'] = 1;
    DB::table('collecte_recettes')->insert(['id' => (string) Str::uuid(), 'workspace_id' => $ws, 'site_id' => $site, 'version' => 2, 'format' => 'recette.v2', 'moteur' => 'http', 'origine' => 'developpeur', 'auteur' => 'test', 'empreinte' => str_repeat('b', 64), 'definition' => json_encode($recette)]);
    rpFauxSite([1, 2]);
    $p = rpPasser($ws, $site);

    expect($p->motif_arret)->toBe('disparitions_non_marquees:max_pages')->and(rpAbsentes())->toBe(['Agent 4']);
});

it('liste coupée en page 2 alors que les fiches répondent encore : personne n\'est marqué', function (Closure $page2) {
    [$ws, $site] = rpSite();
    rpFauxSite(range(1, 7), pages: ['/liste?p=2' => Http::response('<a href="/fiche/8">f</a><a href="/fiche/9">f</a><a href="/fiche/10">f</a>', 200, ['Content-Type' => 'text/html'])]
        + ['/fiche/8' => rpPage(8), '/fiche/9' => rpPage(9), '/fiche/10' => rpPage(10)]);
    rpPasser($ws, $site);
    expect(DB::table('commerciaux_collectes')->count())->toBe(10);

    rpFauxSite(range(1, 7), pages: ['/liste?p=2' => $page2(), '/fiche/8' => rpPage(8), '/fiche/9' => rpPage(9), '/fiche/10' => rpPage(10)]);
    $p = rpPasser($ws, $site);

    expect(rpAbsentes())->toBe([])->and($p->issue)->toBe('reussi')->and($p->c['disparues'])->toBe(0)->and($p->c['relues'])->toBe(3)
        ->and(DB::table('commerciaux_collectes_vues')->whereNotNull('disparue_le')->count())->toBe(0);
})->with([
    '200 « Maintenance en cours »' => [fn () => Http::response('<p>Maintenance en cours</p>', 200, ['Content-Type' => 'text/html'])],
    '200 vide' => [fn () => Http::response('', 200, ['Content-Type' => 'text/html'])],
    '302 vers la page 1' => [fn () => Http::response('', 302, ['Location' => 'https://exemple.test/liste?p=1'])],
    '404' => [fn () => Http::response('', 404)],
]);

it('relecture d\'une fiche manquante : 404 ou 410 la marque, 200 non', function (int $code, array $absentes) {
    [$ws, $site] = rpSite();
    rpFauxSite([1, 2, 3, 4]);
    rpPasser($ws, $site);
    rpFauxSite([1, 2, 3], pages: ['/fiche/4' => rpPage(4, $code)]);
    $p = rpPasser($ws, $site);

    expect(rpAbsentes())->toBe($absentes)->and($p->c['presence_complete'])->toBe(1)->and($p->motif_arret)->toBeNull()
        ->and($p->c['disparues'])->toBe(count($absentes))->and($p->c['relues'])->toBe(1)->and(rpLectures('/fiche/4'))->toBe(1)
        ->and($p->c['requetes'])->toBe(6); // 2 pages de liste, 3 fiches, 1 relecture
})->with(['404' => [404, ['Agent 4']], '410' => [410, ['Agent 4']], '200' => [200, []]]);

it('relecture sans réponse claire : passage incomplet, personne n\'est marqué, pas même la fiche en 404', function (Closure $reponse, string $motif) {
    [$ws, $site] = rpSite();
    rpFauxSite(range(1, 7));
    rpPasser($ws, $site);
    rpFauxSite(range(1, 5), pages: ['/fiche/7' => $reponse()]); // la fiche 6 répond 404
    $p = rpPasser($ws, $site);

    expect(rpAbsentes())->toBe([])->and($p->issue)->toBe('reussi')->and($p->c['presence_complete'])->toBe(0)
        ->and($p->motif_arret)->toBe('disparitions_non_marquees:relecture_' . $motif)
        ->and(DB::table('commerciaux_collectes_vues')->whereNotNull('disparue_le')->count())->toBe(0);
})->with([
    '500' => [fn () => Http::response('', 500), 'page_illisible'],
    '403' => [fn () => Http::response('', 403), 'http_403'],
    'redirection vers une page qui répond' => [fn () => Http::response('', 302, ['Location' => 'https://exemple.test/fiche/1']), 'redirection'],
    'redirection vers une page absente' => [fn () => Http::response('', 301, ['Location' => 'https://exemple.test/introuvable']), 'redirection'],
]);

it('relecture : une simple barre finale ajoutée par le site n\'est pas une autre page', function () {
    [$ws, $site] = rpSite();
    rpFauxSite([1, 2, 3, 4]);
    rpPasser($ws, $site);
    rpFauxSite([1, 2, 3], pages: ['/fiche/4' => Http::response('', 301, ['Location' => 'https://exemple.test/fiche/4/'])]);

    expect(rpPasser($ws, $site)->c['disparues'])->toBe(1)->and(rpAbsentes())->toBe(['Agent 4']);
});

it('relecture d\'une fiche à deux pages : marquée seulement quand les deux sont supprimées', function () {
    [$ws, $site] = rpSite();
    rpFauxSite([1, 2, 3, 4, 40], pages: ['/fiche/40' => rpPage(4)]);
    rpPasser($ws, $site);
    expect(DB::table('commerciaux_collectes')->count())->toBe(4);

    rpFauxSite([1, 2, 3], pages: ['/fiche/40' => rpPage(4)]);
    expect(rpPasser($ws, $site)->c['disparues'])->toBe(0)->and(rpAbsentes())->toBe([]);
    rpFauxSite([1, 2, 3]);
    expect(rpPasser($ws, $site)->c['disparues'])->toBe(1)->and(rpAbsentes())->toBe(['Agent 4']);
});

it('budget épuisé pendant la relecture : passage incomplet, personne n\'est marqué', function () {
    [$ws, $site] = rpSite();
    rpFauxSite(range(1, 7));
    rpPasser($ws, $site);
    DB::table('collecte_sites')->where('id', $site)->update(['plafond_passage' => 9]); // robots, 2 listes, 5 fiches : reste 1 relecture sur 2
    rpFauxSite(range(1, 5));
    $p = rpPasser($ws, $site);

    expect(rpAbsentes())->toBe([])->and($p->c['relues'])->toBe(1)->and($p->c['presence_complete'])->toBe(0)
        ->and($p->motif_arret)->toBe('disparitions_non_marquees:relecture_plafond_passage');
});

it('passage arrêté à l\'écran pendant la relecture : personne n\'est marqué', function () {
    [$ws, $site] = rpSite();
    rpFauxSite([1, 2, 3, 4]);
    rpPasser($ws, $site);
    rpFauxSite([1, 2, 3], pages: ['/fiche/4' => function () {
        DB::table('collecte_passages')->where('issue', 'en_cours')->update(['issue' => 'arrete_manuel']);

        return Http::response('', 404);
    }]);

    expect(rpPasser($ws, $site)->issue)->toBe('arrete_manuel')->and(rpAbsentes())->toBe([]);
});

it('page listée sans coordonnée lisible : la fiche n\'est pas marquée ; liste en 500 : aucune relecture', function () {
    [$ws, $site] = rpSite();
    rpFauxSite([1, 2, 3, 4]);
    rpPasser($ws, $site);
    rpFauxSite([1, 2, 3, 4], pages: ['/fiche/4' => Http::response('<p>Page en travaux</p>', 200, ['Content-Type' => 'text/html'])]);
    $p = rpPasser($ws, $site);
    expect($p->c['presence_complete'])->toBe(1)->and($p->c['disparues'])->toBe(0)->and(rpAbsentes())->toBe([])->and(rpLectures('/fiche/4'))->toBe(1);

    rpFauxSite([1, 2, 3], pages: ['/liste?p=2' => Http::response('', 500)]);
    expect(rpPasser($ws, $site)->motif_arret)->toBe('disparitions_non_marquees:page_illisible')->and(rpAbsentes())->toBe([])->and(rpLectures('/fiche/4'))->toBe(0);
});

it('site refait : toutes les fiches connues manquent (au moins 2), personne n\'est marqué et rien n\'est relu', function () {
    [$ws, $site] = rpSite();
    rpFauxSite([1, 2]);
    rpPasser($ws, $site);
    rpFauxSite([3, 4]);
    $p = rpPasser($ws, $site);

    expect($p->motif_arret)->toBe('disparitions_non_marquees:chute_anormale')->and(rpAbsentes())->toBe([])->and(rpLectures('/fiche/1'))->toBe(0);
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

it('rejeu d\'un ancien passage clos : la fiche revue depuis et absente cette fois n\'est ni relue ni marquée', function () {
    [$ws, $site] = rpSite();
    rpFauxSite([1, 2, 3, 4]);
    $ancien = rpPasser($ws, $site);
    rpPasser($ws, $site);
    rpFauxSite([1, 2, 3]);
    rpPasser($ws, $site, $ancien->id);

    expect(rpAbsentes())->toBe([])->and(rpLectures('/fiche/4'))->toBe(0);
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

/** Les deux passages planifiés de la collecte, et l'interrupteur de chacun. */
dataset('passages planifiés', [
    'passage quotidien' => ['collecte-sites-passages', 'collecte.sites_planifiee'],
    're-passage hebdomadaire' => ['collecte-sites-repassage', 'collecte.repassage_planifie'],
]);

function rpTache(string $nom): Event
{
    $e = collect(app(Schedule::class)->events())->first(fn ($e) => $e->description === $nom);
    expect($e)->toBeInstanceOf(Event::class);

    return $e;
}

/** Prochain départ de la tâche après `$apres`, lu dans son horaire et son fuseau réels. */
function rpProchainDepart(Event $e, DateTimeInterface $apres): Carbon
{
    return Carbon::instance((new CronExpression($e->expression))->getNextRunDate($apres, 0, false, (string) ($e->timezone instanceof DateTimeZone ? $e->timezone->getName() : $e->timezone)));
}

it('horaire : pendant un an, chaque jour ouvert d\'un site a au moins un départ planifié dans sa plage', function (string $nom) {
    [, $defaut] = rpSite(); // plage et jours non renseignés : ce sont les valeurs par défaut de la base
    $reglages = EssaiRecetteJob::reglagesDuRythme(DB::table('collecte_sites')->where('id', $defaut)->first());
    expect($reglages)->toMatchArray(['debut_min' => 9 * 60, 'fin_min' => 19 * 60, 'jours' => [1, 2, 3, 4, 5]]);
    $sites = [
        'par défaut' => $reglages,
        'sans 10:00, fermé le lundi' => ['debut_min' => 14 * 60, 'fin_min' => 16 * 60, 'jours' => [2, 4]] + $reglages,
        'nuit et week-end' => ['debut_min' => 0, 'fin_min' => 5 * 60, 'jours' => [6, 7]] + $reglages,
    ];
    // Plages courtes : acceptées par la validation, elles sont servies ; refusées, elles ne le seraient jamais.
    $courtes = ['09:59-10:01' => true, '09:15-10:01' => true, '09:15-09:45' => false, '09:15-10:00' => false];
    foreach ($courtes as $plage => $acceptee) {
        expect(ReglagesSite::valider(['plage_horaire' => $plage]) === [])->toBe($acceptee, $plage);
        $sites[$plage] = EssaiRecetteJob::reglagesDuRythme((object) ['delai_ms' => 1000, 'concurrence' => 1, 'plage_horaire' => $plage, 'jours' => '{1,2,3,4,5}', 'plafond_jour' => null]);
    }
    $e = rpTache($nom);

    $servis = array_fill_keys(array_keys($sites), []);
    $attendus = $servis;
    $depart = rpProchainDepart($e, Carbon::parse('2026-12-31 23:59:00', 'Europe/Paris'));
    for (; $depart->year === 2027; $depart = rpProchainDepart($e, $depart)) {
        Carbon::setTestNow($depart);
        foreach ($sites as $cas => $r) {
            in_array($depart->dayOfWeekIso, $r['jours'], true) && $attendus[$cas][$depart->format('Y-m-d')] = true;
            (new Rythme($r))->peutDemander() && $servis[$cas][$depart->format('Y-m-d')] = true;
        }
    }

    foreach (array_keys($courtes, false, true) as $refusee) {
        expect($servis[$refusee])->toBe([]);
        unset($servis[$refusee], $attendus[$refusee]);
    }
    expect(count($attendus['par défaut']))->toBe(261)->and(array_map(fn (array $j): array => array_keys($j), $servis) === array_map(fn (array $j): array => array_keys($j), $attendus))->toBeTrue();
})->with('passages planifiés');

/** Joue la tâche `$nom` à chacun de ses départs entre deux instants (heure de Paris) ; rend les départs où le site a été lu. */
function rpDerouler(string $nom, string $ws, string $site, string $de, string $a): array
{
    $e = rpTache($nom);
    $lus = [];
    $fin = Carbon::parse($a, 'Europe/Paris');
    for ($d = rpProchainDepart($e, Carbon::parse($de, 'Europe/Paris')); $d <= $fin; $d = rpProchainDepart($e, $d)) {
        Carbon::setTestNow($d);
        rpFauxSite([1, 2]);
        WorkspaceContext::clear();
        $e->run(app());
        rpLectures('/liste?p=1') > 0 && $lus[] = $d->format('D H:i');
    }
    WorkspaceContext::set($ws);
    expect(DB::table('collecte_passages')->where('site_id', $site)->where('declencheur', 'planifie')->pluck('issue')->unique()->all())->toBe($lus === [] ? [] : ['reussi']);

    return $lus;
}

it('un site fermé à 10:00 et le lundi est servi à sa première heure ouverte, une seule fois par jour (ou par semaine)', function (string $nom, string $interrupteur) {
    [$ws, $site] = rpSite();
    rpFauxSite([1, 2]);
    rpPasser($ws, $site);
    DB::table('collecte_sites')->where('id', $site)->update(['plage_horaire' => '13:30-17:00', 'jours' => '{2,4}']);
    config([$interrupteur => true]);

    expect(rpDerouler($nom, $ws, $site, '2027-01-03 23:30', '2027-01-10 23:30'))
        ->toBe($nom === 'collecte-sites-passages' ? ['Tue 14:00', 'Thu 14:00'] : ['Tue 14:00']);
})->with('passages planifiés');

it('le « jour » d\'un site est celui de Paris : une plage qui commence à minuit ne donne pas deux passages', function () {
    [$ws, $site] = rpSite();
    DB::table('collecte_sites')->where('id', $site)->update(['plage_horaire' => '00:00-06:00', 'jours' => '{1,2}']);
    config(['collecte.sites_planifiee' => true]);

    expect(rpDerouler('collecte-sites-passages', $ws, $site, '2027-01-03 23:30', '2027-01-05 23:30'))->toBe(['Mon 00:00', 'Tue 00:00']);
});

it('un lancement hors plage ne consomme pas la clé du jour : le suivant sert le site, le troisième ne refait rien', function () {
    [$ws, $site] = rpSite();
    $lancer = function (string $heure) use ($ws, $site): int {
        Carbon::setTestNow(Carbon::parse('2026-12-16 ' . $heure, 'Europe/Paris'));
        rpFauxSite([1, 2]);
        (new PassageRecetteJob($site))->pourEspace($ws)->handle();
        WorkspaceContext::set($ws);

        return rpLectures('/liste?p=1');
    };

    expect($lancer('08:00'))->toBe(0)->and(DB::table('collecte_passages')->count())->toBe(0)
        ->and($lancer('09:00'))->toBe(1)
        ->and($lancer('10:00'))->toBe(0)
        ->and(DB::table('collecte_passages')->where('site_id', $site)->sole()->issue)->toBe('reussi');
});

it('une recette publiée dans la journée ne donne pas un second passage ; un refus avant lecture ne prive pas du passage', function () {
    [$ws, $site] = rpSite();
    $lancer = function () use ($ws, $site): int {
        rpFauxSite([1, 2]);
        (new PassageRecetteJob($site))->pourEspace($ws)->handle();
        WorkspaceContext::set($ws);

        return rpLectures('/liste?p=1');
    };
    config(['collecte.sites_reel_enabled' => false]);
    expect($lancer() + $lancer())->toBe(0)
        ->and(DB::table('collecte_passages')->where('site_id', $site)->sole()->motif_arret)->toBe('interrupteur_ferme'); // tracé une fois par jour
    config(['collecte.sites_reel_enabled' => true]);
    expect($lancer())->toBe(1);

    $v1 = (array) DB::table('collecte_recettes')->where('site_id', $site)->first();
    DB::table('collecte_recettes')->insert(['id' => (string) Str::uuid(), 'version' => 2, 'empreinte' => str_repeat('b', 64)] + $v1);
    expect($lancer())->toBe(0);
});

/** Joue la tâche `$nom` une fois à cette heure de Paris ; rend le nombre de lectures de la liste du site. */
function rpDepart(string $nom, string $ws, string $heure): int
{
    Carbon::setTestNow(Carbon::parse($heure, 'Europe/Paris'));
    rpFauxSite([1, 2]);
    WorkspaceContext::clear();
    rpTache($nom)->run(app());
    WorkspaceContext::set($ws);

    return rpLectures('/liste?p=1');
}

it('site déjà en lecture à l\'heure du départ : la clé est rendue, l\'heure suivante sert le site, une seule fois', function (string $nom, string $interrupteur) {
    [$ws, $site] = rpSite();
    rpFauxSite([1, 2]);
    rpPasser($ws, $site); // le re-passage ne vise que les sites déjà collectés
    config([$interrupteur => true]);

    expect(LecturesDuJour::sous($site, fn (): int => rpDepart($nom, $ws, '2026-12-16 10:00')))->toBe(0);
    $p = DB::table('collecte_passages')->where('site_id', $site)->where('declencheur', 'planifie')->sole(); // la ligne reste, tracée
    expect($p->issue)->toBe('arrete_manuel')->and($p->motif_arret)->toBe('lecture_en_cours')->and($p->dedup_key)->toBeNull()->and($p->fin_le)->not->toBeNull()
        ->and(DB::table('collecte_passages')->where('site_id', $site)->whereIn('issue', ['en_cours', 'pause'])->count())->toBe(0) // rien d'ouvert : lancement manuel possible
        ->and(rpDepart($nom, $ws, '2026-12-16 11:00'))->toBe(1)
        ->and(rpDepart($nom, $ws, '2026-12-16 12:00'))->toBe(0)
        ->and(rpDepart($nom, $ws, '2026-12-17 10:00'))->toBe($nom === 'collecte-sites-passages' ? 1 : 0);
})->with('passages planifiés');

it('site déjà en lecture : un passage lancé à l\'écran, repris ou non planifié, garde « pause »', function () {
    [$ws, $site] = rpSite();
    rpFauxSite([1, 2]);
    $p = LecturesDuJour::sous($site, fn (): stdClass => rpPasser($ws, $site));
    expect($p->issue)->toBe('pause')->and($p->motif_arret)->toBe('lecture_en_cours');

    DB::table('collecte_passages')->where('id', $p->id)->update(['issue' => 'en_cours', 'declencheur' => 'planifie', 'dedup_key' => 'passage:essai:20261216', 'fin_le' => null]);
    LecturesDuJour::sous($site, fn () => (new PassageRecetteJob($site, $p->id))->pourEspace($ws)->handle());
    WorkspaceContext::set($ws);
    $repris = DB::table('collecte_passages')->where('id', $p->id)->sole();
    expect($repris->issue)->toBe('pause')->and($repris->dedup_key)->toBe('passage:essai:20261216');
});

it('re-passage en retard dans la file : la semaine est revérifiée au moment de lire, pas seulement le jour', function () {
    [$ws, $site] = rpSite();
    rpFauxSite([1, 2]);
    rpPasser($ws, $site);
    config(['collecte.repassage_planifie' => true]);
    Queue::fake();
    rpDepart('collecte-sites-repassage', $ws, '2027-01-04 10:00'); // lundi : file arrêtée, deux départs en attente
    rpDepart('collecte-sites-repassage', $ws, '2027-01-04 11:00');
    $jobs = Queue::pushed(PassageRecetteJob::class)->map(fn (PassageRecetteJob $j): PassageRecetteJob => unserialize(serialize($j)));
    expect($jobs)->toHaveCount(2);

    $jouer = function (PassageRecetteJob $j, string $heure) use ($ws): int {
        Carbon::setTestNow(Carbon::parse($heure, 'Europe/Paris'));
        rpFauxSite([1, 2]);
        $j->handle();
        WorkspaceContext::set($ws);

        return rpLectures('/liste?p=1');
    };
    expect($jouer($jobs[0], '2027-01-04 18:00'))->toBe(1)
        ->and($jouer($jobs[1], '2027-01-05 09:00'))->toBe(0)
        ->and($jouer((new PassageRecetteJob($site))->pourEspace($ws), '2027-01-05 10:00'))->toBe(1) // le passage quotidien, lui, reste au jour
        ->and($jouer($jobs[1], '2027-01-11 09:00'))->toBe(1); // nouvelle semaine
});

it('plafond du jour : compté sur le jour de Paris, comme la clé, sans jamais le dépasser', function () {
    [$ws, $site] = rpSite();
    $passage = fn (string $debut, int $n) => DB::table('collecte_passages')->insert(['id' => (string) Str::uuid(), 'workspace_id' => $ws, 'systeme' => 'sites', 'site_id' => $site, 'mode' => 'reel', 'declencheur' => 'ecran',
        'debut_le' => Carbon::parse($debut, 'Europe/Paris')->toIso8601String(), 'fin_le' => Carbon::parse($debut, 'Europe/Paris')->toIso8601String(), 'issue' => 'reussi', 'compteurs' => json_encode(['requetes' => $n])]);
    $passage('2027-01-03 23:59', 100); // la veille à Paris
    $passage('2027-01-04 00:10', 7); // encore la veille en UTC
    Carbon::setTestNow(Carbon::parse('2027-01-03 23:50', 'Europe/Paris'));
    LecturesDuJour::compter($site, 50);
    Carbon::setTestNow(Carbon::parse('2027-01-04 00:20', 'Europe/Paris'));
    LecturesDuJour::compter($site, 2);

    expect(LecturesDuJour::faits($ws, $site))->toBe(9);
    Carbon::setTestNow(Carbon::parse('2027-01-04 05:00', 'Europe/Paris')); // après minuit UTC : même jour, même compte
    expect(LecturesDuJour::faits($ws, $site))->toBe(9);

    DB::table('collecte_sites')->where('id', $site)->update(['plage_horaire' => '00:00-06:00', 'plafond_jour' => 9]);
    rpFauxSite([1, 2]);
    $p = rpPasser($ws, $site);
    expect($p->issue)->toBe('pause')->and($p->motif_arret)->toBe('plafond_jour')->and(rpLectures('/liste?p=1'))->toBe(0);
});

it('plage déjà enregistrée sans heure pile : jamais servie, avertissement au journal une fois par jour', function (string $nom, string $interrupteur) {
    [$ws, $site] = rpSite();
    rpFauxSite([1, 2]);
    rpPasser($ws, $site);
    DB::table('collecte_sites')->where('id', $site)->update(['plage_horaire' => '09:15-09:45']);
    config([$interrupteur => true]);
    Log::spy();

    foreach (['2026-12-16 09:00', '2026-12-16 10:00', '2026-12-17 10:00'] as $heure) {
        expect(rpDepart($nom, $ws, $heure))->toBe(0);
    }
    Log::shouldHaveReceived('warning')->withArgs(fn (string $m, array $c): bool => str_contains($m, 'aucune heure pile') && $c === ['site_id' => $site, 'plage_horaire' => '09:15-09:45'])->twice();
})->with('passages planifiés');

it('lancements concurrents, en processus réels sous le rôle applicatif, verrou Redis réel : un seul passage', function (array $modes) {
    $proprio = DB::connection('pgsql_owner'); // hors de la transaction du test : les processus doivent voir les données
    $defaut = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_owner');
    try {
        [$ws, $site] = rpSite();
    } finally {
        DB::setDefaultConnection($defaut);
    }
    try {
        $depart = sprintf('%.4F', microtime(true) + 3);
        foreach ($modes as $i => $mode) {
            $procs[$i] = proc_open(
                [PHP_BINARY, base_path('tests/Support/passage-planifie-concurrent.php'), $ws, $site, '2026-12-16 10:00:00', $depart, $mode],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $tubes[$i],
                null,
                ['CACHE_STORE' => 'redis'] + getenv(),
            );
        }
        $requetes = [];
        foreach ($procs as $i => $p) {
            $requetes[] = (int) stream_get_contents($tubes[$i][1]);
            $erreur = stream_get_contents($tubes[$i][2]);
            expect(proc_close($p))->toBe(0, (string) $erreur);
        }
        sort($requetes);

        expect(array_pop($requetes))->toBeGreaterThan(0)->and(array_sum($requetes))->toBe(0)
            ->and($proprio->table('collecte_passages')->where('site_id', $site)->count())->toBe(1);
    } finally {
        // Base jetable : le journal refuse tout DELETE, on lève ses déclencheurs le temps de rendre la base vide.
        $proprio->transaction(function () use ($proprio, $ws): void {
            $proprio->statement('SET LOCAL session_replication_role = replica');
            foreach (['collecte_passages', 'collecte_recettes', 'collecte_sites'] as $table) {
                $proprio->table($table)->where('workspace_id', $ws)->delete();
            }
            $proprio->table('workspaces')->where('id', $ws)->delete();
        });
    }
})->with([
    'deux passages quotidiens' => [['passage', 'passage']],
    'les deux interrupteurs allumés, en double' => [['passage', 'repassage', 'passage', 'repassage']],
]);

it('horaire : lancé à son heure par le planificateur, le passage lit le site au lieu de s\'arrêter sur « hors_plage »', function (string $nom, string $interrupteur) {
    [$ws, $site] = rpSite();
    rpFauxSite([1, 2]);
    rpPasser($ws, $site); // le re-passage ne vise que les sites déjà collectés
    $e = rpTache($nom);
    expect($e->filtersPass(app()))->toBeFalse(); // éteint par défaut
    config([$interrupteur => true]);
    expect($e->filtersPass(app()))->toBeTrue();

    Carbon::setTestNow(rpProchainDepart($e, now()));
    WorkspaceContext::clear();
    $e->run(app());

    WorkspaceContext::set($ws);
    $p = DB::table('collecte_passages')->where('site_id', $site)->where('declencheur', 'planifie')->sole();
    expect($p->motif_arret)->toBeNull()->and($p->issue)->toBe('reussi')
        ->and(json_decode($p->compteurs, true)['fiches'])->toBe(2);
})->with('passages planifiés');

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
