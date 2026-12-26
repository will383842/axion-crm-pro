<?php

namespace Tests\Feature\Envoi\Routes;

use App\Envoi\Dkim\ClesDkim;
use App\Envoi\Dkim\CodeProprietaire;
use App\Envoi\Dkim\CodeProprietaireAbsent;
use App\Envoi\Dkim\RefusDkim;
use App\Envoi\FeuVert\ListeFeuVert;
use App\Envoi\FeuVert\PointFeuVert;
use App\Envoi\Serveur\Acces\ChangementAccesServeur;
use App\Envoi\Serveur\ClientServeurEnvoiHmac;
use App\Envoi\Serveur\SignatureEnvoi;
use App\Envoi\Smtp\ResolveurHote;
use App\Models\User;
use App\Socle\Alertes\CourrielTransactionnel;
use App\Support\WorkspaceContext;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\Support\AccordFeuVert;
use Tests\Support\BancMicroCrm;
use Tests\Support\ContratOpenApiEnvoi;
use Tests\Support\EspaceValide;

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

    public function envoyer(string $workspaceId, string $userId, string $geste, string $quoi): bool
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

/** Le vrai code (EM-13), lu dans le faux courriel. */
function dkVraiCode(): void
{
    app()->forgetInstance(CodeProprietaire::class);
    Mail::fake();
}

function dkCode(): string
{
    preg_match('/ : (\d{6})\n/', Mail::sent(CourrielTransactionnel::class)->last()->corps, $m);

    return $m[1];
}

/** Un code de six chiffres qui n'est pas celui-là. */
function dkFaux(string $code): string
{
    return $code === '000000' ? '000001' : '000000';
}

function dkDemander(object $t, string $role = 'principal', ?User $u = null, ?string $url = null)
{
    return $t->actingAs($u ?? $t->owner)->postJson(($url ?? $t->url) . '/code', ['role' => $role]);
}

function dkConfirmer(object $t, string $code, string $role = 'principal', ?User $u = null, ?string $url = null)
{
    return $t->actingAs($u ?? $t->owner)->postJson($url ?? $t->url, ['role' => $role], ['X-Code-Confirmation' => $code]);
}

/** Test seulement : modifie des lignes protégées par leurs déclencheurs. */
function dkVieillir(string $table, string $colonne, string $duree): void
{
    DB::statement("ALTER TABLE {$table} DISABLE TRIGGER USER");
    DB::statement("UPDATE {$table} SET {$colonne} = {$colonne} - interval '{$duree}'");
    DB::statement("ALTER TABLE {$table} ENABLE TRIGGER USER");
}

/** Les clés reçues et les demandes déjà notées vieillissent de tant de minutes. */
function dkReculer(int $minutes): void
{
    dkVieillir('envoi_dkim_publiques', 'recue_le', "{$minutes} minutes");
    dkVieillir('envoi_journal_commandes', 'cree_le', "{$minutes} minutes");
}

function dkEssai(string $ws, string $debut): void
{
    WorkspaceContext::run($ws, fn () => DB::table('envoi_essais_blanc')->insert(['workspace_id' => $ws, 'auteur' => 'essai', 'debut' => now()->modify($debut)->format('c'), 'fin' => now()->modify($debut)->format('c'), 'reussi' => true, 'etapes' => '{}']));
}

/** Mise en service déclarée sur l'écran du feu vert (ou déclaration retirée). */
function dkPosee(string $ws, string $le, bool $fait = true): void
{
    WorkspaceContext::run($ws, fn () => DB::table('envoi_feu_vert_preuves')->insert(['workspace_id' => $ws, 'code' => ListeFeuVert::POINT_DKIM_POSEE, 'preuve' => 'Clés posées, preuve fictive de test', 'auteur' => 'essai', 'fait' => $fait, 'cree_le' => now()->modify($le)->format('c')]));
}

function dkPoint(string $ws, string $code = 'auto.essai_a_blanc_recent'): PointFeuVert
{
    return collect(app(ListeFeuVert::class)->points($ws))->firstWhere('code', $code);
}

/** @return array{decision: string, motif: string}|null */
function dkDecision(string $ws): ?array
{
    return app(ListeFeuVert::class)->derniereDecision($ws);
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

test('le code ne peut pas être émis (courriel absent, inconnu ou écrit dans un journal) : l’interface liée REFUSE toujours', function (?string $transport) {
    dkAllumer($this);
    dkVraiCode();
    config(['mail.auth_mailer' => $transport]);
    $livre = app(CodeProprietaire::class);
    expect($livre)->toBeInstanceOf(CodeProprietaireAbsent::class)->and($livre->disponible())->toBeFalse()
        ->and($livre->envoyer($this->ws->id, $this->owner->id, 'g', 'q'))->toBeFalse()->and($livre->verifier($this->ws->id, $this->owner->id, 'g', '123456'))->toBeFalse();
    expect($this->actingAs($this->owner)->getJson($this->url)->json('raison'))->toBe('code_non_disponible');
    dkCreer($this)->assertStatus(409)->assertJson(['error' => 'dkim_non_disponible']);
    Http::assertNothingSent();
    Mail::assertNothingSent();
    expect(DB::table('envoi_serveurs_acces')->count())->toBe(0);
})->with([[null], ['log'], ['mailer-inconnu']]);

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
    expect(DB::table('envoi_dkim_publiques')->orderBy('id')->pluck('selecteur')->all())->toBe(['k5a', 'k5a-2']);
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
    $geste = "dkim|{$this->domaine}|" . DK_DOMAINE . '|principal|axion';
    expect($code->envois)->toBe([$geste])->and($code->verifies)->toBe([$geste])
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

test('une nouvelle clé retire le feu vert ; un essai à blanc ne compte qu’APRÈS la mise en service déclarée', function () {
    dkAllumer($this);
    Http::fake(['*' => dkOk(dkPaire()['publique'])]);
    $ws = $this->ws->id;
    dkEssai($ws, '-90 minutes');
    AccordFeuVert::poser($ws);
    expect(dkPoint($ws)->fait)->toBeTrue()->and(dkDecision($ws)['decision'])->toBe('accorde');

    dkCreer($this)->assertCreated();
    expect(dkDecision($ws)['decision'])->toBe('retire')->and(dkDecision($ws)['motif'])->toContain('DKIM')->and(dkPoint($ws)->fait)->toBeFalse();
    dkReculer(60); // la clé a une heure

    // Clé reçue, pas encore posée : un essai récent ne suffit pas, et l'écran dit quoi faire.
    dkEssai($ws, '-50 minutes');
    expect(dkPoint($ws)->fait)->toBeFalse()->and(dkPoint($ws)->detail)->toContain('mise en service');
    // Mise en service déclarée : l'essai d'avant ne compte toujours pas, seul un essai d'après.
    dkPosee($ws, '-40 minutes');
    expect(dkPoint($ws)->fait)->toBeFalse();
    dkEssai($ws, '-30 minutes');
    expect(dkPoint($ws)->fait)->toBeTrue();
    // Preuve retirée : de nouveau fermé.
    dkPosee($ws, '-25 minutes', false);
    dkEssai($ws, '-22 minutes');
    expect(dkPoint($ws)->fait)->toBeFalse();
    dkPosee($ws, '-20 minutes');
    dkEssai($ws, '-10 minutes');
    expect(dkPoint($ws)->fait)->toBeTrue();

    // Une clé de plus alors que le feu vert est déjà retiré : pas de seconde décision, mais l'ancienne déclaration ne vaut plus.
    dkCreer($this, 'secours')->assertCreated();
    expect(DB::table('envoi_feu_vert_decisions')->count())->toBe(2)->and(dkPoint($ws)->fait)->toBeFalse();
    dkReculer(5);
    dkEssai($ws, '-1 minute');
    expect(dkPoint($ws)->fait)->toBeFalse();
});

test('déclaration de mise en service : antérieure à la clé, le point est à revalider ; sans clé de la console, rien ne change', function () {
    dkAllumer($this);
    Http::fake(['*' => dkOk(dkPaire()['publique'])]);
    $ws = $this->ws->id;
    WorkspaceContext::run($ws, fn () => DB::statement("INSERT INTO envoi_attestations_serveur_reel (workspace_id, geste, auteur, motif, le) VALUES (?, 'atteste', 'test', 'Serveur fictif de test', now() - interval '3 hours')", [$ws]));
    dkPosee($ws, '-2 hours');
    expect(dkPoint($ws, ListeFeuVert::POINT_DKIM_POSEE)->fait)->toBeTrue();
    dkCreer($this)->assertCreated();
    dkReculer(60);
    $p = dkPoint($ws, ListeFeuVert::POINT_DKIM_POSEE);
    expect($p->fait)->toBeFalse()->and($p->bloquant)->toBeTrue()->and($p->detail)->toContain('à revalider');
    dkPosee($ws, '-30 minutes');
    expect(dkPoint($ws, ListeFeuVert::POINT_DKIM_POSEE)->fait)->toBeTrue();
});

test('une demande refusée par le serveur ne retire pas le feu vert', function () {
    dkAllumer($this);
    Http::fake(['*' => dkServeur(fn () => [422, ['erreur' => 'domaine_non_autorise']])]);
    dkEssai($this->ws->id, '-5 minutes');
    AccordFeuVert::poser($this->ws->id);
    dkCreer($this)->assertStatus(409);
    expect(DB::table('envoi_feu_vert_decisions')->count())->toBe(1)->and(dkPoint($this->ws->id)->fait)->toBeTrue();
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

// ───────────────────────── Le vrai code du propriétaire (EM-13) ─────────────────────────

test('code réel : le propriétaire le reçoit, le courriel dit exactement ce qu’il autorise, il crée la clé une seule fois', function () {
    dkAllumer($this);
    dkVraiCode();
    Http::fake(['*' => dkOk(dkPaire()['publique'])]);
    expect($this->actingAs($this->owner)->getJson($this->url)->json('disponible'))->toBeTrue();
    dkDemander($this)->assertStatus(202)->assertExactJson(['envoye' => true]); // ni le code ni l'identifiant de la demande
    Http::assertNothingSent();
    $m = Mail::sent(CourrielTransactionnel::class);
    expect($m)->toHaveCount(1)->and($m[0]->hasTo($this->owner->email))->toBeTrue()
        ->and($m[0]->corps)->toContain('clé DKIM principale')->toContain(DK_DOMAINE)->toContain('« axion »')->toContain('10 minutes');
    $code = dkCode();
    dkConfirmer($this, dkFaux($code))->assertForbidden()->assertJson(['error' => 'code_refuse']);
    dkConfirmer($this, '')->assertForbidden()->assertJson(['error' => 'code_requis']);
    Http::assertNothingSent();
    expect(DB::table('envoi_dkim_publiques')->count())->toBe(0);

    expect(dkConfirmer($this, $code)->assertCreated()->json('cles.0'))->toMatchArray(['selecteur' => 'axion', 'etat' => 'creee']);
    Http::assertSentCount(1);
    $l = DB::table('envoi_serveurs_acces')->get();
    expect($l)->toHaveCount(1)->and($l[0]->etat)->toBe('clos')->and($l[0]->confirme_le)->not->toBeNull()->and($l[0]->acces_chiffre)->toBeNull();
    dkConfirmer($this, $code, 'secours')->assertForbidden();
    Http::assertSentCount(1);
    $traces = DB::table('business_events')->get()->toJson() . DB::table('audit_logs')->get()->toJson() . DB::table('envoi_journal_commandes')->get()->toJson() . $l->toJson();
    expect(preg_match('/(?<![0-9a-f])' . $code . '(?![0-9a-f])/', $traces))->toBe(0);
});

test('code réel : déjà servi, il ne ressert pas, même si le serveur n’a pas répondu', function () {
    dkAllumer($this);
    dkVraiCode();
    Http::fake(['*' => Http::failedConnection()]);
    dkDemander($this)->assertStatus(202);
    $code = dkCode();
    dkConfirmer($this, $code)->assertStatus(503);
    dkConfirmer($this, $code)->assertForbidden();
    Http::assertSentCount(1);
});

test('code réel : il ne vaut que pour cet espace, ce domaine, cette clé, ce sélecteur et cette personne', function (\Closure $essayer) {
    dkAllumer($this);
    dkVraiCode();
    Http::fake(['*' => dkOk(dkPaire()['publique'])]);
    dkDemander($this)->assertStatus(202);
    \Closure::bind($essayer, $this, $this::class)($this, dkCode())->assertForbidden()->assertJson(['error' => 'code_refuse']);
    Http::assertNothingSent();
    expect(DB::table('envoi_dkim_publiques')->count())->toBe(0);
})->with([
    'autre clé' => [fn ($t, $c) => dkConfirmer($t, $c, 'secours')],
    'autre domaine' => [function ($t, $c) {
        $id = WorkspaceContext::run($t->ws->id, fn () => DB::table('envoi_domaines')->insertGetId(['workspace_id' => $t->ws->id, 'nom' => 'autre-dkim-fictif.fr', 'achete_le' => '2026-10-01', 'flux' => 'prospection']));

        return dkConfirmer($t, $c, url: "/api/v1/envoi/domaines/{$id}/dkim");
    }],
    'autre sélecteur' => [function ($t, $c) {
        config(['envoi.dns.domaines' => [DK_DOMAINE => ['selecteur' => 'k5a']]]);

        return dkConfirmer($t, $c);
    }],
    'autre propriétaire' => [fn ($t, $c) => dkConfirmer($t, $c, u: $t->compte($t->ws, 'owner'))],
    'autre espace, même domaine' => [function ($t, $c) {
        $autre = $t->espace(true);
        $id = WorkspaceContext::run($autre->id, function () use ($autre) {
            DB::table('envoi_serveurs')->insert(['workspace_id' => $autre->id, 'source' => 'srv1', 'url_base' => 'https://zz.invalid']);

            return DB::table('envoi_domaines')->insertGetId(['workspace_id' => $autre->id, 'nom' => DK_DOMAINE, 'achete_le' => '2026-10-01', 'flux' => 'prospection']);
        });

        return dkConfirmer($t, $c, u: $t->compte($autre, 'owner'), url: "/api/v1/envoi/domaines/{$id}/dkim");
    }],
    'suivi d’un texte' => [fn ($t, $c) => dkConfirmer($t, $c . '|dkim')],
]);

test('code réel : celui d’un autre geste est refusé ici, et celui-ci est refusé ailleurs', function () {
    dkAllumer($this);
    dkVraiCode();
    Http::fake();
    $ip = ['geste' => 'ip_ajoutee', 'ip' => '93.184.216.34', 'flux' => 'prospection'];
    $reglages = '/api/v1/envoi/reglages/';
    // Un code « adresse IP » en cours, seul puis à côté d'une demande de clé.
    $this->actingAs($this->owner)->postJson($reglages . 'ip-domaines/code', $ip)->assertStatus(202);
    $codeIp = dkCode();
    dkConfirmer($this, $codeIp)->assertForbidden();
    dkDemander($this)->assertStatus(202);
    $code = dkCode();
    if ($codeIp !== $code) {
        dkConfirmer($this, $codeIp)->assertForbidden();
    }
    // Le code de la clé, avec l'identifiant de SA demande, n'ouvre aucun autre réglage.
    $id = DB::table('envoi_serveurs_acces')->where('source', 'cles-dkim')->value('id');
    $this->actingAs($this->owner)->postJson($reglages . "ip-domaines/{$id}/confirmer", $ip + ['code' => $code])->assertStatus(409)->assertJsonPath('error', 'code_invalide');
    $this->actingAs($this->owner)->postJson($reglages . "serveur-acces/{$id}/confirmer", ['code' => $code])->assertStatus(409)->assertJsonPath('error', 'code_invalide');
    expect(DB::table('envoi_ips')->count())->toBe(0);
    Http::assertNothingSent();
});

test('code réel : dix minutes, cinq essais, le dernier demandé seulement', function () {
    dkAllumer($this);
    dkVraiCode();
    Http::fake(['*' => dkOk(dkPaire()['publique'])]);
    dkDemander($this)->assertStatus(202);
    $premier = dkCode();
    dkDemander($this)->assertStatus(202);
    $code = dkCode();
    if ($premier !== $code) {
        dkConfirmer($this, $premier)->assertForbidden();
    }
    expect((int) DB::selectOne("SELECT round(extract(epoch FROM expire_le - cree_le)) AS s FROM envoi_serveurs_acces WHERE etat = 'en_attente'")->s)->toBe(600);
    dkVieillir('envoi_serveurs_acces', 'expire_le', '11 minutes');
    dkConfirmer($this, $code)->assertForbidden();
    dkDemander($this)->assertStatus(202);
    $code = dkCode();
    // 10 demandes par compte en 10 minutes : la limite de fréquence n'est pas l'objet ici.
    $this->withoutMiddleware(ThrottleRequests::class);
    for ($i = 0; $i < 5; $i++) {
        dkConfirmer($this, dkFaux($code))->assertForbidden();
    }
    dkConfirmer($this, $code)->assertForbidden();
    Http::assertNothingSent();
});

test('code réel : trois codes par quart d’heure, tous réglages d’envoi confondus', function () {
    dkAllumer($this);
    dkVraiCode();
    $this->actingAs($this->owner)->postJson('/api/v1/envoi/reglages/ip-domaines/code', ['geste' => 'ip_ajoutee', 'ip' => '93.184.216.34', 'flux' => 'prospection'])->assertStatus(202);
    dkDemander($this)->assertStatus(202);
    dkDemander($this, 'secours')->assertStatus(202);
    $r = dkDemander($this)->assertStatus(429)->assertJson(['error' => 'code_trop_frequent']);
    expect($r->json('message'))->toContain('Trois codes');
    Mail::assertSentCount(3);
});

test('code réel : le courriel ne part pas, la demande est refermée et l’écran le dit', function () {
    dkAllumer($this);
    dkVraiCode();
    $this->owner->forceFill(['email' => 'adresse-invalide'])->save();
    dkDemander($this)->assertStatus(503)->assertJson(['error' => 'courriel_indisponible']);
    expect(DB::table('envoi_serveurs_acces')->pluck('etat')->all())->toBe(['clos'])
        ->and(DB::table('business_events')->where('action', 'envoi.dkim.code_demande')->count())->toBe(0);
});

test('code réel : il part à un propriétaire en fonction, jamais à un autre compte', function () {
    dkAllumer($this);
    dkVraiCode();
    $second = $this->compte($this->ws, 'owner');
    dkDemander($this, u: $second)->assertStatus(202);
    expect(Mail::sent(CourrielTransactionnel::class)->last()->hasTo($second->email))->toBeTrue();
    // Qui demande n'est pas propriétaire (droit donné à part) : jamais à lui. Aucun propriétaire en fonction : refus clair.
    $admin = $this->compte($this->ws, 'admin');
    expect(fn () => app(CodeProprietaire::class)->envoyer($this->ws->id, $admin->id, 'g', 'un essai'))->toThrow(RefusDkim::class, 'Aucun propriétaire');
    Mail::assertSentCount(1);
    DB::table('user_workspaces')->insert(['user_id' => $this->owner->id, 'workspace_id' => $this->ws->id, 'role_slug' => 'owner', 'joined_at' => now()]);
    app(CodeProprietaire::class)->envoyer($this->ws->id, $admin->id, 'g', 'un essai');
    expect(Mail::sent(CourrielTransactionnel::class)->last()->hasTo($this->owner->email))->toBeTrue();
});

test('code réel, en même temps : le même bon code ne passe qu’une fois (vrais processus, rôle applicatif, RLS armée)', function () {
    $owner = DB::connection('pgsql_owner');
    $avant = DB::getDefaultConnection();
    [$ws, $u] = [(string) Str::uuid(), (string) Str::uuid()];
    Mail::fake();
    try {
        $owner->statement("INSERT INTO workspaces (id, name, slug, settings, created_at, updated_at) VALUES (?, 'DKC', ?, '{}', now(), now())", [$ws, 'dkc-' . substr($ws, 0, 8)]);
        $owner->statement("INSERT INTO users (id, email, name, password_hash, current_workspace_id, created_at, updated_at) VALUES (?, ?, 'Compte', 'x', ?, now(), now())", [$u, 'dkc-' . substr($u, 0, 8) . '@example.test', $ws]);
        DB::setDefaultConnection('pgsql_app');
        app(ChangementAccesServeur::class)->emettre($ws, $u, 'proprio@example.test', 'cles-dkim', 'retire', ['acces_chiffre' => null, 'cle_empreinte' => null], 'geste-de-test', 'un essai', static function (): void {});
        $depart = sprintf('%.4F', microtime(true) + 3);
        $procs = $tubes = $sorties = [];
        for ($i = 0; $i < 4; $i++) {
            $procs[$i] = proc_open([PHP_BINARY, base_path('tests/Support/dkim-code-concurrent.php'), $ws, $u, 'geste-de-test', dkCode(), $depart], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tubes[$i], base_path(), ['CRM_DB_APP_ROLE_ENABLED' => 'true'] + getenv());
        }
        foreach ($procs as $i => $p) {
            $sorties[] = stream_get_contents($tubes[$i][1]) . stream_get_contents($tubes[$i][2]);
            proc_close($p);
        }
        sort($sorties);
        expect($sorties)->toBe(['accepte', 'refuse', 'refuse', 'refuse']);
    } finally {
        DB::setDefaultConnection($avant);
        DB::connection('pgsql_app')->disconnect();
        EspaceValide::retirer($ws);
        $owner->table('users')->where('id', $u)->delete();
        $owner->disconnect();
    }
});

// ───────────────────────── Réponse perdue ─────────────────────────

test('issue inconnue : le feu vert est retiré tout de suite, et un ancien essai ne suffit plus', function (\Closure $reponse) {
    dkAllumer($this);
    Http::fake(['*' => $reponse]);
    $ws = $this->ws->id;
    dkEssai($ws, '-5 minutes');
    dkPosee($ws, '-6 minutes');
    AccordFeuVert::poser($ws);
    $r = dkCreer($this)->assertStatus(503)->assertJson(['error' => 'serveur_injoignable']);
    expect($r->json('message'))->toContain('feu vert')->and(dkDecision($ws)['decision'])->toBe('retire')->and(dkDecision($ws)['motif'])->toContain('DKIM')
        ->and(dkPoint($ws)->fait)->toBeFalse()->and(DB::table('envoi_dkim_publiques')->whereNotNull('publique')->count())->toBe(0);
    // Deuxième réponse perdue : rien à retirer de plus.
    dkCreer($this)->assertStatus(503);
    expect(DB::table('envoi_feu_vert_decisions')->count())->toBe(2);
})->with([
    'coupure' => [fn () => Http::failedConnection()],
    'erreur du serveur' => [fn () => Http::response('panne', 500)],
    'réponse non signée' => [fn () => Http::response('{"statut":"ok"}', 200)],
    'mot inconnu' => [fn () => dkServeur(fn () => [503, ['erreur' => 'dkim_occupe']])],
    'clé illisible' => [fn () => dkOk('abc')],
]);

test('panne inattendue pendant l’appel : le feu vert est retiré avant que l’erreur ne remonte', function () {
    dkAllumer($this);
    AccordFeuVert::poser($this->ws->id);
    // Base en panne une fois, à la première lecture qui suit la demande notée : une erreur que le client ne reconnaît pas.
    $notee = $levee = false;
    DB::listen(function (QueryExecuted $q) use (&$notee, &$levee) {
        if ($notee && ! $levee && str_contains($q->sql, 'envoi_serveurs')) {
            $levee = true;
            throw new \RuntimeException('panne fictive');
        }
        $notee = $notee || (str_contains($q->sql, 'insert into "envoi_journal_commandes"') && in_array(ListeFeuVert::DKIM_DEMANDEE, $q->bindings, true));
    });
    dkCreer($this)->assertStatus(500);
    expect($levee)->toBeTrue()->and(dkDecision($this->ws->id)['decision'])->toBe('retire');
    Http::assertNothingSent();
});

test('dès le départ de la demande, avant toute réponse : l’envoi est déjà arrêté (arrêt brutal du CRM compris)', function () {
    dkAllumer($this);
    $ws = $this->ws->id;
    dkEssai($ws, '-5 minutes');
    AccordFeuVert::poser($ws);
    $pendant = null;
    $refus = dkServeur(fn () => [422, ['erreur' => 'domaine_non_autorise']]);
    Http::fake(['*' => function (Request $r) use ($ws, $refus, &$pendant) {
        $pendant = [dkPoint($ws)->fait, in_array('auto.essai_a_blanc_recent', app(ListeFeuVert::class)->motifsDeNePasContinuer($ws), true)];

        return $refus($r);
    }]);
    dkCreer($this)->assertStatus(409);
    // Refus certain : cette demande n'a rien créé, tout redevient comme avant.
    expect($pendant)->toBe([false, true])->and(dkPoint($ws)->fait)->toBeTrue()->and(dkDecision($ws)['decision'])->toBe('accorde');
});

test('le CRM tombe pendant la demande ou à l’enregistrement de la clé : après la mise en service, l’ancien accord ne revaut pas, il en faut un nouveau', function (string $moment, string $role) {
    dkAllumer($this);
    $ws = $this->ws->id;
    dkEssai($ws, '-5 minutes');
    AccordFeuVert::poser($ws);
    dkVieillir('envoi_feu_vert_decisions', 'cree_le', '10 minutes');
    Http::fake(['*' => $moment === 'pendant la demande' ? Http::failedConnection() : dkOk(dkPaire()['publique'])]);
    // La base ne répond plus : ni la clé reçue ni le retrait du feu vert ne s'écrivent, comme si le processus s'était arrêté là.
    $coupure = true;
    DB::listen(function (QueryExecuted $q) use (&$coupure) {
        if ($coupure && preg_match('/^(update "envoi_dkim_publiques"|insert into "envoi_feu_vert_decisions")/', $q->sql) === 1) {
            throw new \RuntimeException('arrêt fictif');
        }
    });
    dkCreer($this)->assertStatus(500);
    $coupure = false;
    expect(dkDecision($ws)['decision'])->toBe('accorde')->and(DB::table('envoi_dkim_publiques')->whereNotNull('publique')->count())->toBe(0);

    dkVieillir('envoi_feu_vert_decisions', 'cree_le', '60 minutes');
    dkReculer(60);
    dkPosee($ws, '-40 minutes');
    dkEssai($ws, '-30 minutes');
    $motifs = function () use ($ws, $role): array {
        $lire = fn (): array => app(ListeFeuVert::class)->motifsDeNePasContinuer($ws);

        return $role === 'applicatif' ? BancMicroCrm::sousRls($lire) : $lire();
    };
    expect(dkPoint($ws)->fait)->toBeTrue()->and($motifs())->toContain('feu_vert_anterieur_a_la_cle_dkim'); // tout le reste est revenu au vert
    AccordFeuVert::poser($ws);
    expect($motifs())->not->toContain('feu_vert_anterieur_a_la_cle_dkim');
})->with(['pendant la demande', 'à l’enregistrement'])->with(['propriétaire', 'applicatif']);

test('accord et clé DKIM datés du même instant : au doute, l’accord ne vaut plus ; une microseconde après la clé, il vaut', function (int $microsecondes, bool $arrete) {
    $ws = $this->ws->id;
    AccordFeuVert::poser($ws);
    WorkspaceContext::run($ws, fn () => DB::statement("INSERT INTO envoi_journal_commandes (workspace_id, commande, auteur, details, jour, cree_le)
        SELECT workspace_id, ?, 'essai', '{\"tentative\":\"x\"}', current_date, cree_le - make_interval(secs => ?::numeric / 1000000) FROM envoi_feu_vert_decisions WHERE workspace_id = ?", [ListeFeuVert::DKIM_DEMANDEE, $microsecondes, $ws]));
    expect(in_array('feu_vert_anterieur_a_la_cle_dkim', app(ListeFeuVert::class)->motifsDeNePasContinuer($ws), true))->toBe($arrete);
})->with(['même instant' => [0, true], 'accord une microseconde après' => [1, false], 'accord une microseconde avant' => [-1, true]]);

test('demande refusée par le serveur, ou clé d’un autre espace : l’accord en cours vaut toujours', function () {
    dkAllumer($this);
    Http::fake(['*' => dkServeur(fn () => [422, ['erreur' => 'domaine_non_autorise']])]);
    $ws = $this->ws->id;
    AccordFeuVert::poser($ws);
    dkVieillir('envoi_feu_vert_decisions', 'cree_le', '10 minutes');
    dkCreer($this)->assertStatus(409);
    $autre = $this->espace(true)->id;
    WorkspaceContext::run($autre, fn () => DB::table('envoi_journal_commandes')->insert(['workspace_id' => $autre, 'commande' => ListeFeuVert::DKIM_DEMANDEE, 'auteur' => 'essai', 'details' => '{"tentative":"x"}', 'jour' => now()->format('Y-m-d')]));
    expect(app(ListeFeuVert::class)->motifsDeNePasContinuer($ws))->not->toContain('feu_vert_anterieur_a_la_cle_dkim');
});

test('réponse perdue puis refus certain : la première demande a pu créer une clé, l’envoi reste fermé', function () {
    dkAllumer($this);
    $ws = $this->ws->id;
    dkEssai($ws, '-5 minutes');
    $n = 0;
    $refus = dkServeur(fn () => [422, ['erreur' => 'domaine_non_autorise']]);
    Http::fake(['*' => function (Request $r) use (&$n, $refus) {
        return ++$n === 1 ? Http::failedConnection()($r) : $refus($r);
    }]);
    dkCreer($this)->assertStatus(503);
    dkCreer($this)->assertStatus(409);
    expect(dkPoint($ws)->fait)->toBeFalse();
});

test('déclaration faite entre la demande et la réponse : elle ne vaut pas pour la clé reçue ensuite', function () {
    dkAllumer($this);
    Http::fake(['*' => dkOk(dkPaire()['publique'])]);
    $ws = $this->ws->id;
    dkCreer($this)->assertCreated();
    dkVieillir('envoi_journal_commandes', 'cree_le', '60 minutes'); // demandée il y a une heure, reçue maintenant
    dkPosee($ws, '-30 minutes');
    dkEssai($ws, '-20 minutes');
    expect(dkPoint($ws)->fait)->toBeFalse();
});

test('code réel : rien ne peut glisser du geste vers le code', function () {
    dkAllumer($this);
    dkVraiCode();
    $c = app(CodeProprietaire::class);
    expect($c->envoyer($this->ws->id, $this->owner->id, 'dkim|a|b', 'un essai'))->toBeTrue();
    expect($c->verifier($this->ws->id, $this->owner->id, 'b', dkCode() . '|dkim|a'))->toBeFalse()
        ->and($c->verifier($this->ws->id, $this->owner->id, 'dkim|a|b', dkCode()))->toBeTrue();
});

test('mot d’erreur du serveur : seul un mot simple sort du client, tout le reste devient « inconnu »', function (mixed $erreur, ?string $attendu) {
    dkAllumer($this);
    Http::fake(['*' => dkServeur(fn () => [409, ['erreur' => $erreur]])]);
    expect(app(ClientServeurEnvoiHmac::class)->genererDkim($this->ws->id, 'srv1', (string) Str::uuid(), DK_DOMAINE, 'axion', 'principal'))->toBe(['erreur' => $attendu]);
})->with([
    'mot connu' => ['cle_deja_presente', 'cle_deja_presente'], 'phrase' => ['une phrase', null], 'majuscules' => ['ERREUR', null], 'saut de ligne' => ["mot\n", null],
    'trop long' => [str_repeat('a', 41), null], 'vide' => ['', null], 'liste' => [['mot'], null], 'début de clé privée' => ['-----BEGIN ' . 'PRIVATE KEY-----', null],
]);
