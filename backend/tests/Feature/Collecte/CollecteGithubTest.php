<?php

use App\Crm\CollecteGithub\Catalogue;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Audit\AuditHashChain;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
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

/** Le premier espace créé est celui de la prospection (`EspaceProspection`) : c'est là que ces collectes écrivent. */
function cgCompte(string $role = 'owner', bool $espaceProspection = true): User
{
    $ws = Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'cg-' . Str::random(8), 'name' => 'Espace V4-18'])->id;
    if ($espaceProspection) {
        DB::table('workspaces')->where('id', $ws)->update(['created_at' => '2000-01-01']);
    }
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
})->with([
    // Retirées tant que la collecte INSEE n'est pas sûre pour les fiches déjà connues.
    'prospection-collect', 'prospection-collect-paris', 'prospection-collect-region',
    'deploy-direct-ssh', 'diag-pharmacies', 'claude-credit-api', 'pharmacies-ecarter', 'prospection-enrich', 'prospection-reclassify', 'prospection-stats', 'prospection-find-websites-distributed', 'pharmacies-sites.yml',
]);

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
    'département injection' => ['prospection-find-websites', ['parametres' => ['departments' => '38$(id)']]],
    'département inexistant' => ['prospection-find-websites', ['parametres' => ['departments' => '20']]],
    'département en double' => ['prospection-find-websites', ['parametres' => ['departments' => '38 69 38']]],
    'liste vidée : jamais « toute la France » par défaut' => ['prospection-find-websites', ['parametres' => ['departments' => '']]],
    'limite vidée : jamais « tout » par défaut' => ['pharmacies-sites', ['parametres' => ['limite' => '']]],
    'liste à double espace' => ['prospection-find-websites', ['parametres' => ['departments' => '38  69']]],
    'liste à saut de ligne' => ['prospection-find-websites', ['parametres' => ['departments' => "38\n69"]]],
    'liste à guillemet' => ['prospection-find-websites', ['parametres' => ['departments' => '38 "']]],
    'apply sans empreinte' => ['pharmacies-import', ['parametres' => ['mode' => 'apply']]],
    'empreinte mal formée' => ['pharmacies-import', ['parametres' => ['empreinte' => 'abc']]],
    'catégorie 620' => ['finess-sante-enrichir', ['parametres' => ['categories' => '101,620']]],
    'catégorie à espace' => ['finess-sante-enrichir', ['parametres' => ['categories' => '101, 106']]],
]);

test('V4-18 un département seul est obligatoire et exact', function () {
    $c = ['parametres' => ['department' => ['type' => 'departement', 'libelle' => 'Département', 'defaut' => null]]] + Catalogue::trouver('pharmacies-sites');
    foreach ([[], ['department' => null], ['department' => ''], ['department' => ' 38'], ['department' => '38 '], ['department' => "38\n"], ['department' => '3 8'], ['department' => '20']] as $recus) {
        expect(Catalogue::valider($c, $recus)['erreurs'])->toHaveKey('department');
    }
    expect(Catalogue::valider($c, ['department' => '2A']))->toBe(['entrees' => ['department' => '2A'], 'erreurs' => []]);
});

test('V4-18 lancement : sur main seulement, paramètres complets, journalisé, jeton jamais rendu', function () {
    cgGithub();
    $u = cgCompte();
    $r = cgLancer($this, $u, 'prospection-find-websites', ['parametres' => ['departments' => '38', 'limit' => 100]])->assertStatus(202);

    $envois = cgDispatchs();
    expect($envois)->toHaveCount(1)
        ->and($envois[0]->url())->toBe('https://api.github.com/repos/will383842/axion-crm-pro/actions/workflows/prospection-find-websites.yml/dispatches')
        ->and($envois[0]->data())->toBe(['ref' => 'main', 'inputs' => ['departments' => '38', 'limit' => '100', 'retry' => 'false']])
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

test('V4-18 un run non terminé bloque', function (string $statut) {
    cgGithub(204, [['status' => $statut, 'conclusion' => null, 'created_at' => '2026-12-01T00:00:00Z', 'head_branch' => 'main']]);
    cgLancer($this, cgCompte(), 'pharmacies-sites')->assertStatus(409)->assertJsonPath('error', 'deja_en_cours');
    expect(cgDispatchs())->toBe([]);
    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'pharmacies-sites.yml/runs'));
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
        'prospection-find-websites',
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
        // Lancé à la main seulement, sans droit d'écriture sur le dépôt, et rien qui vide, purge ou reconfigure.
        expect(array_keys($declencheur))->toBe(['workflow_dispatch'], $cle)
            ->and($yaml['permissions'])->toBe(['contents' => 'read'], $cle)
            ->and($yaml['concurrency']['cancel-in-progress'])->toBeFalse($cle)
            ->and(preg_match('/artisan (?:\S*:)?(?:collect|purge\S*|migrate\S*|db:\S*)|git (?:push|pull)|>\s*\S*\.env\b|sed -i/', $texte))->toBe(0, $cle);
        // La durée maximale affichée couvre au moins le plus long des jobs.
        $max = max(array_map(fn (array $j) => $j['timeout-minutes'] ?? 0, $yaml['jobs']));
        expect($c['duree_max_minutes'])->toBeGreaterThanOrEqual($max, $cle);
    }
});

test('V4-18 propriétaire d’un autre espace : ni lecture ni lancement', function () {
    cgCompte();
    $autre = cgCompte('owner', false);
    $this->actingAs($autre)->getJson('/api/v1/collecte/github')->assertForbidden();
    cgLancer($this, $autre, 'pharmacies-sites')->assertForbidden();
    Http::assertNothingSent();
});

test('V4-18 propriété retirée : refusé', function () {
    $u = cgCompte();
    DB::table('user_workspaces')->where('user_id', $u->id)->update(['revoked_at' => now()]);
    cgLancer($this, $u, 'pharmacies-sites')->assertForbidden();
    Http::assertNothingSent();
});

test('V4-18 jeton d’API : refusé, même avec un code valide', function () {
    $jeton = cgCompte()->createToken('test')->plainTextToken;
    $this->withToken($jeton)->getJson('/api/v1/collecte/github')->assertForbidden();
    $this->withToken($jeton)->postJson('/api/v1/collecte/github/pharmacies-sites/lancer', [], ['X-Code-Confirmation' => CG_SECOURS . '0'])->assertForbidden();
    Http::assertNothingSent();
});

test('V4-18 sans double authentification active : refusé', function () {
    $u = cgCompte();
    $u->forceFill(['totp_secret' => null, 'totp_enabled_at' => null, 'totp_recovery_codes' => null])->save();
    cgLancer($this, $u, 'pharmacies-sites')->assertForbidden();
    Http::assertNothingSent();
});

test('V4-18 un code déjà servi ne lance pas une autre collecte', function () {
    cgGithub();
    $u = cgCompte();
    cgLancer($this, $u, 'pharmacies-sites', [], 0)->assertStatus(202);
    cgLancer($this, $u, 'pharmacies-enrichir', [], 0)->assertForbidden()->assertJsonPath('error', 'confirmation_refusee');
    expect(cgDispatchs())->toHaveCount(1);
});

test('V4-18 jeton mal formé : aucun appel, et sa valeur ne sort ni dans la réponse ni dans le journal', function () {
    config(['collecte_github.jeton' => "secret-invente\nsuite"]);
    Log::spy();
    $r = $this->actingAs(cgCompte())->getJson('/api/v1/collecte/github')->assertOk()->assertJsonPath('motif', 'jeton_absent');
    expect($r->getContent())->not->toContain('secret-invente');
    Http::assertNothingSent();
    Log::shouldNotHaveReceived('error');
});

test('V4-18 erreur inattendue du client HTTP : code neutre, sans détail', function () {
    Http::fake(fn () => throw new RuntimeException('detail-' . CG_JETON));
    $r = cgLancer($this, cgCompte(), 'pharmacies-sites')->assertStatus(502)->assertJsonPath('error', 'github_indisponible');
    expect($r->getContent())->not->toContain(CG_JETON);
});

test('V4-18 journal chaîné en panne : rien ne part', function () {
    cgGithub();
    $this->mock(AuditHashChain::class)->shouldReceive('record')->andThrow(new RuntimeException('panne'));
    cgLancer($this, cgCompte(), 'pharmacies-sites')->assertStatus(503)->assertJsonPath('error', 'journal_indisponible');
    expect(cgDispatchs())->toBe([]);
});

test('V4-18 paramètres non journalisés : rien ne part', function () {
    cgGithub();
    DB::statement("ALTER TABLE business_events ADD CONSTRAINT cg_panne CHECK (action <> 'collecte.github.lancement_demande')");
    cgLancer($this, cgCompte(), 'pharmacies-sites')->assertStatus(503)->assertJsonPath('error', 'journal_indisponible');
    expect(cgDispatchs())->toBe([]);
});

test('V4-18 la retenue est posée AVANT l’ordre, et levée si GitHub refuse nettement', function () {
    $pendant = null;
    Http::fake([
        'api.github.com/*/dispatches' => function () use (&$pendant) {
            $pendant = Cache::has('collecte-github:retenue:pharmacies-sites');

            return Http::response([], 422);
        },
        'api.github.com/*/runs*' => Http::response(['workflow_runs' => []]),
    ]);
    cgLancer($this, cgCompte(), 'pharmacies-sites')->assertStatus(502)->assertJsonPath('error', 'github_parametres_refuses');
    expect($pendant)->toBeTrue()->and(Cache::has('collecte-github:retenue:pharmacies-sites'))->toBeFalse();
});

test('V4-18 un run actif caché derrière plusieurs runs terminés bloque quand même', function () {
    $fini = ['status' => 'completed', 'conclusion' => 'cancelled', 'created_at' => null, 'head_branch' => 'main'];
    Http::fake(['api.github.com/*/runs*' => function (Request $r) use ($fini) {
        parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);

        return Http::response(['workflow_runs' => array_slice([...array_fill(0, 8, $fini), ['status' => 'in_progress'] + $fini], 0, (int) $q['per_page'])]);
    }]);
    cgLancer($this, cgCompte(), 'pharmacies-sites')->assertStatus(409);
    expect(cgDispatchs())->toBe([]);
});
