<?php

namespace Tests\Feature\Envoi\Routes;

use App\Envoi\Dkim\ClesDkim;
use App\Envoi\Dkim\CodeProprietaire;
use App\Envoi\Dkim\CodeProprietaireAbsent;
use App\Envoi\FeuVert\ListeFeuVert;
use App\Envoi\Serveur\SignatureEnvoi;
use App\Envoi\Smtp\ResolveurHote;
use App\Models\User;
use App\Support\WorkspaceContext;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\ContratOpenApiEnvoi;

/*
 * EM-14 — clés DKIM créées sur le serveur d'envoi, à la demande de la console. Faux serveur (`Http::fake`), clés jetables tirées ici,
 * domaine fictif. Aucun envoi, aucun réseau.
 */
uses(BaseRoutesEnvoi::class)->group('envoi');

const DK_DOMAINE = 'envoi-dkim-fictif.fr';

/** Code à usage unique de TEST : bon code = 123456, lié au geste, consommé au premier usage. */
final class CodeDeTest implements CodeProprietaire
{
    /** @var list<string> */
    public array $envois = [];

    /** @var list<string> */
    public array $verifies = [];

    public function disponible(): bool
    {
        return true;
    }

    public function envoyer(string $workspaceId, string $userId, string $geste): bool
    {
        $this->envois[] = $geste;

        return true;
    }

    public function verifier(string $workspaceId, string $userId, string $geste, string $code): bool
    {
        $this->verifies[] = $geste;

        return $code === '123456' && array_count_values($this->verifies)[$geste] <= array_count_values($this->envois)[$geste];
    }
}

/** @return array{privee: string, publique: string} */
function dkPaire(): array
{
    $k = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
    openssl_pkey_export($k, $pem);

    return ['privee' => $pem, 'publique' => preg_replace('/-----[^-]+-----|\s/', '', openssl_pkey_get_details($k)['key'])];
}

beforeEach(function () {
    $this->ws = $this->espace(true);
    $this->owner = $this->compte($this->ws, 'owner');
    $this->domaine = WorkspaceContext::run($this->ws->id, fn () => (int) DB::table('envoi_domaines')->insertGetId(['workspace_id' => $this->ws->id, 'nom' => DK_DOMAINE, 'achete_le' => '2026-10-01', 'flux' => 'prospection']));
    $this->url = "/api/v1/envoi/domaines/{$this->domaine}/dkim";
    $this->pki = [];
    Http::preventStrayRequests();
});

afterEach(function () {
    array_map(unlink(...), $this->pki);
});

/** Serveur configuré, interrupteurs allumés, code de test : tout ce qui manque à la livraison. */
function dkAllumer(object $t): CodeDeTest
{
    foreach (['ca_path', 'client_cert_path', 'client_key_path'] as $n) {
        $t->pki[$n] = (string) tempnam(sys_get_temp_dir(), 'dk');
        file_put_contents($t->pki[$n], "-----BEGIN FAKE-----\n");
        config(["envoi.serveur.{$n}" => $t->pki[$n]]);
    }
    config([
        'envoi.reel_actif' => true, 'envoi.k1_actif' => true, 'envoi.serveur.tolere_transaction_englobante' => true,
        'envoi.serveur.urls' => ['srv1' => 'https://envoi.exemple.test'], 'envoi.serveur.secrets' => ['srv1' => 'secret-de-test'],
    ]);
    app()->instance(ResolveurHote::class, new class implements ResolveurHote
    {
        public function resoudre(string $hote): array
        {
            return ['93.184.216.34'];
        }
    });
    WorkspaceContext::run($t->ws->id, fn () => DB::table('envoi_serveurs')->insert(['workspace_id' => $t->ws->id, 'source' => 'srv1', 'url_base' => 'https://zz.invalid']));
    app()->instance(CodeProprietaire::class, $code = new CodeDeTest);

    return $code;
}

/** Réponse SIGNÉE de la passerelle ; `$donnees` reçoit le corps de la commande. */
function dkServeur(\Closure $donnees): \Closure
{
    return function (Request $r) use ($donnees) {
        [$statut, $d] = $donnees(json_decode($r->body(), true));
        $ws = $r->header('X-Envoi-Workspace')[0];
        $corps = json_encode(['workspace_id' => $ws] + $d, JSON_THROW_ON_ERROR);

        return Http::response($corps, $statut, ['X-Envoi-Signature' => SignatureEnvoi::entete('1', SignatureEnvoi::signer('secret-de-test', SignatureEnvoi::chargeReponse($r->header('X-Envoi-Nonce')[0], $ws, $statut, $corps)))]);
    };
}

function dkOk(string $publique): \Closure
{
    return dkServeur(fn (array $c) => [200, ['commande_id' => $c['commande_id'], 'statut' => 'ok', 'resultat' => ['selecteur' => $c['selecteur'], 'publique' => $publique]]]);
}

function dkCreer(object $t, string $role = 'principal', string $code = '123456', ?User $u = null)
{
    $t->actingAs($u ?? $t->owner)->postJson($t->url . '/code', ['role' => $role]);

    return $t->actingAs($u ?? $t->owner)->postJson($t->url, ['role' => $role], ['X-Code-Confirmation' => $code]);
}

test('livré éteint : la console dit que ce n’est pas disponible, aucun appel, aucune ligne', function () {
    $r = $this->actingAs($this->owner)->getJson($this->url)->assertOk();
    expect($r->json('disponible'))->toBeFalse()->and($r->json('raison'))->toBe('serveur_non_configure')
        ->and($r->json('message'))->toContain('pas disponible')->and($r->json('cles'))->toBe([]);
    $this->actingAs($this->owner)->postJson($this->url . '/code', ['role' => 'principal'])->assertStatus(409)->assertJson(['error' => 'dkim_non_disponible']);
    $this->actingAs($this->owner)->postJson($this->url, ['role' => 'principal'], ['X-Code-Confirmation' => '123456'])->assertStatus(409)->assertJson(['error' => 'dkim_non_disponible']);
    Http::assertNothingSent();
    expect(DB::table('envoi_dkim_publiques')->count())->toBe(0);
});

test('serveur configuré mais code à usage unique non livré : l’interface liée REFUSE toujours', function () {
    dkAllumer($this);
    app()->forgetInstance(CodeProprietaire::class);
    $livre = app(CodeProprietaire::class);
    expect($livre)->toBeInstanceOf(CodeProprietaireAbsent::class)->and($livre->disponible())->toBeFalse()
        ->and($livre->envoyer($this->ws->id, $this->owner->id, 'g'))->toBeFalse()->and($livre->verifier($this->ws->id, $this->owner->id, 'g', '123456'))->toBeFalse();
    expect($this->actingAs($this->owner)->getJson($this->url)->json('raison'))->toBe('code_non_disponible');
    dkCreer($this)->assertStatus(409)->assertJson(['error' => 'dkim_non_disponible']);
    Http::assertNothingSent();
});

test('chaque réglage manquant rend la fonction indisponible', function (string $cle, mixed $valeur, string $raison) {
    dkAllumer($this);
    config([$cle => $valeur]);
    expect($this->actingAs($this->owner)->getJson($this->url)->json())->toMatchArray(['disponible' => false, 'raison' => $raison]);
    dkCreer($this)->assertStatus(409);
    Http::assertNothingSent();
})->with([
    ['envoi.reel_actif', false, 'envoi_eteint'], ['envoi.k1_actif', false, 'envoi_eteint'],
    ['envoi.serveur.urls', [], 'serveur_non_configure'], ['envoi.serveur.secrets', [], 'serveur_non_configure'],
]);

test('création : commande signée, clé publique gardée, enregistrement DNS à copier', function () {
    dkAllumer($this);
    $publique = dkPaire()['publique'];
    Http::fake(['*' => dkOk($publique)]);
    $r = dkCreer($this)->assertCreated();
    Http::assertSentCount(1);
    Http::assertSent(function (Request $q) {
        $c = json_decode($q->body(), true);

        return $q->url() === 'https://envoi.exemple.test/v1/commandes/dkim_generer' && $q->method() === 'POST'
            && $c === ['commande_id' => $c['commande_id'], 'commande' => 'dkim_generer', 'domaine' => DK_DOMAINE, 'selecteur' => 'axion', 'role' => 'principal']
            && $q->header('X-Envoi-Signature')[0] === SignatureEnvoi::entete('1', SignatureEnvoi::signer('secret-de-test', SignatureEnvoi::chargeRequete('POST', '/v1/commandes/dkim_generer', $q->header('X-Envoi-Timestamp')[0], $q->header('X-Envoi-Nonce')[0], $this->ws->id, $q->body())));
    });
    $cle = $r->json('cles.0');
    expect($cle)->toMatchArray(['role' => 'principal', 'selecteur' => 'axion', 'etat' => 'creee'])
        ->and($cle['enregistrement'])->toMatchArray(['type' => 'TXT', 'nom' => 'axion._domainkey.' . DK_DOMAINE, 'valeur' => 'v=DKIM1; k=rsa; p=' . $publique])
        ->and(implode('', $cle['enregistrement']['chaines']))->toBe($cle['enregistrement']['valeur'])
        ->and(max(array_map(strlen(...), $cle['enregistrement']['chaines'])))->toBeLessThanOrEqual(255);
    // Secours : l'autre sélecteur, puis plus aucune place.
    Http::fake(['*' => dkOk(dkPaire()['publique'])]);
    expect(dkCreer($this, 'secours')->assertCreated()->json('cles.1.selecteur'))->toBe('axion-2');
    dkCreer($this)->assertStatus(409)->assertJson(['error' => 'cle_deja_presente']);
    dkCreer($this, 'secours')->assertStatus(409);
    expect(ContratOpenApiEnvoi::ecartsReponse('infrastructure.yaml', '/envoi/domaines/{id}/dkim', 'get', 200, $this->actingAs($this->owner)->getJson($this->url)->json()))->toBe([]);
});

test('lecture : aucun appel réseau, même avec un serveur configuré', function () {
    dkAllumer($this);
    Http::fake();
    $this->actingAs($this->owner)->getJson($this->url)->assertOk()->assertJson(['disponible' => true, 'raison' => null]);
    Http::assertNothingSent();
    expect($this->resolutions)->toBe(0);
});

test('le sélecteur suit la configuration des contrôles DNS', function () {
    dkAllumer($this);
    config(['envoi.dns.domaines' => [DK_DOMAINE => ['selecteur' => 'k5a']]]);
    Http::fake(['*' => dkOk(dkPaire()['publique'])]);
    expect(dkCreer($this)->assertCreated()->json('cles.0.selecteur'))->toBe('k5a');
    config(['envoi.dns.domaines' => [DK_DOMAINE => ['selecteur' => '../x']]]);
    dkCreer($this, 'secours')->assertCreated(); // le secours suit le principal déjà créé
    expect(DB::table('envoi_dkim_publiques')->pluck('selecteur')->all())->toBe(['k5a', 'k5a-2']);
});

test('sélecteur configuré hors forme : refusé avant tout appel', function () {
    dkAllumer($this);
    config(['envoi.dns.domaines' => [DK_DOMAINE => ['selecteur' => '../x']]]);
    dkCreer($this)->assertStatus(409)->assertJson(['error' => 'selecteur_invalide']);
    Http::assertNothingSent();
});

test('droits : propriétaire seul, jamais un jeton d’API, produit et espace cloisonnés', function () {
    $code = dkAllumer($this);
    foreach (['admin', 'operator', 'viewer'] as $role) {
        $u = $this->compte($this->ws, $role);
        $this->actingAs($u)->postJson($this->url, ['role' => 'principal'], ['X-Code-Confirmation' => '123456'])->assertForbidden();
        $this->actingAs($u)->postJson($this->url . '/code', ['role' => 'principal'])->assertForbidden();
    }
    $this->actingAs($this->compte($this->ws, 'admin'))->getJson($this->url)->assertOk(); // lire, sans pouvoir créer
    $autre = $this->compte($this->espace(true), 'owner');
    $this->actingAs($autre)->getJson($this->url)->assertNotFound();
    $this->actingAs($autre)->postJson($this->url, ['role' => 'principal'], ['X-Code-Confirmation' => '123456'])->assertNotFound();
    $this->actingAs($autre)->postJson($this->url . '/code', ['role' => 'principal'])->assertNotFound();
    $this->app['auth']->forgetGuards();
    $jeton = ['Authorization' => 'Bearer ' . $this->owner->createToken('test')->plainTextToken, 'X-Code-Confirmation' => '123456'];
    $this->postJson($this->url, ['role' => 'principal'], $jeton)->assertForbidden()->assertJson(['error' => 'jeton_refuse']);
    $this->postJson($this->url . '/code', ['role' => 'principal'], $jeton)->assertForbidden()->assertJson(['error' => 'jeton_refuse']);
    Http::assertNothingSent();
    expect($code->envois)->toBe([]);
});

test('code : exigé, lié au domaine et à la clé, refusé s’il est faux ; rien ne part sans lui', function () {
    $code = dkAllumer($this);
    dkCreer($this, code: '000000')->assertForbidden()->assertJson(['error' => 'code_refuse']);
    $this->actingAs($this->owner)->postJson($this->url, ['role' => 'principal'])->assertForbidden()->assertJson(['error' => 'code_requis']);
    $this->actingAs($this->owner)->postJson($this->url, ['role' => 'tertiaire'], ['X-Code-Confirmation' => '123456'])->assertStatus(422);
    Http::assertNothingSent();
    expect($code->envois)->toBe(["dkim|{$this->domaine}|principal"])->and($code->verifies)->toBe(["dkim|{$this->domaine}|principal"])
        ->and(DB::table('envoi_dkim_publiques')->count())->toBe(0);
});

test('limite de fréquence : la onzième demande en dix minutes est refusée, pour ce compte seulement', function () {
    for ($i = 0; $i < 10; $i++) {
        $this->actingAs($this->owner)->postJson($this->url, ['role' => 'principal'])->assertStatus(409);
    }
    $this->actingAs($this->owner)->postJson($this->url . '/code', ['role' => 'principal'])->assertStatus(429);
    $this->actingAs($this->compte($this->ws, 'owner'))->postJson($this->url . '/code', ['role' => 'principal'])->assertStatus(409);
    $this->actingAs($this->owner)->getJson($this->url)->assertOk();
});

test('journal des actions : code demandé, refus et création, sans le code ni la clé', function () {
    dkAllumer($this);
    $publique = dkPaire()['publique'];
    Http::fake(['*' => dkOk($publique)]);
    dkCreer($this, code: '000000');
    dkCreer($this)->assertCreated();
    $l = DB::table('business_events')->where('workspace_id', $this->ws->id)->where('action', 'like', 'envoi.dkim.%')->orderBy('id')->get();
    expect($l->pluck('action')->all())->toBe(['envoi.dkim.code_demande', 'envoi.dkim.refusee', 'envoi.dkim.code_demande', 'envoi.dkim.demandee', 'envoi.dkim.creee'])
        ->and($l->pluck('actor_user_id')->unique()->all())->toBe([$this->owner->id])
        ->and($l->toJson())->not->toContain('123456')->not->toContain('000000')->not->toContain(substr($publique, 60, 40));
});

test('refus du serveur : phrase claire, demande rejouable avec le MÊME commande_id', function (int $statut, string $erreur, int $attendu, string $code) {
    dkAllumer($this);
    $ids = [];
    Http::fake(['*' => dkServeur(function (array $c) use (&$ids, $statut, $erreur) {
        $ids[] = $c['commande_id'];

        return [$statut, ['erreur' => $erreur]];
    })]);
    $r = dkCreer($this)->assertStatus($attendu)->assertJson(['error' => $code]);
    expect($r->json('message'))->not->toContain($erreur); // aucun mot du serveur recopié
    dkCreer($this)->assertStatus($attendu);
    expect($ids)->toHaveCount(2)->and($ids[0])->toBe($ids[1]);
    $lecture = $this->actingAs($this->owner)->getJson($this->url)->json();
    expect($lecture['cles'])->toHaveCount(1)->and($lecture['cles'][0])->toMatchArray(['etat' => 'sans_reponse', 'enregistrement' => null]);
})->with([
    [409, 'cle_deja_presente', 409, 'cle_deja_presente'], [409, 'role_deja_pris', 409, 'cle_deja_presente'],
    [422, 'domaine_non_autorise', 409, 'domaine_non_autorise'], [503, 'dkim_non_disponible', 409, 'dkim_non_disponible'],
    [404, 'introuvable', 409, 'dkim_non_disponible'], [503, 'indisponible', 503, 'serveur_injoignable'], [400, 'corps', 503, 'serveur_injoignable'],
]);

test('réponse perdue : la demande refaite retrouve la clé par le même commande_id', function () {
    dkAllumer($this);
    $publique = dkPaire()['publique'];
    $ids = [];
    $ok = dkOk($publique);
    Http::fake(['*' => function (Request $r) use (&$ids, $ok) {
        $ids[] = json_decode($r->body(), true)['commande_id'];

        return count($ids) === 1 ? Http::failedConnection()($r) : $ok($r);
    }]);
    dkCreer($this)->assertStatus(503)->assertJson(['error' => 'serveur_injoignable']);
    dkCreer($this)->assertCreated();
    expect($ids[0])->toBe($ids[1])->and(DB::table('envoi_dkim_publiques')->count())->toBe(1);
});

test('garde PRIVATE KEY : un serveur fautif qui renvoie la clé privée ne la fait entrer nulle part', function (\Closure $reponse) {
    dkAllumer($this);
    $p = dkPaire();
    $journaux = '';
    Event::listen(MessageLogged::class, function (MessageLogged $m) use (&$journaux) {
        $journaux .= $m->message . print_r(array_map(fn ($v) => $v instanceof \Throwable ? (string) $v : $v, $m->context), true);
    });
    Http::fake(['*' => dkServeur(fn (array $c) => $reponse($c, $p))]);
    $r = dkCreer($this);
    $lecture = $this->actingAs($this->owner)->getJson($this->url);
    $base = '';
    foreach (DB::select("SELECT table_name FROM information_schema.tables WHERE table_schema = 'public' AND table_type = 'BASE TABLE' AND (table_name LIKE 'envoi\\_%' OR table_name IN ('business_events', 'audit_logs', 'failed_jobs', 'jobs', 'cache'))") as $t) {
        $base .= DB::table($t->table_name)->get()->toJson(JSON_UNESCAPED_SLASHES);
    }
    expect($base)->toContain(DK_DOMAINE); // témoin : la base est bien lue
    $der = preg_replace('/-----[^-]+-----|\s/', '', $p['privee']);
    foreach (['base' => $base, 'journaux' => $journaux, 'réponse' => $r->getContent() . $lecture->getContent()] as $ou => $texte) {
        expect(str_contains($texte, 'PRIVATE KEY'))->toBeFalse($ou);
        foreach (str_split($der, 64) as $morceau) {
            expect(str_contains($texte, $morceau))->toBeFalse($ou);
        }
    }
})->with([
    'à la place de la publique (PEM)' => [fn (array $c, array $p) => [200, ['commande_id' => $c['commande_id'], 'statut' => 'ok', 'resultat' => ['selecteur' => $c['selecteur'], 'publique' => $p['privee']]]]],
    'à la place de la publique (DER)' => [fn (array $c, array $p) => [200, ['commande_id' => $c['commande_id'], 'statut' => 'ok', 'resultat' => ['selecteur' => $c['selecteur'], 'publique' => preg_replace('/-----[^-]+-----|\s/', '', $p['privee'])]]]],
    'à côté d’une bonne publique' => [fn (array $c, array $p) => [200, ['commande_id' => $c['commande_id'], 'statut' => 'ok', 'resultat' => ['selecteur' => $c['selecteur'], 'publique' => $p['publique'], 'privee' => $p['privee']]]]],
    'dans une erreur' => [fn (array $c, array $p) => [409, ['erreur' => $p['privee']]]],
    'dans une panne' => [fn (array $c, array $p) => [500, ['erreur' => $p['privee']]]],
]);

test('réponse qui ne correspond pas à la demande : refusée, rien n’est gardé', function (\Closure $change) {
    dkAllumer($this);
    $publique = dkPaire()['publique'];
    Http::fake(['*' => dkServeur(fn (array $c) => [200, $change(['commande_id' => $c['commande_id'], 'statut' => 'ok', 'resultat' => ['selecteur' => $c['selecteur'], 'publique' => $publique]])])]);
    dkCreer($this)->assertStatus(503);
    expect(DB::table('envoi_dkim_publiques')->whereNotNull('publique')->count())->toBe(0);
})->with([
    'autre commande' => [fn (array $d) => ['commande_id' => (string) Str::uuid()] + $d],
    'autre sélecteur' => [fn (array $d) => ['resultat' => ['selecteur' => 'autre'] + $d['resultat']] + $d],
    'statut' => [fn (array $d) => ['statut' => 'echec'] + $d],
    'clé tronquée' => [fn (array $d) => ['resultat' => ['publique' => substr($d['resultat']['publique'], 0, -8)] + $d['resultat']] + $d],
    'sans résultat' => [fn (array $d) => array_diff_key($d, ['resultat' => 1])],
]);

test('une nouvelle clé retire le feu vert et exige un NOUVEL essai à blanc', function () {
    dkAllumer($this);
    Http::fake(['*' => dkOk(dkPaire()['publique'])]);
    $ws = $this->ws->id;
    $essai = fn (string $debut) => DB::table('envoi_essais_blanc')->insert(['workspace_id' => $ws, 'auteur' => 'essai', 'debut' => $debut, 'fin' => $debut, 'reussi' => true, 'etapes' => '{}']);
    $point = fn (): bool => collect(app(ListeFeuVert::class)->points($ws))->firstWhere('code', 'auto.essai_a_blanc_recent')->fait;
    $essai(now()->subMinutes(5)->format('c'));
    DB::table('envoi_feu_vert_decisions')->insert(['workspace_id' => $ws, 'decision' => 'accorde', 'auteur' => 'essai', 'motif' => 'accord fictif de test', 'empreinte_liste' => str_repeat('a', 64), 'points' => '{}']);
    expect($point())->toBeTrue()->and(app(ListeFeuVert::class)->derniereDecision($ws)['decision'])->toBe('accorde');

    dkCreer($this)->assertCreated();
    $d = app(ListeFeuVert::class)->derniereDecision($ws);
    expect($d['decision'])->toBe('retire')->and($d['motif'])->toContain('DKIM')->and($point())->toBeFalse();

    $this->travel(2)->minutes();
    $essai(now()->format('c'));
    expect($point())->toBeTrue();
    // Une clé de plus alors que le feu vert est déjà retiré : pas de seconde décision, mais l'essai redevient nécessaire.
    $this->travel(2)->minutes();
    dkCreer($this, 'secours')->assertCreated();
    expect(DB::table('envoi_feu_vert_decisions')->count())->toBe(2)->and($point())->toBeFalse();
});

test('une demande refusée par le serveur ne retire pas le feu vert', function () {
    dkAllumer($this);
    Http::fake(['*' => dkServeur(fn () => [422, ['erreur' => 'domaine_non_autorise']])]);
    DB::table('envoi_feu_vert_decisions')->insert(['workspace_id' => $this->ws->id, 'decision' => 'accorde', 'auteur' => 'essai', 'motif' => 'accord fictif de test', 'empreinte_liste' => str_repeat('a', 64), 'points' => '{}']);
    dkCreer($this)->assertStatus(409);
    expect(DB::table('envoi_feu_vert_decisions')->count())->toBe(1);
});

test('la clé d’un autre espace n’exige pas d’essai ici et n’est pas lue ici', function () {
    dkAllumer($this);
    Http::fake(['*' => dkOk(dkPaire()['publique'])]);
    dkCreer($this)->assertCreated();
    $autre = $this->espace(true);
    WorkspaceContext::run($autre->id, fn () => DB::table('envoi_domaines')->insert(['workspace_id' => $autre->id, 'nom' => DK_DOMAINE, 'achete_le' => '2026-10-01', 'flux' => 'prospection']));
    $id = (int) DB::table('envoi_domaines')->where('workspace_id', $autre->id)->value('id');
    expect(app(ClesDkim::class)->etat($autre->id, $id)['cles'])->toBe([]);
});
