<?php

use App\Crm\Collecte\IngestionCommerciauxCollectes;
use App\Crm\Collecte\OriginesCommerciaux;
use App\Models\User;
use App\Models\Workspace;
use App\Support\WorkspaceContext;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/*
 * V2-04 (reste) — d'où vient chaque information, et décision d'une personne sur les désaccords et les doublons.
 * La collecte propose, rien n'est écrasé ni fusionné seul. Données inventées.
 */
uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    config()->set('crm.provenance_tiers.cle_empreinte_telephone', str_repeat('k', 40));
});

const PPR = '/api/v1/prospects-apporteurs';

/** @return array{0: string, 1: string} [espace, site] */
function pprEspace(): array
{
    $e = (string) Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'ppr-' . Str::random(8), 'name' => 'Ppr'])->id;
    $site = (string) Str::uuid();
    DB::table('collecte_sites')->insert(['id' => $site, 'workspace_id' => $e, 'domaine' => 's-' . Str::lower(Str::random(8)) . '.exemple.test']);

    return [$e, $site];
}

function pprCompte(string $espace, string $role = 'admin'): string
{
    $u = User::create([
        'id' => (string) Str::uuid(), 'email' => 'u-' . Str::random(8) . '@exemple.test', 'name' => 'Compte test',
        'password_hash' => password_hash('MotDePasseDeTest2026!', PASSWORD_BCRYPT, ['cost' => 4]),
        'current_workspace_id' => $espace, 'first_login_completed_at' => now(),
    ]);
    DB::table('user_workspaces')->insert(['user_id' => $u->id, 'workspace_id' => $espace, 'role_slug' => $role]);
    setPermissionsTeamId($espace);
    $u->assignRole($role);
    Sanctum::actingAs($u);

    return (string) $u->id;
}

/** @param  array<string, mixed>  ...$lignes */
function pprRecevoir(string $e, string $site, array ...$lignes): array
{
    return (new IngestionCommerciauxCollectes)->recevoir($e, $site, $lignes);
}

/** Une fiche, puis la même page avec d'autres valeurs. Rend l'identifiant de la fiche. */
function pprConflit(string $e, string $site, array $avant = ['nom' => 'Agent Fictif'], array $apres = ['nom' => 'Autre Fictif'], string $page = 'a'): string
{
    pprRecevoir($e, $site, ['url' => "https://exemple.test/{$page}"] + $avant);
    pprRecevoir($e, $site, ['url' => "https://exemple.test/{$page}"] + $apres);

    return (string) DB::table('commerciaux_collectes')->where('workspace_id', $e)->where('url', "https://exemple.test/{$page}")->value('id');
}

/** @return array{0: string, 1: string} deux fiches proposées comme doublon (la seconde porte le numéro) */
function pprDoublon(string $e, string $site): array
{
    pprRecevoir($e, $site, ['url' => 'https://exemple.test/a', 'nom' => 'Agent Fictif'], ['url' => 'https://exemple.test/b', 'telephone' => '0612345678']);
    pprRecevoir($e, $site, ['url' => 'https://exemple.test/a', 'telephone' => '0612345678']);
    $id = fn (string $p): string => (string) DB::table('commerciaux_collectes')->where('url', "https://exemple.test/{$p}")->value('id');

    return [$id('a'), $id('b')];
}

function pprFile($test, string $filtre = ''): array
{
    return $test->getJson(PPR . '/propositions' . $filtre)->assertOk()->json('data');
}

function pprDecider($test, array $p, string $choix, array $plus = [])
{
    return $test->postJson(PPR . "/propositions/{$p['id']}/decision", $plus + ['choix' => $choix, 'empreinte' => $p['empreinte']]);
}

test('la fiche dit d\'où vient chaque information : page, passage, date, et les autres valeurs vues', function () {
    [$e, $site] = pprEspace();
    pprCompte($e);
    $passage = (string) Str::uuid();
    DB::table('collecte_passages')->insert(['id' => $passage, 'workspace_id' => $e, 'systeme' => 'sites', 'site_id' => $site, 'mode' => 'reel', 'declencheur' => 'commande']);
    $f = pprConflit($e, $site, ['nom' => 'Agent Fictif', 'code_postal' => '38000', 'passage_id' => $passage]);

    $o = collect($this->getJson(PPR . "/{$f}")->assertOk()->assertJsonPath('data.a_decider', 1)->json('data.origines'));
    $nom = $o->where('champ', 'nom')->values();
    expect($nom[0])->toMatchArray(['valeur' => 'Agent Fictif', 'retenue' => true, 'origine' => 'collecte', 'url' => 'https://exemple.test/a', 'passage_id' => $passage])
        ->and($nom[0]['vu_le'])->not->toBeNull()->and($nom[0]['passage_le'])->not->toBeNull()
        ->and($nom[1])->toMatchArray(['valeur' => 'Autre Fictif', 'retenue' => false])
        ->and($o->firstWhere('champ', 'departement')['origine'])->toBe('collecte');

    $this->putJson(PPR . "/{$f}", ['nom' => 'Corrigé Fictif'])->assertOk();
    expect($this->getJson(PPR . "/{$f}")->json('data.origines.0'))->toMatchArray(['valeur' => 'Corrigé Fictif', 'retenue' => true, 'origine' => 'manuelle', 'site' => null]);
});

test('une valeur d\'avant le suivi est dite inconnue, jamais inventée ; corrigée avant le suivi, elle reste une saisie', function () {
    [$e, $site] = pprEspace();
    pprCompte($e);
    $f = (string) Str::uuid();
    DB::table('commerciaux_collectes')->insert(['id' => $f, 'workspace_id' => $e, 'site_id' => $site, 'url' => 'https://exemple.test/a', 'moteur' => 'http', 'nom' => 'Ancien Fictif', 'code_postal' => '38000']);
    WorkspaceContext::set($e);
    DB::table('commerciaux_collectes')->where('id', $f)->update(['nom' => 'Corrigé Fictif']);
    DB::statement('ALTER TABLE commerciaux_collectes_historique DISABLE TRIGGER USER');
    DB::table('commerciaux_collectes_historique')->update(['remplace_le' => now()->subMonth()]);
    DB::statement('ALTER TABLE commerciaux_collectes_historique ENABLE TRIGGER USER');
    $o = collect($this->getJson(PPR . "/{$f}")->json('data.origines'))->keyBy('champ');
    expect($o['nom']['origine'])->toBe('manuelle')->and($o['code_postal']['origine'])->toBe('inconnue');

    pprRecevoir($e, $site, ['url' => 'https://exemple.test/a', 'nom' => 'Corrigé Fictif'], ['url' => 'https://exemple.test/a', 'nom' => 'Ancien Fictif']);
    expect(pprFile($this))->toBe([])->and($this->getJson(PPR . "/{$f}")->json('data.origines.0.origine'))->toBe('manuelle');
});

test('un désaccord est proposé une seule fois, avec les deux valeurs et leur origine ; la fiche ne bouge pas', function () {
    [$e, $site] = pprEspace();
    pprCompte($e, 'viewer');
    $f = pprConflit($e, $site);
    pprRecevoir($e, $site, ['url' => 'https://exemple.test/a', 'nom' => 'AUTRE FICTIF']);

    $file = pprFile($this);
    expect($file)->toHaveCount(1)
        ->and($file[0])->toMatchArray(['type' => 'conflit', 'champ' => 'nom', 'decidable' => true])
        ->and($file[0]['fiches'][0]['champs']['nom'])->toMatchArray(['valeur' => 'Agent Fictif', 'origine' => 'collecte', 'url' => 'https://exemple.test/a'])
        ->and($file[0]['proposee'])->toMatchArray(['valeur' => 'Autre Fictif', 'origine' => 'collecte'])
        ->and(DB::table('commerciaux_collectes')->where('id', $f)->value('nom'))->toBe('Agent Fictif');
    $this->getJson(PPR)->assertOk()->assertJsonPath('a_decider', 1);
    pprDecider($this, $file[0], 'remplacer')->assertStatus(403); // lire ne suffit pas pour décider
});

test('remplacer : la valeur est écrite, l\'ancienne gardée, la décision tracée ; un double clic ne fait rien de plus', function () {
    [$e, $site] = pprEspace();
    $u = pprCompte($e);
    $f = pprConflit($e, $site, ['code_postal' => '38000'], ['code_postal' => '69001']);
    expect(DB::table('commerciaux_collectes')->where('id', $f)->value('departement'))->toBe('38');
    [$p] = pprFile($this);

    pprDecider($this, $p, 'remplacer')->assertOk()->assertJsonPath('data.statut', 'remplacee');
    pprDecider($this, $p, 'remplacer')->assertStatus(409);
    pprDecider($this, $p, 'garder')->assertStatus(409);

    $l = DB::table('commerciaux_collectes')->where('id', $f)->first();
    $d = DB::table('commerciaux_collectes_propositions')->where('id', $p['id'])->first();
    expect($l->code_postal)->toBe('69001')->and($l->departement)->toBe('69')
        ->and(DB::table('commerciaux_collectes_historique')->where('champ', 'code_postal')->pluck('valeur')->all())->toBe(['38000'])
        ->and($d->statut)->toBe('remplacee')->and($d->decide_par)->toBe($u)->and($d->decide_le)->not->toBeNull()
        ->and(DB::table('audit_logs')->where('event_type', 'PROSPECT_PROPOSITION_DECIDEE')->count())->toBe(1);
    // L'ancienne valeur, revue par la collecte, ne repose pas la question.
    pprRecevoir($e, $site, ['url' => 'https://exemple.test/a', 'code_postal' => '38000']);
    expect(pprFile($this))->toBe([]);
});

test('garder ferme la question pour de bon ; plus tard la garde ouverte, à part', function () {
    [$e, $site] = pprEspace();
    pprCompte($e);
    $f = pprConflit($e, $site);
    [$p] = pprFile($this);
    $this->postJson(PPR . "/propositions/{$p['id']}/decision", ['choix' => 'plus_tard'])->assertOk();
    expect(pprFile($this))->toBe([])->and(pprFile($this, '?vue=plus_tard'))->toHaveCount(1);
    $this->getJson(PPR . "/{$f}")->assertJsonPath('data.a_decider', 0)->assertJsonPath('data.a_plus_tard', 1);
    $this->getJson(PPR . '/propositions')->assertJsonPath('totaux', ['a_decider' => 0, 'plus_tard' => 1]);

    pprDecider($this, $p, 'garder')->assertOk();
    pprRecevoir($e, $site, ['url' => 'https://exemple.test/a', 'nom' => 'Autre Fictif']);
    expect(pprFile($this))->toBe([])->and(pprFile($this, '?vue=plus_tard'))->toBe([])
        ->and(DB::table('commerciaux_collectes')->where('id', $f)->value('nom'))->toBe('Agent Fictif');
});

test('une saisie à la main gagne : elle ferme le désaccord, et la collecte n\'en ouvre plus contre elle', function () {
    [$e, $site] = pprEspace();
    pprCompte($e);
    $f = pprConflit($e, $site);
    [$p] = pprFile($this);
    $this->putJson(PPR . "/{$f}", ['nom' => 'Corrigé Fictif'])->assertOk();
    pprRecevoir($e, $site, ['url' => 'https://exemple.test/a', 'nom' => 'Troisième Fictif']);

    expect(pprFile($this))->toBe([])->and(DB::table('commerciaux_collectes_propositions')->value('statut'))->toBe('caduque');
    pprDecider($this, $p, 'remplacer')->assertStatus(409);
    expect(DB::table('commerciaux_collectes')->where('id', $f)->value('nom'))->toBe('Corrigé Fictif');
});

test('une fiche changée depuis l\'affichage arrête la décision, sans rien écrire', function () {
    [$e, $site] = pprEspace();
    pprCompte($e);
    $f = pprConflit($e, $site);
    [$p] = pprFile($this);
    DB::table('commerciaux_collectes')->where('id', $f)->update(['nom' => 'Changé Fictif']);
    pprDecider($this, $p, 'remplacer')->assertStatus(409)->assertJsonPath('message', 'La fiche a changé depuis l\'affichage : relisez-la, puis décidez.');
    $this->postJson(PPR . "/propositions/{$p['id']}/decision", ['choix' => 'remplacer'])->assertStatus(422);
    pprDecider($this, $p, 'distinctes')->assertStatus(422);
    expect(DB::table('commerciaux_collectes_propositions')->value('statut'))->toBe('en_attente');
});

test('une opposition gagne toujours : fiche opposée retirée de la file, numéro opposé jamais repris', function () {
    [$e, $site] = pprEspace();
    pprCompte($e);
    $f = pprConflit($e, $site, ['telephone' => '0612345678'], ['telephone' => '0687654321']);
    [$p] = pprFile($this);
    DB::table('opt_out')->insert(['phone' => '0687654321', 'scope' => 'business', 'source' => 'test', 'created_at' => now()]);
    pprDecider($this, $p, 'remplacer')->assertStatus(409)->assertJsonPath('message', 'Ce numéro est opposé : il ne peut pas être repris.');
    expect(DB::table('commerciaux_collectes')->where('id', $f)->value('telephone'))->toBe('+33612345678');

    DB::table('commerciaux_collectes')->where('id', $f)->update(['oppose_le' => now()]);
    expect(pprFile($this))->toBe([]);
    pprDecider($this, $p, 'garder')->assertStatus(409);
});

test('un doublon suspecté se décide : fusion sans perte vers la fiche choisie, une seule fois', function () {
    [$e, $site] = pprEspace();
    $u = pprCompte($e);
    [$a, $b] = pprDoublon($e, $site);
    DB::table('commerciaux_collectes_oppositions_canaux')->insert(['workspace_id' => $e, 'commercial_id' => $a, 'canal' => 'sms', 'source' => 'test']);
    $file = pprFile($this);
    expect($file)->toHaveCount(1)->and($file[0])->toMatchArray(['type' => 'fusion', 'motif' => 'meme_telephone'])->and($file[0]['fiches'])->toHaveCount(2)
        ->and(DB::table('commerciaux_collectes')->whereNotNull('fusionnee_dans')->count())->toBe(0); // rien de fusionné seul

    pprDecider($this, $file[0], 'fusionner', ['principale' => (string) Str::uuid()])->assertStatus(422);
    pprDecider($this, $file[0], 'fusionner', ['principale' => $b])->assertOk()->assertJsonPath('data', ['id' => $file[0]['id'], 'statut' => 'fusionnee', 'prospect_id' => $b]);
    pprDecider($this, $file[0], 'fusionner', ['principale' => $a])->assertStatus(409);

    $doublon = DB::table('commerciaux_collectes')->where('id', $a)->first();
    $d = DB::table('commerciaux_collectes_propositions')->first();
    expect($doublon->fusionnee_dans)->toBe($b)->and($doublon->nom)->toBe('Agent Fictif')
        ->and(DB::table('commerciaux_collectes_sources')->where('commercial_id', $b)->count())->toBe(2)
        ->and(DB::table('commerciaux_collectes_oppositions_canaux')->where('commercial_id', $b)->where('canal', 'sms')->exists())->toBeTrue()
        ->and($d->retenu_id)->toBe($b)->and($d->decide_par)->toBe($u);
    // Le doublon revu par la collecte complète la fiche principale, sans rouvrir la question.
    pprRecevoir($e, $site, ['url' => 'https://exemple.test/a', 'nom' => 'Agent Fictif', 'telephone' => '0612345678']);
    expect(pprFile($this))->toBe([])->and(DB::table('commerciaux_collectes')->where('id', $b)->value('nom'))->toBe('Agent Fictif');
});

test('deux personnes différentes : la paire n\'est plus proposée ; un rattachement reporte les autres doublons', function () {
    [$e, $site] = pprEspace();
    pprCompte($e);
    [$a, $b] = pprDoublon($e, $site);
    pprRecevoir($e, $site, ['url' => 'https://exemple.test/a', 'code_postal' => '38000'], ['url' => 'https://exemple.test/c', 'nom' => 'agent fictif', 'code_postal' => '38000']);
    $c = (string) DB::table('commerciaux_collectes')->where('url', 'https://exemple.test/c')->value('id');

    // C rattachée à B : le doublon possible A-C devient A-B, déjà posé : pas de question en double.
    $this->postJson(PPR . "/{$c}/rattacher", ['vers' => $b])->assertOk();
    expect(pprFile($this))->toHaveCount(1);
    [$p] = pprFile($this);
    pprDecider($this, $p, 'distinctes')->assertOk();
    pprRecevoir($e, $site, ['url' => 'https://exemple.test/a', 'telephone' => '0612345678']);
    expect(pprFile($this))->toBe([])->and(DB::table('commerciaux_collectes')->where('id', $a)->value('fusionnee_dans'))->toBeNull();
});

test('cloisonnement : ni lecture, ni décision, ni proposition croisée entre deux espaces', function () {
    [$e, $site] = pprEspace();
    [$e2, $site2] = pprEspace();
    pprConflit($e, $site);
    pprRecevoir($e, $site, ['url' => 'https://exemple.test/b', 'nom' => 'Même Fictif', 'telephone' => '0612345678', 'code_postal' => '38000']);
    pprCompte($e);
    [$p] = pprFile($this);

    $r = pprRecevoir($e2, $site2, ['url' => 'https://exemple.test/z', 'nom' => 'Même Fictif', 'code_postal' => '38000']);
    $r2 = pprRecevoir($e2, $site2, ['url' => 'https://exemple.test/z', 'telephone' => '0612345678']);
    expect($r['fusions_proposees'])->toBe(0)->and($r2['fusions_proposees'])->toBe(0);
    pprCompte($e2);
    expect(pprFile($this))->toBe([]);
    pprDecider($this, $p, 'remplacer')->assertStatus(404);
});

test('sans le droit de voir les numéros : masqués dans la file et sur la fiche, et pas décidables', function () {
    [$e, $site] = pprEspace();
    $f = pprConflit($e, $site, ['telephone' => '0612345678'], ['telephone' => '0687654321']);
    pprCompte($e, 'viewer');
    [$p] = pprFile($this);
    $fiche = $this->getJson(PPR . "/{$f}")->getContent();
    foreach (['612345678', '687654321'] as $n) {
        expect(json_encode($p))->not->toContain($n)->and($fiche)->not->toContain($n);
    }
    expect($p['decidable'])->toBeFalse();
});

test('un code postal refusé ne donne pas son département à la fiche', function () {
    [$e, $site] = pprEspace();
    $f = pprConflit($e, $site, ['code_postal' => '98000'], ['code_postal' => '69000']);
    $l = DB::table('commerciaux_collectes')->where('id', $f)->first();
    expect($l->code_postal)->toBe('98000')->and($l->departement)->toBeNull();
});

/** @return array{0: string, 1: string} deux homonymes de même code postal, chacun son numéro : une question « même personne ? » */
function pprHomonymes(string $e, string $site): array
{
    pprRecevoir(
        $e,
        $site,
        ['url' => 'https://exemple.test/a', 'nom' => 'Agent Fictif', 'code_postal' => '38000', 'telephone' => '0612345678'],
        ['url' => 'https://exemple.test/b', 'nom' => 'Agent Fictif', 'code_postal' => '38000', 'telephone' => '0687654321'],
    );
    $id = fn (string $p): string => (string) DB::table('commerciaux_collectes')->where('url', "https://exemple.test/{$p}")->value('id');

    return [$id('a'), $id('b')];
}

/** Une opposition arrivée APRÈS la collecte, connue par le numéro seul : rien n'est posé sur la fiche. */
function pprOptOut(string $numero): void
{
    DB::table('opt_out')->insert(['phone' => $numero, 'scope' => 'business', 'source' => 'test', 'created_at' => now()]);
}

/** @return list<string> canaux posés sur la fiche */
function pprPoses(string $fiche): array
{
    return DB::table('commerciaux_collectes_oppositions_canaux')->where('commercial_id', $fiche)->orderBy('canal')->pluck('canal')->all();
}

test('fusion : une opposition connue par le seul numéro du doublon ferme aussi la fiche gardée', function () {
    [$e, $site] = pprEspace();
    pprCompte($e);
    [$a, $b] = pprHomonymes($e, $site);
    pprOptOut('0687654321');
    [$p] = pprFile($this);
    // Les cartes le disent avant de décider.
    expect(collect($p['fiches'])->pluck('oppositions', 'id')->all())->toEqual([$a => [], $b => ['appel', 'sms']]);

    pprDecider($this, $p, 'fusionner', ['principale' => $a])->assertOk();
    expect(pprPoses($a))->toBe(['appel', 'sms']);
    $this->getJson(PPR . "/{$a}")->assertOk()->assertJsonPath('data.oppositions', ['appel', 'sms'])->assertJsonPath('data.telephone', '+33612345678');
});

test('remplacer un numéro opposé ne rouvre pas la personne : le nouveau numéro reste fermé', function () {
    [$e, $site] = pprEspace();
    pprCompte($e);
    $f = pprConflit($e, $site, ['telephone' => '0612345678'], ['telephone' => '0687654321']);
    pprOptOut('0612345678');
    [$p] = pprFile($this);
    expect($p['fiches'][0]['oppositions'])->toBe(['appel', 'sms']);

    pprDecider($this, $p, 'remplacer')->assertOk();
    $this->getJson(PPR . "/{$f}")->assertOk()->assertJsonPath('data.telephone', '+33687654321')->assertJsonPath('data.oppositions', ['appel', 'sms']);
});

test('clé d\'empreinte absente : fusion refusée (503), rien n\'est écrit, et les cartes montrent appel et SMS fermés', function () {
    [$e, $site] = pprEspace();
    pprCompte($e);
    [$a, $b] = pprHomonymes($e, $site);
    config()->set('crm.provenance_tiers.cle_empreinte_telephone', null);
    [$p] = pprFile($this);
    expect(array_column($p['fiches'], 'oppositions'))->toBe([['appel', 'sms'], ['appel', 'sms']]);

    pprDecider($this, $p, 'fusionner', ['principale' => $a])->assertStatus(503);
    expect(DB::table('commerciaux_collectes')->where('id', $b)->value('fusionnee_dans'))->toBeNull()->and(pprPoses($a))->toBe([])
        ->and(DB::table('commerciaux_collectes_sources')->where('commercial_id', $a)->count())->toBe(1)
        ->and(DB::table('commerciaux_collectes_propositions')->value('statut'))->toBe('en_attente');
});

test('une question tranchée ne se rejoue pas, même si les fiches n\'ont pas bougé', function () {
    [$e, $site] = pprEspace();
    pprCompte($e);
    $f = pprConflit($e, $site);
    [$p] = pprFile($this);
    pprDecider($this, $p, 'garder')->assertOk();
    pprDecider($this, $p, 'remplacer')->assertStatus(409)->assertJsonPath('message', 'Cette question est déjà tranchée : rien n\'a été changé une seconde fois.');
    $this->postJson(PPR . "/propositions/{$p['id']}/decision", ['choix' => 'plus_tard'])->assertStatus(409);
    expect(DB::table('commerciaux_collectes')->where('id', $f)->value('nom'))->toBe('Agent Fictif');
});

test('remplacer ne passe jamais par-dessus une saisie à la main, même si la question est restée ouverte', function () {
    [$e, $site] = pprEspace();
    $u = pprCompte($e);
    $f = pprConflit($e, $site);
    [$p] = pprFile($this);
    // La valeur affichée est confirmée à la main sans que la question soit fermée.
    OriginesCommerciaux::noter($e, $f, ['nom' => 'Agent Fictif'], null, $u);
    pprDecider($this, $p, 'remplacer')->assertStatus(409)->assertJsonPath('message', 'La valeur actuelle a été saisie à la main : elle ne se remplace que depuis la fiche.');
    expect(DB::table('commerciaux_collectes')->where('id', $f)->value('nom'))->toBe('Agent Fictif')
        ->and(DB::table('commerciaux_collectes_propositions')->value('statut'))->toBe('en_attente');
});

test('le SERVEUR refuse (403) de trancher un numéro à un compte qui peut décider mais ne voit pas les numéros', function () {
    [$e, $site] = pprEspace();
    $f = pprConflit($e, $site, ['telephone' => '0612345678'], ['telephone' => '0687654321']);
    $u = User::findOrFail(pprCompte($e, 'viewer'));
    $u->givePermissionTo('companies.update');
    Sanctum::actingAs($u->fresh());
    [$p] = pprFile($this);
    foreach (['remplacer', 'garder'] as $choix) {
        pprDecider($this, $p, $choix)->assertStatus(403)->assertJsonPath('message', 'Votre compte ne voit pas les numéros en entier : demandez à une personne qui y a accès.');
    }
    expect(DB::table('commerciaux_collectes')->where('id', $f)->value('telephone'))->toBe('+33612345678');
});

test('après un rattachement, les autres doublons possibles et TOUTES les pages du doublon passent à la fiche gardée', function () {
    [$e, $site] = pprEspace();
    pprCompte($e);
    [$a, $b] = pprHomonymes($e, $site);
    // B a aussi été vue sur une autre page, et partage un numéro avec C.
    pprRecevoir(
        $e,
        $site,
        ['url' => 'https://exemple.test/b2', 'telephone' => '0687654321'],
        ['url' => 'https://exemple.test/c', 'telephone' => '0611111111'],
        ['url' => 'https://exemple.test/b', 'telephone' => '0611111111'],
    );
    $c = (string) DB::table('commerciaux_collectes')->where('url', 'https://exemple.test/c')->value('id');

    $this->postJson(PPR . "/{$b}/rattacher", ['vers' => $a])->assertOk();
    $restantes = collect(pprFile($this))->where('type', 'fusion')->values();
    expect($restantes)->toHaveCount(1)->and(array_column($restantes[0]['fiches'], 'id'))->toEqualCanonicalizing([$a, $c])
        ->and(DB::table('commerciaux_collectes_sources')->where('commercial_id', $a)->orderBy('url')->pluck('url')->all())
        ->toBe(['https://exemple.test/a', 'https://exemple.test/b', 'https://exemple.test/b2']);
});
