<?php

use App\Crm\CollecteGithub\Catalogue;
use App\Models\User;
use App\Models\Workspace;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/*
 * V4-18 — lancer depuis l'écran Collecte les collectes GitHub Actions. Client HTTP SIMULÉ partout :
 * `preventStrayRequests` fait échouer tout appel non prévu. Données et jeton inventés.
 */
uses(TestCase::class, RefreshDatabase::class);

const CG_JETON = 'jeton-invente-de-test';
const CG_SECOURS = 'SecoursTest1';

beforeEach(function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    Http::preventStrayRequests();
    Cache::flush();
    config(['collecte_github.actif' => true, 'collecte_github.jeton' => CG_JETON]);
});

function cgCompte(string $role = 'owner'): User
{
    $ws = Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'cg-' . Str::random(8), 'name' => 'Espace V4-18'])->id;
    $u = User::create([
        'id' => (string) Str::uuid(), 'email' => $role . '-' . Str::random(6) . '@societe.example.test', 'name' => 'Compte Test',
        'password_hash' => Hash::make('MotDePasseDeTest2026!'), 'current_workspace_id' => $ws, 'first_login_completed_at' => now(),
        'totp_secret' => 'JBSWY3DPEHPK3PXP', 'totp_enabled_at' => now(), 'totp_recovery_codes' => array_map(fn ($i) => Hash::make(CG_SECOURS . $i), range(0, 4)),
    ]);
    setPermissionsTeamId($ws);
    $u->assignRole($role);
    DB::table('user_workspaces')->insert(['user_id' => $u->id, 'workspace_id' => $ws, 'role_slug' => $role]);

    return $u;
}

/** @param array<string, mixed> $corps */
function cgLancer($test, User $u, string $cle, array $corps = [], ?int $code = 0)
{
    return $test->actingAs($u)->withSession(['2fa_passed_at' => now()->toIso8601String()])->postJson(
        "/api/v1/collecte/github/{$cle}/lancer",
        $corps,
        ['Origin' => 'http://localhost'] + ($code === null ? [] : ['X-Code-Confirmation' => CG_SECOURS . $code]),
    );
}

function cgGithub(int $dispatch = 204, array $runs = []): void
{
    Http::fake([
        'api.github.com/*/dispatches' => Http::response($dispatch === 204 ? '' : ['message' => 'detail-github-' . CG_JETON], $dispatch),
        'api.github.com/*/runs*' => Http::response(['workflow_runs' => $runs]),
    ]);
}

function cgDispatchs(): array
{
    return Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/dispatches'))->map(fn ($p) => $p[0])->values()->all();
}

test('V4-18 rôles : propriétaire seul, en lecture comme au lancement', function (string $role) {
    $u = cgCompte($role);
    $this->actingAs($u)->getJson('/api/v1/collecte/github')->assertForbidden();
    cgLancer($this, $u, 'pharmacies-sites')->assertForbidden();
    Http::assertNothingSent();
})->with(['admin', 'operator', 'viewer']);

test('V4-18 sans session : 401', function () {
    $this->getJson('/api/v1/collecte/github')->assertUnauthorized();
});

test('V4-18 interrupteur éteint par défaut : rien ne part', function () {
    $defaut = require config_path('collecte_github.php');
    expect($defaut['actif'])->toBeFalse()->and($defaut['jeton'])->toBeNull();

    config(['collecte_github.actif' => false]);
    $u = cgCompte();
    $this->actingAs($u)->getJson('/api/v1/collecte/github')->assertOk()->assertJsonPath('disponible', false)->assertJsonPath('motif', 'eteint');
    cgLancer($this, $u, 'pharmacies-sites')->assertStatus(409)->assertJsonPath('error', 'eteint');
    Http::assertNothingSent();
});

test('V4-18 jeton absent : lecture normale avec explication, aucun appel', function (?string $jeton) {
    config(['collecte_github.jeton' => $jeton]);
    $u = cgCompte();
    $r = $this->actingAs($u)->getJson('/api/v1/collecte/github')->assertOk()->assertJsonPath('disponible', false)->assertJsonPath('motif', 'jeton_absent');
    expect($r->json('explication'))->toContain('COLLECTE_GITHUB_JETON')->and($r->json('data'))->toHaveCount(count(Catalogue::tout()));
    cgLancer($this, $u, 'pharmacies-sites')->assertStatus(409)->assertJsonPath('error', 'jeton_absent');
    Http::assertNothingSent();
})->with([null, '', '   ']);

test('V4-18 workflow hors liste : refusé', function (string $cle) {
    cgLancer($this, cgCompte(), $cle)->assertNotFound()->assertJsonPath('error', 'collecte_inconnue');
    Http::assertNothingSent();
})->with(['deploy-direct-ssh', 'diag-pharmacies', 'claude-credit-api', 'pharmacies-ecarter', 'prospection-enrich', 'prospection-reclassify', 'prospection-stats', 'prospection-find-websites-distributed', 'pharmacies-sites.yml']);

test('V4-18 paramètre inconnu, branche choisie ou valeur invalide : refusé avant tout appel', function (string $cle, array $corps) {
    cgLancer($this, cgCompte(), $cle, $corps)->assertStatus(422)->assertJsonPath('error', 'parametres_invalides');
    Http::assertNothingSent();
})->with([
    'paramètre inconnu' => ['pharmacies-sites', ['parametres' => ['autre' => '1']]],
    'confirmer ne vient jamais de l’écran' => ['pharmacies-sites', ['parametres' => ['confirmer' => 'OUI']]],
    'ref dans les paramètres' => ['pharmacies-sites', ['parametres' => ['ref' => 'autre']]],
    'ref au premier niveau' => ['pharmacies-sites', ['ref' => 'refs/heads/autre']],
    'branch au premier niveau' => ['pharmacies-sites', ['branch' => 'autre']],
    'paramètres non tableau' => ['pharmacies-sites', ['parametres' => 'mode=apply']],
    'choix hors liste' => ['pharmacies-sites', ['parametres' => ['mode' => 'supprimer']]],
    'entier négatif' => ['pharmacies-sites', ['parametres' => ['limite' => '-1']]],
    'entier avec injection' => ['pharmacies-sites', ['parametres' => ['limite' => '1; id']]],
    'entier en tableau' => ['pharmacies-sites', ['parametres' => ['limite' => [1]]]],
    'département requis' => ['prospection-collect', []],
    'département espaces seuls' => ['prospection-collect', ['parametres' => ['department' => '   ']]],
    'département coupé' => ['prospection-collect', ['parametres' => ['department' => '3 8']]],
    'département injection' => ['prospection-collect', ['parametres' => ['department' => '38$(id)']]],
    'département inexistant' => ['prospection-collect', ['parametres' => ['department' => '20']]],
    'liste à double espace' => ['prospection-find-websites', ['parametres' => ['departments' => '38  69']]],
    'liste à saut de ligne' => ['prospection-find-websites', ['parametres' => ['departments' => "38\n69"]]],
    'liste à guillemet' => ['prospection-find-websites', ['parametres' => ['departments' => '38 "']]],
    'délai trop court' => ['prospection-collect-paris', ['parametres' => ['req_delay' => '1']]],
    'apply sans empreinte' => ['pharmacies-import', ['parametres' => ['mode' => 'apply']]],
    'empreinte mal formée' => ['pharmacies-import', ['parametres' => ['empreinte' => 'abc']]],
    'catégorie 620' => ['finess-sante-enrichir', ['parametres' => ['categories' => '101,620']]],
    'catégorie à espace' => ['finess-sante-enrichir', ['parametres' => ['categories' => '101, 106']]],
]);

test('V4-18 le catalogue refuse aussi les espaces autour d’une valeur', function () {
    $c = Catalogue::trouver('prospection-collect');
    expect($c)->not->toBeNull();
    foreach ([' 38', '38 ', "38\n"] as $v) {
        expect(Catalogue::valider($c, ['department' => $v])['erreurs'])->toHaveKey('department');
    }
});

test('V4-18 lancement : sur main seulement, paramètres complets, journalisé, jeton jamais rendu', function () {
    cgGithub();
    $u = cgCompte();
    $r = cgLancer($this, $u, 'prospection-collect', ['parametres' => ['department' => '38', 'limit' => 100]])->assertStatus(202);

    $envois = cgDispatchs();
    expect($envois)->toHaveCount(1)
        ->and($envois[0]->url())->toBe('https://api.github.com/repos/will383842/axion-crm-pro/actions/workflows/prospection-collect.yml/dispatches')
        ->and($envois[0]->data())->toBe(['ref' => 'main', 'inputs' => ['department' => '38', 'limit' => '100', 'req_delay' => '2100']])
        ->and($envois[0]->header('Authorization'))->toBe(['Bearer ' . CG_JETON]);
    expect($r->getContent())->not->toContain(CG_JETON);

    $journal = DB::table('business_events')->where('action', 'like', 'collecte.github.lancement%')->orderBy('action')->get();
    expect($journal->pluck('action')->all())->toBe(['collecte.github.lancement_accepte', 'collecte.github.lancement_demande'])
        ->and($journal->toJson())->not->toContain(CG_JETON);
    expect(DB::table('audit_logs')->where('event_type', 'COLLECTE_GITHUB_LANCEMENT')->count())->toBe(1);
});

test('V4-18 apply : « confirmer = OUI » est ajouté par le serveur', function () {
    cgGithub();
    cgLancer($this, cgCompte(), 'pharmacies-sites', ['parametres' => ['mode' => 'apply']])->assertStatus(202);
    expect(cgDispatchs()[0]->data()['inputs'])->toBe(['mode' => 'apply', 'limite' => '0', 'confirmer' => 'OUI']);
});

test('V4-18 confirmation forte : sans code, rien ne part', function () {
    cgGithub();
    cgLancer($this, cgCompte(), 'pharmacies-sites', [], null)->assertForbidden()->assertJsonPath('error', 'confirmation_requise');
    Http::assertNothingSent();
});

test('V4-18 double clic : un seul envoi', function () {
    cgGithub();
    $u = cgCompte();
    cgLancer($this, $u, 'pharmacies-sites', [], 0)->assertStatus(202);
    cgLancer($this, $u, 'pharmacies-sites', [], 1)->assertStatus(409)->assertJsonPath('error', 'deja_en_cours');
    expect(cgDispatchs())->toHaveCount(1);
});

test('V4-18 un run non terminé bloque, y compris dans le même groupe de concurrence', function (string $statut) {
    cgGithub(204, [['status' => $statut, 'conclusion' => null, 'created_at' => '2026-12-01T00:00:00Z', 'head_branch' => 'main']]);
    cgLancer($this, cgCompte(), 'prospection-collect-paris')->assertStatus(409)->assertJsonPath('error', 'deja_en_cours');
    expect(cgDispatchs())->toBe([]);
    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'prospection-collect-paris.yml/runs'));
})->with(['queued', 'in_progress', 'waiting', 'pending', 'requested']);

test('V4-18 état des runs illisible : on ne lance pas', function () {
    Http::fake(['api.github.com/*' => Http::response(['message' => 'x'], 500)]);
    cgLancer($this, cgCompte(), 'pharmacies-sites')->assertStatus(502)->assertJsonPath('error', 'github_indisponible');
    expect(cgDispatchs())->toBe([]);
});

test('V4-18 erreurs de GitHub au lancement : message clair, sans corps ni jeton', function (int $statut, int $attendu, string $erreur) {
    cgGithub($statut);
    $r = cgLancer($this, cgCompte(), 'pharmacies-sites')->assertStatus($attendu)->assertJsonPath('error', $erreur);
    expect($r->getContent())->not->toContain(CG_JETON)->not->toContain('detail-github');
    expect(DB::table('business_events')->where('action', 'collecte.github.lancement_echec')->count())->toBe(1);
})->with([
    [401, 502, 'github_jeton_refuse'],
    [403, 502, 'github_droit_insuffisant'],
    [404, 502, 'github_introuvable'],
    [429, 429, 'github_limite'],
    [500, 502, 'github_indisponible'],
]);

test('V4-18 erreurs de GitHub à la lecture : l’écran répond 200 avec le motif', function (int $statut, string $erreur) {
    Http::fake(['api.github.com/*' => Http::response(['message' => CG_JETON], $statut)]);
    $r = $this->actingAs(cgCompte())->getJson('/api/v1/collecte/github')->assertOk()->assertJsonPath('data.0.erreur.code', $erreur);
    expect($r->getContent())->not->toContain(CG_JETON);
})->with([[401, 'github_jeton_refuse'], [403, 'github_droit_insuffisant'], [404, 'github_introuvable'], [429, 'github_limite'], [500, 'github_indisponible']]);

test('V4-18 réseau coupé au lancement : issue inconnue, un second clic est retenu', function () {
    Http::fake([
        'api.github.com/*/dispatches' => fn () => throw new ConnectionException('coupure'),
        'api.github.com/*/runs*' => Http::response(['workflow_runs' => []]),
    ]);
    $u = cgCompte();
    cgLancer($this, $u, 'pharmacies-sites', [], 0)->assertStatus(502)->assertJsonPath('error', 'github_indisponible');
    cgLancer($this, $u, 'pharmacies-sites', [], 1)->assertStatus(409);
});

test('V4-18 lecture : derniers runs et fiche de chaque collecte', function () {
    cgGithub(204, [['status' => 'completed', 'conclusion' => 'success', 'created_at' => '2026-12-01T00:00:00Z', 'head_branch' => 'main', 'actor' => ['login' => 'x']]]);
    $this->actingAs(cgCompte())->getJson('/api/v1/collecte/github')->assertOk()->assertJsonPath('disponible', true)
        ->assertJsonPath('data.0.runs.0', ['statut' => 'completed', 'conclusion' => 'success', 'cree_le' => '2026-12-01T00:00:00Z', 'branche' => 'main'])
        ->assertJsonPath('data.0.cout_estime', null);
});

test('V4-18 la liste fermée colle aux workflows du dépôt', function () {
    expect(array_keys(Catalogue::tout()))->toBe([
        'prospection-collect', 'prospection-collect-paris', 'prospection-collect-region', 'prospection-find-websites',
        'finess-sante-enrichir', 'pharmacies-import', 'pharmacies-telephones', 'pharmacies-contacts-osm', 'pharmacies-sites', 'pharmacies-enrichir',
    ]);
    foreach (Catalogue::tout() as $cle => $c) {
        $texte = (string) file_get_contents(base_path("../.github/workflows/{$cle}.yml"));
        $yaml = Yaml::parse($texte);
        $declencheur = $yaml['on'] ?? $yaml[true];
        expect($declencheur)->toHaveKey('workflow_dispatch');
        $inputs = array_keys($declencheur['workflow_dispatch']['inputs'] ?? []);
        $envoyes = array_keys($c['parametres']);
        if (in_array('confirmer', $inputs, true)) {
            $envoyes[] = 'confirmer';
        }
        sort($inputs);
        sort($envoyes);
        expect($envoyes)->toBe($inputs, $cle);
        // La durée maximale affichée couvre au moins le plus long des jobs.
        $max = max(array_map(fn (array $j) => $j['timeout-minutes'] ?? 0, $yaml['jobs']));
        expect($c['duree_max_minutes'])->toBeGreaterThanOrEqual($max, $cle);
    }
});
