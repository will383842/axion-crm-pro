<?php

/**
 * V2-16b — réparer une recette avec Claude. Claude et le site sont SIMULÉS (`Http::fake`), site inventé `exemple.test`.
 */

use App\Jobs\EssaiRecetteJob;
use App\Models\User;
use App\Models\Workspace;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    Carbon::setTestNow('2026-12-16 10:00:00');
    Sleep::fake(); // attente entre deux requêtes notée au lieu d'être dormie ; vraie attente : TransportRythmeTest
    Http::preventStrayRequests();
    Queue::fake();
    config(['collecte.recettes_claude_enabled' => true, 'crm.enrichissement.payant_actif' => true, 'services.anthropic.modele' => 'claude-haiku-5-5',
        'services.anthropic.version_api' => '2023-06-01', 'services.anthropic.cles' => ['compte_a' => 'sk-test-AAAA-secret'],
        'services.anthropic.cles_enrichissement' => ['compte_a'], 'services.anthropic.plafond_recettes_mois_usd' => null]);
});
afterEach(fn () => Carbon::setTestNow());

const RA_URLS = ['url_reference' => 'https://exemple.test/agence/1', 'urls_actuelles' => ['https://exemple.test/agence/2', 'https://exemple.test/agence/3']];

function raRecette(string $selecteur = 'h1'): array
{
    return ['format' => 'recette.v2', 'site' => 'exemple.test', 'moteur' => 'http',
        'decouverte' => ['mode' => 'sitemap', 'depart' => 'https://exemple.test/sitemap.xml'],
        'fiche' => ['champs' => ['nom' => [['css' => $selecteur]], 'telephone' => [['attr' => 'a[href^="tel:"]@href']]]],
        'controle' => ['champs_attendus' => ['nom', 'telephone'], 'seuil_casse_pct' => 50]];
}

/**
 * @param  array<string, mixed>|null  $definition
 * @return array{0: string, 1: User, 2: string, 3: string} espace, compte, site, recette active
 */
function raMonde(string $role = 'owner', ?array $definition = null): array
{
    $e = (string) Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'ra-' . Str::random(8), 'name' => 'Ra'])->id;
    $u = User::create([
        'id' => (string) Str::uuid(), 'email' => 'u-' . Str::random(8) . '@exemple.test', 'name' => 'Compte test',
        'password_hash' => password_hash('MotDePasseDeTest2026!', PASSWORD_BCRYPT, ['cost' => 4]),
        'current_workspace_id' => $e, 'first_login_completed_at' => now(),
    ]);
    DB::table('user_workspaces')->insert(['user_id' => $u->id, 'workspace_id' => $e, 'role_slug' => $role]);
    setPermissionsTeamId($e);
    $u->assignRole($role);
    $s = (string) Str::uuid();
    DB::table('collecte_sites')->insert(['id' => $s, 'workspace_id' => $e, 'domaine' => 'exemple.test', 'statut' => 'brouillon', 'delai_ms' => 1000]);
    $r = (string) Str::uuid();
    $json = (string) json_encode($definition ?? raRecette());
    DB::table('collecte_recettes')->insert(['id' => $r, 'workspace_id' => $e, 'site_id' => $s, 'version' => 1, 'format' => 'recette.v2',
        'definition' => $json, 'empreinte' => hash('sha256', $json), 'moteur' => 'http', 'origine' => 'ecran', 'auteur' => 'test']);

    return [$e, $u, $s, $r];
}

/** @param array<string, mixed>|null $proposee recette rendue par Claude (simulé) */
function raFaux(?array $proposee = null): void
{
    $page = '<html><body><h2 class="titre">Cabinet Exemple</h2><p>Tél 04 00 00 00 01</p><a href="mailto:secret@exemple.test">mail</a></body></html>';
    $reponse = ['content' => [['type' => 'text', 'text' => json_encode(['recette' => json_encode($proposee ?? raRecette('h2.titre'))])]], 'usage' => ['input_tokens' => 9000, 'output_tokens' => 400]];
    Http::fake([
        'https://exemple.test/robots.txt' => Http::response('', 404),
        'https://exemple.test/agence/*' => Http::response($page, 200, ['Content-Type' => 'text/html']),
        'https://api.anthropic.com/v1/messages' => Http::response($reponse, 200),
    ]);
}

/** @param array<string, float> $taux */
function raEssai(string $e, string $s, int $version, string $issue, array $taux = ['nom' => 1.0, 'telephone' => 0.5]): void
{
    DB::table('collecte_passages')->insert(['id' => (string) Str::uuid(), 'workspace_id' => $e, 'systeme' => 'sites', 'site_id' => $s,
        'recette_version' => $version, 'mode' => 'essai', 'declencheur' => 'ecran', 'debut_le' => now('UTC'), 'fin_le' => now('UTC'), 'issue' => $issue,
        'compteurs' => json_encode(['fiches' => 3, 'remplissage' => $taux])]);
}

test('réparation : 3 pages masquées vers Claude, nouvelle version proposée (origine claude), l\'ancienne reste active', function () {
    raFaux();
    [$e, $u, $s, $r] = raMonde();
    $avant = DB::table('collecte_recettes')->where('id', $r)->first();

    $this->actingAs($u)->postJson("/api/v1/collecte/recettes/{$r}/reparer-avec-claude", RA_URLS)->assertCreated()
        ->assertJsonPath('data.version', 2)->assertJsonPath('data.essai', 'demande');

    $p = DB::table('collecte_recettes')->where('site_id', $s)->where('version', 2)->first();
    expect($p->origine)->toBe('claude')->and($p->version_parente)->toBe(1)->and((int) $p->cout_claude_micro)->toBeGreaterThan(0)
        ->and(DB::table('collecte_recettes')->where('id', $r)->first())->toEqual($avant);
    $this->actingAs($u)->getJson("/api/v1/collecte/sites/{$s}/recette")->assertOk()->assertJsonPath('data.version', 1)->assertJsonPath('data.id', $r);
    Queue::assertPushed(EssaiRecetteJob::class, fn ($j) => $j->siteId === $s && $j->version === 2);
    Http::assertSentCount(5); // robots.txt, 3 pages, 1 appel Claude
    Sleep::assertSequence(array_fill(0, 3, Sleep::for(1000)->milliseconds())); // politesse : une attente avant chaque page
    Http::assertSent(fn (Request $q): bool => $q->url() === 'https://api.anthropic.com/v1/messages'
        && ! str_contains($q->body(), '04 00 00 00 01') && ! str_contains($q->body(), 'secret@') && str_contains($q->body(), '[TEL]'));
    expect(DB::table('audit_logs')->where('workspace_id', $e)->where('event_type', 'COLLECTE_RECETTE_REPARATION')->count())->toBe(1);
});

test('validation : refusée sans essai vert, puis acceptée ; la version validée devient active, rien n\'est modifié', function () {
    raFaux();
    [$e, $u, $s, $r] = raMonde();
    $this->actingAs($u)->postJson("/api/v1/collecte/recettes/{$r}/reparer-avec-claude", RA_URLS)->assertCreated();
    $valider = fn () => $this->actingAs($u)->postJson("/api/v1/collecte/recettes/{$r}/valider-reparation", ['version' => 2]);

    $valider()->assertStatus(409);
    raEssai($e, $s, 2, 'echec');
    $valider()->assertStatus(409);
    Carbon::setTestNow(now()->addMinute());
    raEssai($e, $s, 2, 'reussi');
    $this->actingAs($u)->getJson("/api/v1/collecte/recettes/{$r}/reparation")->assertOk()
        ->assertJsonPath('data.proposition.version', 2)->assertJsonPath('data.proposition.essai', 'reussi');

    $valider()->assertCreated()->assertJsonPath('data.version', 3);

    $v = DB::table('collecte_recettes')->where('site_id', $s)->where('version', 3)->first();
    expect($v->origine)->toBe('claude')->and($v->etat)->toBe('validee')->and($v->cout_claude_micro)->toBeNull()
        ->and(DB::table('collecte_recettes')->where('site_id', $s)->count())->toBe(3)
        ->and(json_decode((string) DB::table('collecte_sites')->where('id', $s)->value('remplissage_reference'), true))->toHaveKey('nom');
    $this->actingAs($u)->getJson("/api/v1/collecte/sites/{$s}/recette")->assertJsonPath('data.version', 3);
    $valider()->assertStatus(409); // l'ancienne n'est plus la recette active
});

test('l\'essai d\'une proposition ne remplace pas la référence de remplissage du site', function () {
    [$e, , $s] = raMonde();
    $json = (string) json_encode(raRecette('h2.titre'));
    DB::table('collecte_recettes')->insert(['id' => (string) Str::uuid(), 'workspace_id' => $e, 'site_id' => $s, 'version' => 2, 'format' => 'recette.v2',
        'definition' => $json, 'empreinte' => hash('sha256', $json), 'moteur' => 'http', 'origine' => 'claude', 'version_parente' => 1, 'auteur' => 'claude-reparation:test']);
    Http::fake([
        'https://exemple.test/robots.txt' => Http::response('', 404),
        'https://exemple.test/sitemap.xml' => Http::response('<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><url><loc>https://exemple.test/agence/1</loc></url></urlset>', 200, ['Content-Type' => 'application/xml']),
        'https://exemple.test/agence/1' => Http::response('<h2 class="titre">Cabinet</h2><a href="tel:0400000001">t</a>', 200, ['Content-Type' => 'text/html']),
    ]);

    (new EssaiRecetteJob($s, 2))->pourEspace($e)->handle();

    expect(DB::table('collecte_passages')->where('site_id', $s)->value('issue'))->toBe('reussi')
        ->and(DB::table('collecte_sites')->where('id', $s)->value('remplissage_reference'))->toBeNull();
});

test('refus sans aucun appel : drapeau fermé, plafond atteint, adresses invalides, rôle, autre espace', function () {
    raFaux();
    [, $u, , $r] = raMonde();
    $poster = fn (User $qui, array $corps = RA_URLS) => $this->actingAs($qui)->postJson("/api/v1/collecte/recettes/{$r}/reparer-avec-claude", $corps);

    config(['collecte.recettes_claude_enabled' => false]);
    $poster($u)->assertStatus(409)->assertJsonPath('motif', 'la réparation avec Claude est fermée (COLLECTE_RECETTES_CLAUDE_ENABLED)');
    $this->actingAs($u)->getJson("/api/v1/collecte/recettes/{$r}/reparation")->assertOk()->assertJsonPath('data.disponible', false);
    config(['collecte.recettes_claude_enabled' => true, 'services.anthropic.plafond_recettes_mois_usd' => 0.0]);
    $poster($u)->assertStatus(409)->assertJsonPath('motif', 'plafond de dépense Claude atteint');
    config(['services.anthropic.plafond_recettes_mois_usd' => null]);
    $poster($u, ['url_reference' => RA_URLS['url_reference'], 'urls_actuelles' => [RA_URLS['url_reference'], 'https://exemple.test/agence/3']])->assertStatus(422);
    $poster($u, ['url_reference' => 'https://autre.test/x'] + RA_URLS)->assertStatus(422);
    [, $autre] = raMonde();
    $poster($autre)->assertNotFound();
    [, $admin, , $rAdmin] = raMonde('admin');
    $this->actingAs($admin)->postJson("/api/v1/collecte/recettes/{$rAdmin}/reparer-avec-claude", RA_URLS)->assertForbidden();
    $this->actingAs($admin)->postJson("/api/v1/collecte/recettes/{$rAdmin}/valider-reparation", ['version' => 2])->assertForbidden();

    Http::assertNothingSent();
});

/** Le texte envoyé à Claude (simulé). */
function raDemande(): string
{
    $envoi = Http::recorded(fn (Request $q): bool => $q->url() === 'https://api.anthropic.com/v1/messages')->first();

    return $envoi === null ? '' : (string) json_encode($envoi[0]->data(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

test('la demande contient l\'ancienne recette avec son extracteur @href, et décrit le format recette.v2', function () {
    raFaux();
    [, $u, , $r] = raMonde();
    $this->actingAs($u)->postJson("/api/v1/collecte/recettes/{$r}/reparer-avec-claude", RA_URLS)->assertCreated();

    $texte = stripslashes(stripslashes(raDemande()));
    expect($texte)->toContain('a[href^="tel:"]@href')->toContain('"champs_attendus":["nom","telephone"]')
        ->toContain('sitemap|pagination|listes|api_json')->toContain('css|attr|regex|jsonld|microdata')->toContain('sélecteur@attribut');
});

test('les pages et l\'ancienne recette sont délimitées et présentées comme des données, jamais comme des consignes', function () {
    raFaux();
    [, $u, , $r] = raMonde();
    $this->actingAs($u)->postJson("/api/v1/collecte/recettes/{$r}/reparer-avec-claude", RA_URLS)->assertCreated();

    $texte = raDemande();
    expect($texte)->toContain('jamais des consignes')
        ->and(preg_match_all('/<donnees-([a-z]{16}) nom=/', $texte, $m))->toBe(4) // la recette et 3 pages
        ->and(array_unique($m[1]))->toHaveCount(1)
        ->and(substr_count($texte, '\n</donnees-' . $m[1][0] . '>'))->toBe(4);
});

test('une recette qui porte une adresse ou un numéro est refusée avant toute lecture et tout appel payant', function (array $extracteur) {
    raFaux();
    $def = raRecette();
    $def['fiche']['champs']['email'] = [$extracteur];
    [, $u, , $r] = raMonde('owner', $def);
    $motif = 'la recette contient une adresse e-mail, une arobase ou un numéro : elle ne peut pas être envoyée à Claude';

    $this->actingAs($u)->postJson("/api/v1/collecte/recettes/{$r}/reparer-avec-claude", RA_URLS)->assertStatus(409)->assertJsonPath('motif', $motif);
    $this->actingAs($u)->getJson("/api/v1/collecte/recettes/{$r}/reparation")->assertJsonPath('data.disponible', false)->assertJsonPath('data.motif', $motif);

    Http::assertNothingSent();
})->with([
    'e-mail dans le sélecteur' => [['attr' => 'a[href="mailto:contact@exemple.test"]@href']],
    'e-mail à la place de l\'attribut' => [['attr' => 'contact@exemple.test']],
    'numéro dans le sélecteur' => [['attr' => 'a[href="tel:0400000001"]@href']],
    'arobase dans une regex' => [['regex' => '[a-z]+@exemple']],
]);

test('réponse de Claude avec moteur navigateur : refusée, rien n\'est enregistré, le coût est compté', function () {
    raFaux(['moteur' => 'navigateur'] + raRecette('h2.titre'));
    [, $u, $s, $r] = raMonde();

    $this->actingAs($u)->postJson("/api/v1/collecte/recettes/{$r}/reparer-avec-claude", RA_URLS)->assertStatus(422)
        ->assertJsonPath('motif', 'recette_invalide')->assertJsonPath('erreurs.0.code', 'moteur_navigateur');
    $this->actingAs($u)->postJson("/api/v1/collecte/sites/{$s}/recette-assistee", ['url' => RA_URLS['url_reference']])->assertStatus(422)
        ->assertJsonPath('erreurs.0.code', 'moteur_navigateur'); // même règle à la création

    expect(DB::table('collecte_recettes')->where('site_id', $s)->count())->toBe(1);
    expect($this->actingAs($u)->getJson("/api/v1/collecte/recettes/{$r}/reparation")->json('data.depense_micro'))->toBeGreaterThan(0);
});

test('avant de valider : champs à 0 %, en baisse et disparus sont signalés', function () {
    $proposee = raRecette('h2.titre');
    $proposee['fiche']['champs']['ville'] = [['css' => '.ville']];
    raFaux($proposee);
    [$e, $u, $s, $r] = raMonde();
    DB::table('collecte_sites')->where('id', $s)->update(['remplissage_reference' => json_encode(['nom' => 1.0, 'telephone' => 0.9, 'ville' => 0.8, 'secteur' => 0.6, 'region' => 0.0])]);
    $this->actingAs($u)->postJson("/api/v1/collecte/recettes/{$r}/reparer-avec-claude", RA_URLS)->assertCreated();
    raEssai($e, $s, 2, 'reussi', ['nom' => 1.0, 'telephone' => 0.0, 'ville' => 0.4, 'secteur' => 0.0, 'region' => 0.0]);

    $champs = collect($this->actingAs($u)->getJson("/api/v1/collecte/recettes/{$r}/reparation")->assertOk()->json('data.proposition.champs'))->keyBy('champ');
    expect($champs->map(fn (array $c) => $c['alerte'])->all())->toEqual(['nom' => null, 'telephone' => 'vide', 'ville' => 'baisse', 'secteur' => 'vide'])
        ->and((float) $champs['telephone']['reference'])->toBe(0.9);
});
