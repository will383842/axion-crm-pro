<?php

/*
 * Avant l'allumage des collectes programmées : une tâche encore en cours n'est jamais relancée par la file, une heure de départ
 * fausse ne repousse pas les zones, un espace fermé n'est pas collecté. Données fictives, aucun appel externe.
 */

use App\Crm\Collecte\Moteur\LecturesDuJour;
use App\Crm\Scraping\EtapesCollecte;
use App\Jobs\LaunchZoneScrapingJob;
use App\Jobs\PassageRecetteJob;
use App\Models\ScrapingCampaign;
use App\Models\User;
use App\Support\WorkspaceContext;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Connectors\RedisConnector;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo('2026-12-16 10:00:00');
    config(['collecte.sites_reel_enabled' => true]);
});

/** @param  array<string, mixed>  $plus */
function uscEspace(array $plus = []): string
{
    $id = (string) Str::uuid();
    DB::table('workspaces')->insert($plus + ['id' => $id, 'name' => 'Usc', 'slug' => 'usc-' . substr($id, 0, 8), 'created_at' => now(), 'updated_at' => now()]);
    WorkspaceContext::set($id);

    return $id;
}

function uscSite(string $ws): string
{
    WorkspaceContext::set($ws);
    $site = (string) Str::uuid();
    DB::table('collecte_sites')->insert(['id' => $site, 'workspace_id' => $ws, 'domaine' => 'exemple.test', 'statut' => 'essai']);
    DB::table('collecte_recettes')->insert(['id' => (string) Str::uuid(), 'workspace_id' => $ws, 'site_id' => $site, 'version' => 1, 'format' => 'recette.v2',
        'moteur' => 'http', 'origine' => 'developpeur', 'auteur' => 'test', 'empreinte' => str_repeat('a', 64), 'definition' => '{}']);
    DB::table('collecte_sites')->where('id', $site)->update(['statut' => 'actif']);

    return $site;
}

function uscPassage(string $ws, string $site, string $declencheur): string
{
    $id = (string) Str::uuid();
    DB::table('collecte_passages')->insert(['id' => $id, 'workspace_id' => $ws, 'systeme' => 'sites', 'site_id' => $site, 'mode' => 'reel', 'declencheur' => $declencheur, 'recette_version' => 1]);

    return $id;
}

/** Une collecte en cours, partie avant que l'heure de la prochaine place soit notée. */
function uscCollecte(DateTimeInterface $depart): ScrapingCampaign
{
    $ws = uscEspace();
    $auteur = User::create(['id' => (string) Str::uuid(), 'email' => 'usc-' . Str::random(6) . '@crm.example', 'name' => 'Compte Exemple', 'password_hash' => 'x', 'current_workspace_id' => $ws]);

    return ScrapingCampaign::create(['workspace_id' => $ws, 'created_by' => $auteur->id, 'name' => 'Collecte Exemple', 'status' => 'running', 'sources' => ['insee'],
        'zones' => [['type' => 'department', 'code' => '01']], 'max_requests_per_minute' => 30, 'started_at' => $depart]);
}

test('une zone encore en cours n\'est pas relancée par la file avant la fin de sa durée permise', function () {
    $nom = 'usc-' . Str::random(8);
    // La configuration réelle de la file, sans Horizon (qui garderait une trace de la tâche dans Redis).
    $file = (new RedisConnector(app('redis'), 'queue'))->connect((array) config('queue.connections.redis'));
    $file->setContainer(app());
    $file->setConnectionName('redis');
    try {
        $file->pushOn($nom, new LaunchZoneScrapingJob((string) Str::uuid(), '01', null, null, 10));
        $premiere = $file->pop($nom);
        expect($premiere)->not->toBeNull()->and($premiere->timeout())->toBe(1800);

        $this->travel($premiere->timeout())->seconds();
        expect($file->pop($nom))->toBeNull(); // la première copie peut encore tourner

        $this->travel(5)->minutes();
        expect($file->pop($nom)?->attempts())->toBe(2); // morte : reprise, jamais perdue
    } finally {
        foreach (['', ':delayed', ':reserved', ':notify'] as $suffixe) {
            Redis::connection('queue')->del('queues:' . $nom . $suffixe);
        }
    }
});

test('heure de départ lue dans le futur (fuseau de la base différent) : la zone part maintenant, au rythme prévu', function () {
    expect(EtapesCollecte::prendreUnePlace(uscCollecte(now()->addHours(2)), 3)->getTimestamp())->toBe(now()->getTimestamp() + 6);
});

test('témoin : heure de départ passée, la file d\'une ancienne collecte reste située après son départ', function () {
    expect(EtapesCollecte::prendreUnePlace(uscCollecte(now()->subSeconds(10)), 30)->getTimestamp())->toBe(now()->getTimestamp() + 50);
});

test('passage planifié mort, constaté après coup : le passage qu\'une autre tâche lit reste ouvert, celui du mort est clos', function () {
    $ws = uscEspace();
    $site = uscSite($ws);
    $mort = uscPassage($ws, $site, 'planifie');
    $vivant = uscPassage($ws, $site, 'ecran');
    Cache::put('collecte:site-lecture-passage:' . $site, $vivant . '|autre', LecturesDuJour::VERROU_SECONDES);

    (new PassageRecetteJob($site))->pourEspace($ws)->failed();

    WorkspaceContext::set($ws);
    expect(DB::table('collecte_passages')->where('id', $mort)->value('issue'))->toBe('echec')
        ->and(DB::table('collecte_passages')->where('id', $vivant)->value('issue'))->toBe('en_cours');
});

test('passages planifiés : un espace inactif ou à la corbeille n\'est jamais collecté', function (string $nom) {
    $sites = [];
    foreach (['ouvert' => [], 'inactif' => ['is_active' => false], 'corbeille' => ['deleted_at' => now()]] as $cas => $plus) {
        $ws = uscEspace($plus);
        $sites[$cas] = uscSite($ws);
        $fiche = (string) Str::uuid();
        DB::table('commerciaux_collectes')->insert(['id' => $fiche, 'workspace_id' => $ws, 'site_id' => $sites[$cas], 'url' => 'https://exemple.test/fiche/1', 'moteur' => 'http', 'nom' => 'Agent Exemple']);
        DB::table('commerciaux_collectes_sources')->insert(['id' => (string) Str::uuid(), 'workspace_id' => $ws, 'commercial_id' => $fiche, 'site_id' => $sites[$cas], 'url' => 'https://exemple.test/fiche/1']);
    }
    WorkspaceContext::clear();
    Queue::fake();
    $tache = collect(app(Schedule::class)->events())->first(fn (Event $e): bool => $e->description === $nom);
    $tache->run(app());

    expect(Queue::pushed(PassageRecetteJob::class)->pluck('siteId')->all())->toBe([$sites['ouvert']]);
})->with(['collecte-sites-passages', 'collecte-sites-repassage']);
