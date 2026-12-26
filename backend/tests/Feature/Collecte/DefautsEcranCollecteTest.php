<?php

/**
 * Défauts vus à l'écran pendant la recette V1-V2 du 26/12 (n1, n3, n4, n5, n9, m9). Site inventé `exemple.test`, réseau et Claude simulés.
 * Les gestes passent sous le rôle APPLICATIF (`axion_app`), comme en production.
 */

use App\Jobs\EssaiRecetteJob;
use App\Jobs\PassageRecetteJob;
use App\Models\User;
use App\Support\WorkspaceContext;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\BancMicroCrm as Banc;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const DEC_URLS = ['url_reference' => 'https://exemple.test/fiche/1', 'urls_actuelles' => ['https://exemple.test/fiche/2', 'https://exemple.test/fiche/3']];

beforeEach(function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    Carbon::setTestNow('2026-12-16 10:00:00');
    Sleep::fake();
    Queue::fake();
    Http::preventStrayRequests();
    config(['collecte.sites_reel_enabled' => true, 'crm.provenance_tiers.cle_empreinte_telephone' => str_repeat('k', 40)]);
});

afterEach(fn () => Carbon::setTestNow());

/** @return array{0: string, 1: User, 2: string} espace, compte, site */
function decMonde(string $role = 'owner', array $site = [], bool $recette = true): array
{
    $ws = Banc::espace();
    $u = Banc::compte($ws, $role);
    DB::table('user_workspaces')->updateOrInsert(['user_id' => $u->id, 'workspace_id' => $ws], ['role_slug' => $role]);
    $s = (string) Str::uuid();
    DB::table('collecte_sites')->insert($site + ['id' => $s, 'workspace_id' => $ws, 'domaine' => 'exemple.test', 'statut' => 'actif', 'delai_ms' => 1000]);
    if ($recette) {
        $json = (string) json_encode(decRecette());
        DB::table('collecte_recettes')->insert(['id' => (string) Str::uuid(), 'workspace_id' => $ws, 'site_id' => $s, 'version' => 1, 'format' => 'recette.v2',
            'definition' => $json, 'empreinte' => hash('sha256', $json), 'moteur' => 'http', 'origine' => 'ecran', 'auteur' => $u->id]);
    }

    return [$ws, $u, $s];
}

/** @return array<string, mixed> */
function decRecette(): array
{
    return ['format' => 'recette.v2', 'site' => 'exemple.test', 'moteur' => 'http',
        'decouverte' => ['mode' => 'pagination', 'filtre_url' => '/fiche/\d+$', 'pagination' => ['modele' => 'https://exemple.test/liste?p={n}', 'max_pages' => 1, 'arret_si_vide' => true]],
        'fiche' => ['champs' => ['nom' => [['css' => 'h1']], 'telephone' => [['regex' => '0[1-9](?:[ .]?\d{2}){4}']]]],
        'controle' => ['champs_attendus' => ['nom', 'telephone'], 'seuil_casse_pct' => 50]];
}

/**
 * Une liste de `$fiches` fiches. `$avant` reçoit le chemin demandé, avant la réponse ; `$pages` remplace la réponse d'un chemin.
 *
 * @param  array<string, mixed>  $pages
 */
function decFauxSite(int $fiches = 8, ?Closure $avant = null, array $pages = []): void
{
    Http::swap(new Factory);
    Http::preventStrayRequests();
    Http::fake(function (Request $r) use ($fiches, $avant, $pages) {
        $chemin = (string) parse_url($r->url(), PHP_URL_PATH);
        $avant !== null && $avant($chemin);
        if (isset($pages[$chemin])) {
            return $pages[$chemin];
        }
        if ($chemin === '/robots.txt') {
            return Http::response('', 404);
        }
        $n = basename($chemin);
        $corps = $chemin === '/liste'
            ? implode('', array_map(static fn (int $i): string => '<a href="/fiche/' . $i . '">f</a>', range(1, $fiches)))
            : "<h1>Agent {$n}</h1><p>04 00 00 00 0{$n}</p>";

        return Http::response($corps, 200, ['Content-Type' => 'text/html']);
    });
}

function decPoster(User $u, string $chemin, array $corps = []): TestResponse
{
    setPermissionsTeamId($u->current_workspace_id);

    return Banc::sousRls(fn () => test()->actingAs($u)->postJson('/api/v1/collecte/' . $chemin, $corps));
}

function decFiche(User $u, string $site): array
{
    setPermissionsTeamId($u->current_workspace_id);

    return Banc::sousRls(fn () => test()->actingAs($u)->getJson("/api/v1/collecte/sites/{$site}"))->assertOk()->json('data');
}

function decPassage(string $ws, string $site, array $plus = []): string
{
    $id = (string) Str::uuid();
    DB::table('collecte_passages')->insert($plus + ['id' => $id, 'workspace_id' => $ws, 'systeme' => 'sites', 'site_id' => $site, 'mode' => 'reel', 'declencheur' => 'ecran', 'recette_version' => 1]);

    return $id;
}

function decLire(string $ws, string $site, string $passage): stdClass
{
    Banc::sousRls(fn () => (new PassageRecetteJob($site, $passage, 'ecran'))->pourEspace($ws)->handle());
    $p = DB::table('collecte_passages')->where('id', $passage)->first();
    $p->c = json_decode($p->compteurs, true);

    return $p;
}

function decNoms(string $ws): array
{
    return WorkspaceContext::run($ws, fn (): array => DB::table('commerciaux_collectes')->where('workspace_id', $ws)->orderBy('nom')->pluck('nom')->all());
}

/** @return list<string> chemins de fiches demandés */
function decLues(): array
{
    return Http::recorded()->map(fn (array $e): string => (string) parse_url($e[0]->url(), PHP_URL_PATH))->filter(fn (string $c): bool => str_starts_with($c, '/fiche/'))->values()->all();
}

function decClaude(): void
{
    config(['collecte.recettes_claude_enabled' => true, 'crm.enrichissement.payant_actif' => true, 'services.anthropic.modele' => 'claude-haiku-5-5',
        'services.anthropic.version_api' => '2023-06-01', 'services.anthropic.cles' => ['compte_a' => 'cle-inventee'],
        'services.anthropic.cles_enrichissement' => ['compte_a'], 'services.anthropic.plafond_recettes_mois_usd' => null]);
}

// ── n1 : la fiche dit ce que le serveur accepte, et le serveur fait ce que la fiche dit ─────────────────────────────────────────────

test('n1 — analyse : la fiche la dit permise, sans aucun interrupteur, et le serveur l’accepte', function () {
    config(['collecte.sites_reel_enabled' => false]);
    [, $u, $s] = decMonde('operator', ['statut' => 'brouillon'], false);
    decFauxSite();

    expect(decFiche($u, $s))->toHaveKey('analyse_refus', null);
    decPoster($u, "sites/{$s}/analyse")->assertOk()->assertJsonPath('data.robots.statut', 'absent');
});

test('n1 — analyse refusée : même raison dans la fiche et dans le refus, aucune lecture', function (array $site, string $heure, string $raison) {
    [, $u, $s] = decMonde('operator', $site, false);
    Carbon::setTestNow($heure);
    Http::fake();

    expect(decFiche($u, $s)['analyse_refus'])->toContain($raison);
    expect(decPoster($u, "sites/{$s}/analyse")->assertStatus(409)->json('motif'))->toContain($raison);
    Http::assertNothingSent();
})->with([
    'site archivé' => [['statut' => 'archive'], '2026-12-16 10:00:00', 'archivé'],
    'hors de ses heures' => [[], '2026-12-16 22:00:00', 'plage horaire'],
    'un samedi' => [[], '2026-12-19 10:00:00', 'jours autorisés'],
]);

test('n1 — analyse : robots.txt qui interdit tout est respecté, aucune page n’est demandée', function () {
    [, $u, $s] = decMonde('operator', [], false);
    decFauxSite(pages: ['/robots.txt' => Http::response("User-agent: *\nDisallow: /", 200, ['Content-Type' => 'text/plain'])]);

    decPoster($u, "sites/{$s}/analyse")->assertOk()->assertJsonPath('data.robots.interdit_racine', true);
    Http::assertSentCount(1);
});

test('n1 — « Créer avec Claude » reste fermé tant que l’un de ses interrupteurs est éteint : la fiche le dit, le serveur refuse, rien n’est lu', function (string $cle, string $motif) {
    decClaude();
    config([$cle => false]);
    [, $u, $s] = decMonde('owner', [], false);
    Http::fake();

    expect(decFiche($u, $s)['claude_refus'])->toContain($motif);
    expect(decPoster($u, "sites/{$s}/recette-assistee", ['url' => 'https://exemple.test/fiche/1'])->assertStatus(409)->json('motif'))->toContain($motif);
    Http::assertNothingSent();
})->with([
    'recettes avec Claude' => ['collecte.recettes_claude_enabled', 'la création avec Claude est éteinte'],
    'appels payants' => ['crm.enrichissement.payant_actif', 'enrichissement payant désactivé'],
]);

test('n1 — « Créer avec Claude » : interrupteurs allumés (essai), la fiche ne dit plus de raison', function () {
    decClaude();
    [, $u, $s] = decMonde('owner', [], false);

    expect(decFiche($u, $s))->toHaveKey('claude_refus', null);
});

// ── n3 : pause et arrêt ──────────────────────────────────────────────────────────────────────────────────────────────────────────

test('n3 — le site n’est plus lu après la fiche en cours, et les fiches déjà lues sont gardées', function (string $geste, string $etat, string $motif) {
    [$ws, $u, $s] = decMonde('owner');
    $p = decPassage($ws, $s);
    decFauxSite(8, fn (string $c) => $c === '/fiche/3' && DB::table('collecte_passages')->where('id', $p)->update(['issue' => $etat, 'motif_arret' => $motif]));

    $l = decLire($ws, $s, $p);

    expect(decLues())->toBe(['/fiche/1', '/fiche/2', '/fiche/3'])
        ->and(decNoms($ws))->toBe(['Agent 1', 'Agent 2', 'Agent 3'])
        ->and($l->issue)->toBe($etat)->and($l->motif_arret)->toBe($motif)
        ->and($l->c['fiches_gardees'])->toBe(3)->and($l->c['requetes'])->toBe(5); // robots.txt, la liste, 3 fiches
})->with([
    'pause' => ['pause', 'pause', 'pause_demandee'],
    'arrêt' => ['arret', 'arrete_manuel', 'arret_demande'],
]);

test('n3 — pause pendant la recherche des fiches : aucune fiche n’est demandée', function () {
    [$ws, , $s] = decMonde('owner');
    $p = decPassage($ws, $s);
    decFauxSite(8, fn (string $c) => $c === '/liste' && DB::table('collecte_passages')->where('id', $p)->update(['issue' => 'pause', 'motif_arret' => 'pause_demandee']));

    expect(decLire($ws, $s, $p)->issue)->toBe('pause')->and(decLues())->toBe([]);
});

test('n3 — après une pause, la reprise finit le passage sans doublon', function () {
    [$ws, $u, $s] = decMonde('owner');
    $p = decPassage($ws, $s);
    decFauxSite(5, fn (string $c) => $c === '/fiche/2' && DB::table('collecte_passages')->where('id', $p)->update(['issue' => 'pause', 'motif_arret' => 'pause_demandee']));
    decLire($ws, $s, $p);
    decPoster($u, "passages/{$p}/reprise")->assertOk();
    decFauxSite(5);

    expect(decLire($ws, $s, $p)->issue)->toBe('reussi')->and(decNoms($ws))->toBe(['Agent 1', 'Agent 2', 'Agent 3', 'Agent 4', 'Agent 5']);
});

test('n3 — reprise demandée pendant que le premier job range ses fiches : le passage repart, il ne reste pas « en cours » sans job', function () {
    [$ws, , $s] = decMonde('owner');
    $p = decPassage($ws, $s);
    decFauxSite(5, fn (string $c) => $c === '/fiche/2' && DB::table('collecte_passages')->where('id', $p)->update(['issue' => 'pause', 'motif_arret' => 'pause_demandee']));
    $repris = false;
    DB::listen(function ($q) use ($p, &$repris): void {
        if (! $repris && str_starts_with($q->sql, 'insert into "commerciaux_collectes"')) {
            $repris = true;
            DB::table('collecte_passages')->where('id', $p)->update(['issue' => 'en_cours', 'motif_arret' => 'reprise_demandee']);
        }
    });

    $l = decLire($ws, $s, $p);

    expect($repris)->toBeTrue()->and($l->issue)->toBe('en_cours')->and($l->fin_le)->toBeNull();
    Queue::assertPushed(PassageRecetteJob::class, fn ($j) => $j->passageId === $p && $j->siteId === $s && $j->espaceCible === $ws);
});

// ── n4 : le second clic ──────────────────────────────────────────────────────────────────────────────────────────────────────────

test('n4 — second clic : le refus dit que c’est déjà fait ; un vrai refus ne le dit pas, et parle simplement', function () {
    [$ws, $u, $s] = decMonde('owner');
    $p = decPassage($ws, $s);

    decPoster($u, "passages/{$p}/pause")->assertOk();
    decPoster($u, "passages/{$p}/pause")->assertStatus(409)->assertJsonPath('deja', true);
    decPoster($u, "passages/{$p}/arret")->assertOk();
    decPoster($u, "passages/{$p}/arret")->assertStatus(409)->assertJsonPath('deja', true);
    $fini = decPassage($ws, $s, ['issue' => 'reussi']);
    $r = decPoster($u, "passages/{$fini}/arret")->assertStatus(409)->assertJsonPath('deja', false);
    expect($r->json('motif'))->toBe('ce passage est déjà terminé');
    expect(DB::table('audit_logs')->where('workspace_id', $ws)->where('event_type', 'COLLECTE_PASSAGE_ARRET')->count())->toBe(1);
});

// ── n5 : pourquoi la lecture a échoué ────────────────────────────────────────────────────────────────────────────────────────────

dataset('causes', [
    'site entièrement en panne, robots.txt compris' => [['/robots.txt' => [500, ''], '/liste' => [500, '']], 'site_en_panne'],
    'liste en panne' => [['/liste' => [500, '']], 'site_en_panne'],
    'robots.txt interdit tout' => [['/robots.txt' => [200, "User-agent: *\nDisallow: /"]], 'robots_interdit'],
    'page refaite, plus aucune adresse de fiche' => [['/liste' => [200, '<p>Nouveau site</p>']], 'aucune_fiche'],
    'fiches refaites' => [array_fill_keys(['/fiche/1', '/fiche/2'], [200, '<p>Nouvelle présentation</p>']), 'aucune_fiche'],
    'fiches en panne' => [array_fill_keys(['/fiche/1', '/fiche/2'], [503, '']), 'site_en_panne'],
]);

function decPages(array $pages): array
{
    return array_map(static fn (array $r) => Http::response($r[1], $r[0], ['Content-Type' => 'text/html']), $pages);
}

test('n5 — passage réel : l’échec porte sa cause', function (array $pages, string $cause) {
    [$ws, , $s] = decMonde('owner');
    decFauxSite(2, null, decPages($pages));

    $l = decLire($ws, $s, decPassage($ws, $s));

    expect($l->issue)->toBe('echec')->and($l->motif_arret)->toBe($cause);
})->with('causes');

test('n5 — essai : l’échec porte sa cause', function (array $pages, string $cause) {
    [$ws, , $s] = decMonde('owner');
    decFauxSite(2, null, decPages($pages));
    $p = decPassage($ws, $s, ['mode' => 'essai']);

    Banc::sousRls(fn () => (new EssaiRecetteJob($s, null, $p))->pourEspace($ws)->handle());

    $l = DB::table('collecte_passages')->where('id', $p)->first();
    expect($l->issue)->toBe('echec')->and($l->motif_arret)->toBe($cause);
})->with('causes');

test('n5 — TÉMOIN : une lecture réussie ne porte aucune cause d’échec', function () {
    [$ws, , $s] = decMonde('owner');
    decFauxSite(2);

    $l = decLire($ws, $s, decPassage($ws, $s));
    expect($l->issue)->toBe('reussi')->and($l->motif_arret)->toBe('disparitions_non_marquees:max_pages');
});

// ── n9 : un seul appel payant ────────────────────────────────────────────────────────────────────────────────────────────────────

function decFauxClaude(): void
{
    decFauxSite(3, null, ['/v1/messages' => Http::response(['content' => [['type' => 'text', 'text' => json_encode(['recette' => json_encode(decRecette())])]], 'usage' => ['input_tokens' => 9000, 'output_tokens' => 400]], 200)]);
}

function decAppelsPayants(): int
{
    return Http::recorded(fn (Request $q): bool => str_contains($q->url(), 'api.anthropic.com'))->count();
}

test('n9 — proposition dont l’essai n’est pas fini : la seconde demande rend la même, sans payer ; essai raté : une nouvelle demande est permise', function () {
    decClaude();
    decFauxClaude();
    [$ws, $u, $s] = decMonde('owner');
    $r = (string) DB::table('collecte_recettes')->where('site_id', $s)->value('id');
    $reparer = fn () => decPoster($u, "recettes/{$r}/reparer-avec-claude", DEC_URLS);

    $reparer()->assertCreated()->assertJsonPath('data.version', 2);
    $reparer()->assertOk()->assertJsonPath('data.version', 2)->assertJsonPath('data.deja', true);
    expect(decAppelsPayants())->toBe(1)->and(DB::table('collecte_recettes')->where('site_id', $s)->count())->toBe(2);
    Queue::assertPushed(EssaiRecetteJob::class, 1);

    decPassage($ws, $s, ['mode' => 'essai', 'recette_version' => 2, 'issue' => 'echec']);
    $reparer()->assertCreated()->assertJsonPath('data.version', 3);
    expect(decAppelsPayants())->toBe(2);
});

test('n9 — une réparation tourne déjà : réponse sans erreur, aucune lecture, aucun appel payant', function () {
    decClaude();
    decFauxClaude();
    [, $u, $s] = decMonde('owner');
    $r = (string) DB::table('collecte_recettes')->where('site_id', $s)->value('id');
    $verrou = Cache::lock('collecte:reparation:' . $r, 60);
    expect($verrou->get())->toBeTrue();

    decPoster($u, "recettes/{$r}/reparer-avec-claude", DEC_URLS)->assertStatus(202)->assertJsonPath('data.version', null)->assertJsonPath('data.deja', true);
    Http::assertNothingSent();

    $verrou->release();
    decPoster($u, "recettes/{$r}/reparer-avec-claude", DEC_URLS)->assertCreated(); // le verrou rendu, la réparation repart
});

test('n9 — deux vrais processus, rôle applicatif, verrou Redis réel : UN seul appel payant, même si la réponse de Claude est inutilisable', function (string $reponse, int $versions) {
    $proprio = DB::connection('pgsql_owner'); // hors de la transaction du test : les processus doivent voir les données
    $defaut = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_owner');
    try {
        $ws = Banc::espace();
        $s = (string) Str::uuid();
        $r = (string) Str::uuid();
        $auteur = (string) Str::uuid();
        DB::table('users')->insert(['id' => $auteur, 'email' => 'double-clic-' . Str::random(8) . '@exemple.test', 'name' => 'Compte test', 'created_at' => now(), 'updated_at' => now()]);
        $json = (string) json_encode(decRecette());
        DB::table('collecte_sites')->insert(['id' => $s, 'workspace_id' => $ws, 'domaine' => 'exemple.test', 'statut' => 'brouillon', 'delai_ms' => 1000]);
        DB::table('collecte_recettes')->insert(['id' => $r, 'workspace_id' => $ws, 'site_id' => $s, 'version' => 1, 'format' => 'recette.v2', 'definition' => $json,
            'empreinte' => hash('sha256', $json), 'moteur' => 'http', 'origine' => 'ecran', 'auteur' => 'test']);
    } finally {
        DB::setDefaultConnection($defaut);
    }
    try {
        $depart = microtime(true) + 3;
        foreach ([0, 0.25] as $i => $ecart) { // l'écart d'un double clic
            $procs[$i] = proc_open(
                [PHP_BINARY, base_path('tests/Support/reparation-concurrente.php'), $ws, $r, sprintf('%.4F', $depart + $ecart), $reponse, $auteur],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $tubes[$i],
                null,
                ['CACHE_STORE' => 'redis', 'APP_ENV' => 'testing'] + getenv(),
            );
        }
        $bilans = [];
        foreach ($procs as $i => $p) {
            $bilans[] = json_decode((string) stream_get_contents($tubes[$i][1]), true);
            $erreur = stream_get_contents($tubes[$i][2]);
            expect(proc_close($p))->toBe(0, (string) $erreur);
        }

        expect(array_sum(array_column($bilans, 'payants')))->toBe(1)
            ->and(array_column($bilans, 'deja'))->toBe([false, true])
            ->and($proprio->table('collecte_recettes')->where('site_id', $s)->count())->toBe($versions);
    } finally {
        // Base jetable : les tables en ajout seul refusent tout DELETE, on lève leurs déclencheurs le temps de rendre la base vide.
        $proprio->transaction(function () use ($proprio, $ws, $auteur): void {
            $proprio->statement('SET LOCAL session_replication_role = replica');
            foreach (['audit_logs', 'collecte_passages', 'collecte_recettes', 'collecte_sites'] as $table) {
                $proprio->table($table)->where('workspace_id', $ws)->delete();
            }
            $proprio->table('workspaces')->where('id', $ws)->delete();
            $proprio->table('users')->where('id', $auteur)->delete();
        });
    }
})->with(['réponse correcte' => ['bonne', 2], 'réponse inutilisable, payée quand même' => ['mauvaise', 1]]);

// ── m9 : le nom de l'auteur ──────────────────────────────────────────────────────────────────────────────────────────────────────

test('m9 — les versions disent le nom de l’auteur, jamais son identifiant', function () {
    [$ws, $u, $s] = decMonde('owner');
    foreach ([2 => 'claude-reparation:' . $u->id, 3 => 'claude-validee:' . $u->id, 4 => (string) Str::uuid(), 5 => 'import'] as $v => $auteur) {
        DB::table('collecte_recettes')->insert(['id' => (string) Str::uuid(), 'workspace_id' => $ws, 'site_id' => $s, 'version' => $v, 'format' => 'recette.v2',
            'definition' => '{"v":' . $v . '}', 'empreinte' => hash('sha256', (string) $v), 'moteur' => 'http', 'origine' => 'ecran', 'auteur' => $auteur]);
    }
    setPermissionsTeamId($ws);

    $lire = fn () => Banc::sousRls(fn () => $this->actingAs($u)->getJson("/api/v1/collecte/sites/{$s}/recettes"))->assertOk()->json('data.*.auteur');

    expect($lire())->toBe(['import', 'Compte inconnu', 'Claude, validé par ' . $u->name, 'Claude, demandé par ' . $u->name, $u->name]);
    $autre = Banc::compte($ws, 'admin');
    DB::table('collecte_recettes')->insert(['id' => (string) Str::uuid(), 'workspace_id' => $ws, 'site_id' => $s, 'version' => 6, 'format' => 'recette.v2',
        'definition' => '{}', 'empreinte' => hash('sha256', '6'), 'moteur' => 'http', 'origine' => 'ecran', 'auteur' => $autre->id]);
    DB::table('users')->where('id', $autre->id)->update(['deleted_at' => now()]);
    expect($lire()[0])->toBe($autre->name . ' (compte fermé)');
});
