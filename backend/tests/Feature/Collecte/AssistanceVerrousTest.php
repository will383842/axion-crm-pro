<?php

use App\Jobs\EssaiRecetteJob;
use App\Models\User;
use App\Models\Workspace;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
 * M1 essai lancé après commit ; M2 job qui échoue clos le passage ; M3 verrou par site et compteur du jour ;
 * M4 verrou de création >= 180 s. Réseau et Claude simulés, site inventé exemple.test.
 */
uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    Carbon::setTestNow('2026-12-16 10:00:00');
    Sleep::fake(); // attente entre deux requêtes notée au lieu d'être dormie ; vraie attente : TransportRythmeTest
    Http::preventStrayRequests();
});
afterEach(fn () => Carbon::setTestNow());

/** @return array{0: string, 1: User, 2: string} */
function avEspaceEtSite(string $role, array $site = []): array
{
    $e = (string) Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'av-' . Str::random(8), 'name' => 'Av'])->id;
    $u = User::create([
        'id' => (string) Str::uuid(), 'email' => 'u-' . Str::random(8) . '@exemple.test', 'name' => 'Compte test',
        'password_hash' => password_hash('MotDePasseDeTest2026!', PASSWORD_BCRYPT, ['cost' => 4]),
        'current_workspace_id' => $e, 'first_login_completed_at' => now(),
    ]);
    DB::table('user_workspaces')->insert(['user_id' => $u->id, 'workspace_id' => $e, 'role_slug' => $role]);
    setPermissionsTeamId($e);
    $u->assignRole($role);
    $s = (string) Str::uuid();
    DB::table('collecte_sites')->insert($site + ['id' => $s, 'workspace_id' => $e, 'domaine' => 'exemple.test', 'statut' => 'brouillon', 'delai_ms' => 1000]);

    return [$e, $u, $s];
}

function avClaude(): void
{
    config(['collecte.recettes_claude_enabled' => true, 'crm.enrichissement.payant_actif' => true, 'services.anthropic.modele' => 'claude-haiku-5-5', 'services.anthropic.version_api' => '2023-06-01',
        'services.anthropic.cles' => ['compte_a' => 'sk-test-AAAA-secret'], 'services.anthropic.cles_enrichissement' => ['compte_a'], 'services.anthropic.plafond_recettes_mois_usd' => null]);
}

test('M1 un essai demandé lance EssaiRecetteJob avec son passage, après le commit', function () {
    Queue::fake();
    [$e, $op, $s] = avEspaceEtSite('operator');

    $id = $this->actingAs($op)->postJson("/api/v1/collecte/sites/{$s}/passages", ['mode' => 'essai'])->assertStatus(202)->json('data.id');

    Queue::assertPushed(EssaiRecetteJob::class, fn ($j) => $j->siteId === $s && $j->passageId === $id && $j->espaceCible === $e && $j->afterCommit === true);
    Queue::assertPushedTimes(EssaiRecetteJob::class, 1);
});

test('M1 site archivé ou passage réel refusé : aucun essai lancé', function () {
    Queue::fake();
    [, $op, $s] = avEspaceEtSite('operator', ['statut' => 'archive']);

    $this->actingAs($op)->postJson("/api/v1/collecte/sites/{$s}/passages", ['mode' => 'essai'])->assertStatus(409);
    // Le passage réel est réservé au propriétaire : l'opérateur reçoit 403, jamais de lancement.
    $this->actingAs($op)->postJson("/api/v1/collecte/sites/{$s}/passages", ['mode' => 'reel'])->assertStatus(403);
    // Le propriétaire, lui, est refusé en 409 (site archivé).
    [, $proprio, $s2] = avEspaceEtSite('owner', ['statut' => 'archive']);
    $this->actingAs($proprio)->postJson("/api/v1/collecte/sites/{$s2}/passages", ['mode' => 'reel'])->assertStatus(409);
    Queue::assertNothingPushed();
});

test('M2 un essai qui plante clôt son passage en échec, sans donnée dans le motif', function () {
    [$e, , $s] = avEspaceEtSite('operator');
    $r = (string) json_encode(['format' => 'recette.v2', 'site' => 'exemple.test', 'moteur' => 'http',
        'decouverte' => ['mode' => 'sitemap', 'depart' => 'https://exemple.test/sitemap.xml'],
        'fiche' => ['champs' => ['nom' => [['css' => 'h1']], 'telephone' => [['attr' => 'a[href^="tel:"]@href']]]],
        'controle' => ['champs_attendus' => ['nom', 'telephone'], 'seuil_casse_pct' => 50]]);
    DB::table('collecte_recettes')->insert(['id' => (string) Str::uuid(), 'workspace_id' => $e, 'site_id' => $s, 'version' => 1, 'format' => 'recette.v2',
        'definition' => $r, 'empreinte' => hash('sha256', $r), 'moteur' => 'http', 'etat' => 'brouillon', 'origine' => 'ecran', 'auteur' => 'test']);
    $passage = (string) Str::uuid();
    DB::table('collecte_passages')->insert(['id' => $passage, 'workspace_id' => $e, 'systeme' => 'sites', 'site_id' => $s, 'mode' => 'essai', 'declencheur' => 'ecran', 'debut_le' => now('UTC')->subHour()]);
    Http::fake(['*' => Http::response('', 404)]);
    // Panne inattendue à l'écriture du bilan normal (la base refuse) : seule la clôture « erreur_essai » passe.
    DB::unprepared("CREATE FUNCTION av_refuse_bilan() RETURNS trigger AS \$f\$ BEGIN
        IF NEW.motif_arret IS DISTINCT FROM 'erreur_essai' AND NEW.issue <> 'en_cours' THEN RAISE EXCEPTION 'panne confidentielle 04 00 00 00 01'; END IF; RETURN NEW; END \$f\$ LANGUAGE plpgsql");
    DB::unprepared('CREATE TRIGGER av_refuse_bilan BEFORE UPDATE ON collecte_passages FOR EACH ROW EXECUTE FUNCTION av_refuse_bilan()');

    (new EssaiRecetteJob($s, 1, $passage))->pourEspace($e)->handle();

    $l = DB::table('collecte_passages')->where('id', $passage)->first();
    expect($l->issue)->toBe('echec')->and($l->fin_le)->not->toBeNull()->and((string) $l->motif_arret)->not->toContain('confidentielle')->not->toContain('04 00');
});

test('M2 failed() clôt le passage resté ouvert (mort du worker, délai dépassé)', function () {
    [$e, , $s] = avEspaceEtSite('operator');
    $passage = (string) Str::uuid();
    DB::table('collecte_passages')->insert(['id' => $passage, 'workspace_id' => $e, 'systeme' => 'sites', 'site_id' => $s, 'mode' => 'essai', 'declencheur' => 'ecran', 'debut_le' => now('UTC')->subHour()]);

    (new EssaiRecetteJob($s, null, $passage))->pourEspace($e)->failed(new RuntimeException('délai dépassé'));

    $l = DB::table('collecte_passages')->where('id', $passage)->first();
    expect($l->issue)->toBe('echec')->and($l->fin_le)->not->toBeNull();
    // Un passage déjà clos n'est jamais rouvert ni réécrit.
    DB::table('collecte_passages')->where('id', $passage)->update(['issue' => 'reussi']);
    (new EssaiRecetteJob($s, null, $passage))->pourEspace($e)->failed(new RuntimeException('encore'));
    expect(DB::table('collecte_passages')->where('id', $passage)->value('issue'))->toBe('reussi');
});

test('M3 analyse : le compte du jour est passé à Rythme (plafond_jour respecté, aucune requête)', function () {
    [$e, $op, $s] = avEspaceEtSite('operator', ['plafond_jour' => 2]);
    DB::table('collecte_passages')->insert(['id' => (string) Str::uuid(), 'workspace_id' => $e, 'systeme' => 'sites', 'site_id' => $s, 'mode' => 'essai',
        'declencheur' => 'ecran', 'debut_le' => now('UTC'), 'compteurs' => json_encode(['requetes' => 2])]);
    Http::fake();

    $this->actingAs($op)->postJson("/api/v1/collecte/sites/{$s}/analyse")->assertOk()->assertJsonPath('data.arret', 'plafond_jour');

    Http::assertNothingSent();
});

test('M3 les lectures d\'une analyse comptent pour le plafond du jour suivant', function () {
    [, $op, $s] = avEspaceEtSite('operator', ['plafond_jour' => 3]);
    Http::fake(['*' => Http::response('', 404)]);

    $this->actingAs($op)->postJson("/api/v1/collecte/sites/{$s}/analyse")->assertOk();
    $apres = count(Http::recorded());
    expect($apres)->toBeGreaterThan(0)->and($apres)->toBeLessThanOrEqual(3);
    $this->actingAs($op)->postJson("/api/v1/collecte/sites/{$s}/analyse")->assertOk()->assertJsonPath('data.arret', 'plafond_jour');
    expect(count(Http::recorded()))->toBe($apres);
});

test('M3 verrou par site : analyse et création assistée refusées (409) pendant qu\'une lecture est en cours', function () {
    avClaude();
    Queue::fake();
    [, $o, $s] = avEspaceEtSite('owner');
    Http::fake();
    $verrou = Cache::lock('collecte:site-lecture:' . $s, 300);
    expect($verrou->get())->toBeTrue();

    $this->actingAs($o)->postJson("/api/v1/collecte/sites/{$s}/analyse")->assertStatus(409);
    $this->actingAs($o)->postJson("/api/v1/collecte/sites/{$s}/recette-assistee", ['url' => 'https://exemple.test/agence/1'])->assertStatus(409);
    Http::assertNothingSent();

    $verrou->release();
    Http::fake(['*' => Http::response('', 404)]);
    $this->actingAs($o)->postJson("/api/v1/collecte/sites/{$s}/analyse")->assertOk();
});

test('M4 le verrou de création assistée tient au moins 180 s', function () {
    avClaude();
    Queue::fake();
    [$e, $o, $s] = avEspaceEtSite('owner');
    $pris = null;
    Http::fake([
        'https://exemple.test/robots.txt' => Http::response('', 404),
        'https://exemple.test/agence/1' => Http::response('<html><body><h1 class="nom">Cabinet</h1></body></html>', 200, ['Content-Type' => 'text/html']),
        'https://api.anthropic.com/v1/messages' => function () use ($e, &$pris) {
            Carbon::setTestNow(now()->addSeconds(170)); // appel Claude lent : le verrou doit encore tenir
            $pris = Cache::lock("collecte:creation-assistee:{$e}", 1)->get();

            return Http::response(['content' => [['type' => 'text', 'text' => 'bonjour']], 'usage' => ['input_tokens' => 10, 'output_tokens' => 5]], 200);
        },
    ]);

    $this->actingAs($o)->postJson("/api/v1/collecte/sites/{$s}/recette-assistee", ['url' => 'https://exemple.test/agence/1']);

    expect($pris)->toBeFalse();
});
