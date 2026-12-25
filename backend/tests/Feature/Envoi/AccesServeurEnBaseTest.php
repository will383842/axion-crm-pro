<?php

namespace Tests\Feature\Envoi;

use App\Envoi\FeuVert\ListeFeuVert;
use App\Envoi\Infrastructure\LectureMiseEnRoute;
use App\Envoi\Serveur\Acces\AccesServeur;
use App\Envoi\Serveur\Acces\ChangementAccesServeur;
use App\Envoi\Serveur\Acces\DepotAccesServeur;
use App\Envoi\Serveur\ClientServeurEnvoiHmac;
use App\Envoi\Serveur\DepotServeurs;
use App\Envoi\Serveur\ServeurEnvoiRefuse;
use App\Envoi\Serveur\SignatureEnvoi;
use App\Envoi\Smtp\ResolveurHote;
use App\Socle\Alertes\CourrielTransactionnel;
use App\Support\WorkspaceContext;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Tests\Feature\Envoi\Routes\BaseRoutesEnvoi;
use Tests\Support\ContratOpenApiEnvoi;
use Tests\Support\EspaceValide;
use Tests\Support\PkiDeTest;

/** EM-13, D7 bis : l'accès au serveur d'envoi réglé dans le CRM. Données fictives, aucun réseau. */
uses(BaseRoutesEnvoi::class)->group('envoi');

const ASB_SECRET = 'secret-hmac-fictif-0123456789abcdef0123456789';
const ASB_ROUTE = '/api/v1/envoi/reglages/serveur-acces';

beforeEach(function () {
    Mail::fake();
    Http::preventStrayRequests();
    $this->ips = ['93.184.216.34'];
    $this->resolutionsDns = 0;
    $test = $this;
    app()->instance(ResolveurHote::class, new class($test) implements ResolveurHote
    {
        public function __construct(private object $test) {}

        public function resoudre(string $hote): array
        {
            $this->test->resolutionsDns++;

            return $this->test->ips;
        }
    });
    config(['envoi.serveur.acces_cle' => 'base64:' . base64_encode(random_bytes(32)), 'envoi.serveur.urls' => [], 'envoi.serveur.secrets' => []]);
    $this->pki = PkiDeTest::creer();
    $this->espaceA = $this->espace(true);
    $this->ws = (string) $this->espaceA->id;
    $this->proprio = $this->compte($this->espaceA, 'owner');
    WorkspaceContext::run($this->ws, fn () => DB::table('envoi_serveurs')->insert(['workspace_id' => $this->ws, 'source' => 'srv1', 'url_base' => 'https://envoi.exemple.test']));
    $this->actingAs($this->proprio, 'sanctum');
});

/** @return array<string, string> */
function asbCorps($t, array $plus = []): array
{
    return $plus + ['source' => 'srv1', 'geste' => 'pose', 'url' => 'https://envoi.exemple.test', 'secret' => ASB_SECRET, 'ac' => $t->pki['ac'], 'certificat' => $t->pki['certificat'], 'cle_privee' => $t->pki['cle_privee']];
}

function asbCode(): string
{
    preg_match('/\b(\d{6})\b/', Mail::sent(CourrielTransactionnel::class)->last()->corps, $m);

    return $m[1];
}

/** Demande puis confirme ; rend l'identifiant de la demande. */
function asbPoser($t, array $plus = []): string
{
    $id = (string) $t->postJson(ASB_ROUTE . '/code', asbCorps($t, $plus))->assertStatus(202)->json('demande_id');
    $t->postJson(ASB_ROUTE . "/{$id}/confirmer", ['code' => asbCode()])->assertOk();

    return $id;
}

/** @return list<object> */
function asbLignes(string $ws): array
{
    return WorkspaceContext::run($ws, fn () => DB::table('envoi_serveurs_acces')->where('workspace_id', $ws)->orderBy('cree_le')->get()->all());
}

function asbLire(string $ws): ?AccesServeur
{
    return app(DepotAccesServeur::class)->lire($ws, 'srv1');
}

/** Allume l'envoi pour le client signé et prépare une réponse signée avec $secret. Http est simulé : rien ne part. */
function asbClient(string $secret, ?string &$url, ?array &$options = null): ClientServeurEnvoiHmac
{
    config(['envoi.reel_actif' => true, 'envoi.k1_actif' => true, 'envoi.serveur.tolere_transaction_englobante' => true]);
    Http::fake(function (Request $r, array $o) use ($secret, &$url, &$options) {
        $url = $r->url();
        $options = $o;
        $ws = $r->header('X-Envoi-Workspace')[0];
        $corps = (string) json_encode(['workspace_id' => $ws, 'ok' => true]);
        $hex = SignatureEnvoi::signer($secret, SignatureEnvoi::chargeReponse($r->header('X-Envoi-Nonce')[0], $ws, 200, $corps));

        return Http::response($corps, 200, ['X-Envoi-Signature' => SignatureEnvoi::entete('1', $hex)]);
    });

    return app(ClientServeurEnvoiHmac::class);
}

// ───────────────────────── Droits, code, parcours ─────────────────────────

test('sans `workspaces.manage` : 403 partout, rien n’est écrit ; la lecture reste permise à l’administrateur', function () {
    $id = (string) Str::uuid();
    foreach (['admin', 'operator', 'viewer'] as $role) {
        $this->actingAs($this->compte($this->espaceA, $role), 'sanctum');
        $this->postJson(ASB_ROUTE . '/code', asbCorps($this))->assertForbidden();
        $this->postJson(ASB_ROUTE . "/{$id}/confirmer", ['code' => '123456'])->assertForbidden();
        $this->getJson(ASB_ROUTE)->assertStatus($role === 'admin' ? 200 : 403);
    }
    expect(asbLignes($this->ws))->toBe([]);
    Mail::assertNothingSent();
});

test('parcours : code envoyé, rien d’actif avant lui, puis accès actif, chiffré, conforme au contrat', function () {
    $r = $this->postJson(ASB_ROUTE . '/code', asbCorps($this))->assertStatus(202);
    expect(ContratOpenApiEnvoi::ecartsReponse('conformite.yaml', '/envoi/reglages/serveur-acces/code', 'post', 202, $r->json()))->toBe([])
        ->and(asbLire($this->ws))->toBeNull();
    Mail::assertSent(CourrielTransactionnel::class, fn ($m) => $m->hasTo($this->proprio->email) && ! str_contains($m->corps, ASB_SECRET));
    $c = $this->postJson(ASB_ROUTE . '/' . $r->json('demande_id') . '/confirmer', ['code' => asbCode()])->assertOk();
    expect(ContratOpenApiEnvoi::ecartsReponse('conformite.yaml', '/envoi/reglages/serveur-acces/{id}/confirmer', 'post', 200, $c->json()))->toBe([])
        ->and($c->json('serveurs.0.acces'))->toBe('enregistre');
    $a = asbLire($this->ws);
    expect($a->url)->toBe('https://envoi.exemple.test')->and($a->secret)->toBe(ASB_SECRET)->and($a->ac)->toBe($this->pki['ac'])->and($a->clePrivee)->toBe($this->pki['cle_privee']);
    $brut = json_encode(asbLignes($this->ws));
    foreach (['exemple.test', ASB_SECRET, 'BEGIN', base64_encode(ASB_SECRET)] as $interdit) {
        expect($brut)->not->toContain($interdit);
    }
});

test('le code part au propriétaire, même si un autre compte autorisé fait la demande ; sans propriétaire, refus', function () {
    $autre = $this->compte($this->espaceA, 'admin');
    $autre->givePermissionTo(Permission::findByName('workspaces.manage', 'web'));
    $this->actingAs($autre->fresh(), 'sanctum');
    $this->postJson(ASB_ROUTE . '/code', asbCorps($this))->assertStatus(409)->assertJsonPath('error', 'proprietaire_absent');
    DB::table('user_workspaces')->insert(['user_id' => $this->proprio->id, 'workspace_id' => $this->ws, 'role_slug' => 'owner', 'joined_at' => now()]);
    $this->postJson(ASB_ROUTE . '/code', asbCorps($this))->assertStatus(202);
    Mail::assertSent(CourrielTransactionnel::class, 1);
    Mail::assertSent(CourrielTransactionnel::class, fn ($m) => $m->hasTo($this->proprio->email) && ! $m->hasTo($autre->email));
});

test('code faux, expiré, déjà utilisé, d’une autre demande ou d’un autre compte : 409, l’accès en place ne bouge pas', function () {
    asbPoser($this);
    $avant = asbLire($this->ws)->url;
    $id = (string) $this->postJson(ASB_ROUTE . '/code', asbCorps($this, ['url' => 'https://autre.exemple.test']))->assertStatus(202)->json('demande_id');
    $code = asbCode();
    $essai = fn (string $id, string $code) => $this->postJson(ASB_ROUTE . "/{$id}/confirmer", ['code' => $code])->assertStatus(409)->assertJsonPath('error', 'code_invalide');
    $essai($id, $code === '000000' ? '000001' : '000000');
    $this->actingAs($this->compte($this->espaceA, 'owner'), 'sanctum');
    $essai($id, $code);
    $this->actingAs($this->proprio, 'sanctum');
    $essai((string) Str::uuid(), $code);
    WorkspaceContext::run($this->ws, fn () => DB::table('envoi_serveurs_acces')->where('id', $id)->update(['expire_le' => DB::raw("now() - interval '1 second'")]));
    $essai($id, $code);
    expect(asbLire($this->ws)->url)->toBe($avant);
    $this->postJson(ASB_ROUTE . "/{$id}/confirmer", ['code' => 'abc'])->assertStatus(422);
    // Une nouvelle demande ferme la précédente ; un code déjà utilisé ne ressert pas.
    $id2 = asbPoser($this, ['url' => 'https://autre.exemple.test']);
    $essai($id2, asbCode());
    expect(asbLire($this->ws)->url)->toBe('https://autre.exemple.test');
});

test('validité de 10 minutes, 5 essais au plus : le bon code ne passe plus ensuite', function () {
    $id = (string) $this->postJson(ASB_ROUTE . '/code', asbCorps($this))->assertStatus(202)->json('demande_id');
    $code = asbCode();
    $duree = DB::selectOne('SELECT round(extract(epoch FROM (expire_le - cree_le))) AS s FROM envoi_serveurs_acces WHERE id = ?', [$id]);
    expect((int) $duree->s)->toBe(600);
    for ($i = 0; $i < 5; $i++) {
        $this->postJson(ASB_ROUTE . "/{$id}/confirmer", ['code' => $code === '000000' ? '000001' : '000000'])->assertStatus(409);
    }
    $this->postJson(ASB_ROUTE . "/{$id}/confirmer", ['code' => $code])->assertStatus(409);
    expect(asbLire($this->ws))->toBeNull();
});

test('trois demandes au plus par quart d’heure ; courriel impossible : demande fermée, secret retiré', function () {
    config(['mail.mailers.journal-test' => ['transport' => 'log'], 'mail.auth_mailer' => 'journal-test']);
    $this->postJson(ASB_ROUTE . '/code', asbCorps($this))->assertStatus(503)->assertJsonPath('error', 'transport_courriel_non_sur');
    expect(asbLignes($this->ws))->toBe([]);
    config(['mail.auth_mailer' => 'array']);
    for ($i = 0; $i < 3; $i++) {
        $this->postJson(ASB_ROUTE . '/code', asbCorps($this))->assertStatus(202);
    }
    $this->postJson(ASB_ROUTE . '/code', asbCorps($this))->assertStatus(429);
    // Seule la dernière demande garde son contenu chiffré.
    $pleines = array_values(array_filter(asbLignes($this->ws), fn ($l) => $l->acces_chiffre !== null));
    expect($pleines)->toHaveCount(1)->and($pleines[0]->etat)->toBe('en_attente')->and(asbLignes($this->ws))->toHaveCount(3);
});

// ───────────────────────── Chiffrement ─────────────────────────

test('clé de chiffrement absente, trop courte ou égale à APP_KEY : refus en français, rien n’est écrit', function (string $cle, string $erreur) {
    config(['envoi.serveur.acces_cle' => $cle === '@app' ? config('app.key') : $cle]);
    $r = $this->postJson(ASB_ROUTE . '/code', asbCorps($this))->assertStatus(409)->assertJsonPath('error', $erreur);
    expect($r->json('message'))->toContain('ENVOI_SERVEUR_ACCES_CLE')->and(asbLignes($this->ws))->toBe([])
        ->and($this->getJson(ASB_ROUTE)->assertOk()->json('cle_posee'))->toBeFalse();
    Mail::assertNothingSent();
})->with(['absente' => ['', 'cle_absente'], 'trop courte' => ['base64:YWJj', 'cle_invalide'], 'APP_KEY' => ['@app', 'cle_invalide']]);

test('clé changée ou ligne recopiée d’un autre espace : illisible, donc refusé, jamais de repli sur l’environnement', function () {
    asbPoser($this);
    $bonne = config('envoi.serveur.acces_cle');
    config(['envoi.serveur.acces_cle' => 'base64:' . base64_encode(random_bytes(32)), 'envoi.serveur.urls' => ['srv1' => 'https://env.exemple.test'], 'envoi.serveur.secrets' => ['srv1' => 'secret-env']]);
    expect(fn () => asbLire($this->ws))->toThrow(ServeurEnvoiRefuse::class)
        ->and($this->getJson(ASB_ROUTE)->json('serveurs.0.acces'))->toBe('illisible');
    $url = null;
    $client = asbClient('secret-env', $url);
    expect(fn () => $client->lireSante($this->ws, 'srv1'))->toThrow(ServeurEnvoiRefuse::class)->and($url)->toBeNull();

    config(['envoi.serveur.acces_cle' => $bonne]);
    $b = $this->espace(true);
    $ligne = (array) asbLignes($this->ws)[0];
    WorkspaceContext::run((string) $b->id, function () use ($b, $ligne) {
        DB::table('envoi_serveurs_acces')->insert(['id' => (string) Str::uuid(), 'workspace_id' => $b->id, 'etat' => 'en_attente', 'confirme_le' => null, 'tentatives' => 0] + $ligne);
        DB::table('envoi_serveurs_acces')->where('workspace_id', $b->id)->update(['etat' => 'actif', 'confirme_le' => now()]);
    });
    expect(fn () => asbLire((string) $b->id))->toThrow(ServeurEnvoiRefuse::class);
});

// ───────────────────────── Jamais relu, jamais journalisé ─────────────────────────

test('aucune réponse, aucun journal, aucun audit ne porte l’adresse, le secret, un certificat ou le code', function () {
    $journal = '';
    Event::listen(MessageLogged::class, function (MessageLogged $e) use (&$journal) {
        $journal .= $e->message . print_r($e->context, true);
    });
    $corps = asbCorps($this);
    $rendu = '';
    $r = $this->postJson(ASB_ROUTE . '/code', $corps);
    $rendu .= $r->getContent();
    $code = asbCode();
    $rendu .= $this->postJson(ASB_ROUTE . '/' . $r->json('demande_id') . '/confirmer', ['code' => $code])->getContent();
    foreach ([['secret' => 'court-' . 'xyzzy'], ['ac' => 'xyzzy'], ['url' => 'http://xyzzy.exemple.test'], ['cle_privee' => str_repeat('xyzzy', 5000)]] as $faux) {
        $rendu .= $this->postJson(ASB_ROUTE . '/code', $faux + $corps)->assertStatus(422)->getContent();
    }
    $rendu .= $this->getJson(ASB_ROUTE)->getContent() . $this->getJson('/api/v1/envoi/mise-en-route')->getContent() . $this->getJson('/api/v1/envoi/serveurs')->getContent();
    // Panne de la base pendant l'enregistrement : le message d'origine citerait les valeurs liées.
    DB::statement('ALTER TABLE envoi_serveurs_acces ADD CONSTRAINT panne_test CHECK (source <> \'srv1\') NOT VALID');
    $rendu .= $this->postJson(ASB_ROUTE . '/code', $corps)->assertStatus(500)->getContent();
    $audit = DB::table('audit_logs')->get()->toJson() . DB::table('envoi_journal_commandes')->get()->toJson() . DB::table('envoi_feu_vert_decisions')->get()->toJson();
    expect($journal)->toContain('Panne : RuntimeException'); // témoin : l'écoute voit bien la panne
    foreach (['exemple.test', ASB_SECRET, 'BEGIN', 'xyzzy', 'SQLSTATE', 'eyJpdiI6', trim(explode("\n", $this->pki['cle_privee'])[1])] as $interdit) {
        expect($rendu)->not->toContain($interdit)->and($journal)->not->toContain($interdit)->and($audit)->not->toContain($interdit);
    }
    expect($rendu . $journal . $audit)->not->toMatch("/(?<!\d){$code}(?!\d)/")
        ->and($audit)->toContain('serveur-acces')->toContain('serveur_envoi_acces_pose');
});

test('une seule ligne d’audit par geste, sans l’empreinte du corps envoyé', function () {
    $avant = DB::table('audit_logs')->count();
    asbPoser($this);
    $lignes = DB::table('audit_logs')->orderByDesc('id')->limit(DB::table('audit_logs')->count() - $avant)->get();
    expect($lignes)->toHaveCount(2)->and($lignes->pluck('payload_hash')->unique()->all())->toBe([hash('sha256', '[]')]);
});

// ───────────────────────── Feu vert, SSRF, socle ─────────────────────────

test('tout changement retire le feu vert ; une demande sans code ou un code faux ne le retire pas', function () {
    $derniere = fn () => app(ListeFeuVert::class)->derniereDecision($this->ws)['decision'] ?? null;
    $accorder = fn () => WorkspaceContext::run($this->ws, fn () => DB::table('envoi_feu_vert_decisions')->insert([
        'workspace_id' => $this->ws, 'decision' => 'accorde', 'auteur' => 'test', 'motif' => 'Accord fictif pour le test', 'empreinte_liste' => str_repeat('a', 64), 'points' => '{}',
    ]));
    $accorder();
    $id = (string) $this->postJson(ASB_ROUTE . '/code', asbCorps($this))->json('demande_id');
    $code = asbCode();
    $this->postJson(ASB_ROUTE . "/{$id}/confirmer", ['code' => $code === '000000' ? '000001' : '000000'])->assertStatus(409);
    expect($derniere())->toBe('accorde');
    $this->postJson(ASB_ROUTE . "/{$id}/confirmer", ['code' => $code])->assertOk();
    expect($derniere())->toBe('retire');
    foreach ([['secret' => ASB_SECRET . 'bis'], ['geste' => 'retire']] as $changement) {
        $accorder();
        asbPoser($this, $changement);
        expect($derniere())->toBe('retire');
    }
});

test('adresse refusée dès la demande : port 8443, http, réseau privé ; rien n’est écrit ni envoyé', function () {
    foreach (['https://envoi.exemple.test:8443', 'http://envoi.exemple.test'] as $url) {
        $this->postJson(ASB_ROUTE . '/code', asbCorps($this, ['url' => $url]))->assertStatus(422)->assertJsonPath('error', 'adresse_refusee');
    }
    $this->ips = ['100.64.0.1'];
    $this->postJson(ASB_ROUTE . '/code', asbCorps($this))->assertStatus(422)->assertJsonPath('error', 'adresse_refusee');
    expect(asbLignes($this->ws))->toBe([]);
    Mail::assertNothingSent();
});

test('le nom est revérifié à CHAQUE connexion : un nom devenu privé est refusé, aucune requête', function () {
    asbPoser($this);
    $url = $options = null;
    $client = asbClient(ASB_SECRET, $url, $options);
    $client->lireSante($this->ws, 'srv1');
    expect($url)->toStartWith('https://envoi.exemple.test/v1/sante')->and($options['curl'][CURLOPT_RESOLVE])->toBe(['envoi.exemple.test:443:93.184.216.34'])
        ->and($options['curl'][CURLOPT_SSLKEY_BLOB])->toBe($this->pki['cle_privee'])->and($options['allow_redirects'])->toBeFalse()->and($options['proxy'])->toBe('')
        ->and($options['timeout'])->toBeLessThanOrEqual(10);
    $url = null;
    $this->ips = ['169.254.169.254'];
    expect(fn () => $client->lireSante($this->ws, 'srv1'))->toThrow(ServeurEnvoiRefuse::class)->and($url)->toBeNull();
});

test('une adresse enregistrée sans passer par la demande est recontrôlée à la connexion : port 8443 refusé', function () {
    $id = (string) Str::uuid();
    $chiffre = app(DepotAccesServeur::class)->chiffrer($this->ws, 'srv1', new AccesServeur('https://envoi.exemple.test:8443', ASB_SECRET, $this->pki['ac'], $this->pki['certificat'], $this->pki['cle_privee']));
    WorkspaceContext::run($this->ws, function () use ($id, $chiffre) {
        DB::table('envoi_serveurs_acces')->insert(['id' => $id, 'workspace_id' => $this->ws, 'source' => 'srv1', 'geste' => 'pose', 'demande_par' => $this->proprio->id, 'code_empreinte' => 'x', 'expire_le' => now()] + $chiffre);
        DB::table('envoi_serveurs_acces')->where('id', $id)->update(['etat' => 'actif', 'confirme_le' => now()]);
    });
    $url = null;
    $client = asbClient(ASB_SECRET, $url);
    expect(fn () => $client->lireSante($this->ws, 'srv1'))->toThrow(ServeurEnvoiRefuse::class)->and($url)->toBeNull();
});

test('l’accès enregistré passe devant l’environnement ; retiré, l’environnement reprend ; sans accès, rien ne change', function () {
    $ca = (string) tempnam(sys_get_temp_dir(), 'acces-env');
    config(['envoi.serveur.urls' => ['srv1' => 'https://env.exemple.test:8443'], 'envoi.serveur.secrets' => ['srv1' => 'secret-env'],
        'envoi.serveur.ca_path' => $ca, 'envoi.serveur.client_cert_path' => $ca, 'envoi.serveur.client_key_path' => $ca]);
    $url = $options = null;
    try {
        asbClient('secret-env', $url, $options)->lireSante($this->ws, 'srv1');
        expect($url)->toStartWith('https://env.exemple.test:8443/')->and($options['verify'])->toBe($ca)->and($options['proxy'] ?? null)->not->toBe('')
            ->and($this->getJson(ASB_ROUTE)->json('serveurs.0.acces'))->toBe('environnement');
        asbPoser($this);
        app()->forgetInstance(Factory::class);
        Http::clearResolvedInstances();
        asbClient(ASB_SECRET, $url, $options)->lireSante($this->ws, 'srv1');
        expect($url)->toStartWith('https://envoi.exemple.test/');
        asbPoser($this, ['geste' => 'retire']);
        app()->forgetInstance(Factory::class);
        Http::clearResolvedInstances();
        asbClient('secret-env', $url, $options)->lireSante($this->ws, 'srv1');
        expect($url)->toStartWith('https://env.exemple.test:8443/')->and(array_filter(asbLignes($this->ws), fn ($l) => $l->acces_chiffre !== null))->toBe([]);
    } finally {
        unlink($ca);
    }
});

test('retirer reste possible sans la clé de chiffrement ; sans accès enregistré ou sans serveur inscrit, refus clair', function () {
    $this->postJson(ASB_ROUTE . '/code', ['source' => 'srv1', 'geste' => 'retire'])->assertStatus(409)->assertJsonPath('error', 'aucun_acces');
    $this->postJson(ASB_ROUTE . '/code', asbCorps($this, ['source' => 'inconnu']))->assertStatus(409)->assertJsonPath('error', 'serveur_non_inscrit');
    asbPoser($this);
    config(['envoi.serveur.acces_cle' => '']);
    asbPoser($this, ['geste' => 'retire']);
    expect(asbLire($this->ws))->toBeNull();
});

test('la console ne peut toucher ni ENVOI_REEL_ACTIF, ni la clé, ni la liste des domaines DKIM, ni inscrire un serveur', function () {
    $avant = [config('envoi.reel_actif'), config('envoi.k1_actif'), config('envoi.serveur.acces_cle')];
    asbPoser($this, ['reel_actif' => true, 'ENVOI_REEL_ACTIF' => 'true', 'acces_cle' => 'base64:xxxx', 'domaines_dkim' => ['exemple.test'], 'k1_actif' => true]);
    expect([config('envoi.reel_actif'), config('envoi.k1_actif'), config('envoi.serveur.acces_cle')])->toBe($avant)->and($avant[0])->toBeFalse()
        ->and(DB::table('envoi_serveurs')->count())->toBe(1);
    $r = $this->postJson(ASB_ROUTE . '/code', asbCorps($this, ['source' => 'nouveau']))->assertStatus(409);
    expect($r->json('error'))->toBe('serveur_non_inscrit')->and(DB::table('envoi_serveurs')->count())->toBe(1);
    // Rien de tel non plus dans ce qui est enregistré : cinq valeurs, pas une de plus.
    expect(array_keys(get_object_vars(asbLire($this->ws))))->toBe(['url', 'secret', 'ac', 'certificat', 'clePrivee']);
});

// ───────────────────────── Mise en route, isolement, table ─────────────────────────

test('Mise en route : état lu en base, sans résolution ni requête ; accès illisible = à faire', function () {
    WorkspaceContext::run($this->ws, fn () => DB::table('envoi_domaines')->insert(['workspace_id' => $this->ws, 'nom' => 'prospection.example', 'achete_le' => '2026-10-01']));
    expect(Artisan::call('envoi:domaine-adaptateur', ['workspace' => $this->ws, 'domaine' => 'prospection.example', 'adaptateur' => 'kumo', '--auteur' => 'auteur-test']))->toBe(0);
    $etape = fn () => collect(app(LectureMiseEnRoute::class)->lire($this->ws, null)['etapes'])->firstWhere('code', 'serveur');
    expect($etape()['etat'])->toBe('a_faire');
    asbPoser($this);
    $this->resolutionsDns = 0;
    Http::fake();
    expect($etape()['etat'])->toBe('pret');
    $this->getJson('/api/v1/envoi/mise-en-route')->assertOk();
    config(['envoi.serveur.acces_cle' => '', 'envoi.serveur.urls' => ['srv1' => 'https://env.exemple.test'], 'envoi.serveur.secrets' => ['srv1' => 'x']]);
    expect($etape()['etat'])->toBe('a_faire')->and($etape()['detail'])->toContain('ne peut pas être lu')->and($this->resolutionsDns)->toBe(0);
    Http::assertNothingSent();
});

test('la commande locale ne dit plus qu’il manque des variables quand l’accès est enregistré', function () {
    expect(app(DepotServeurs::class)->lister($this->ws)[0]['manque'])->toBe(['ENVOI_SERVEUR_URLS', 'ENVOI_SERVEUR_SECRETS']);
    asbPoser($this);
    expect(app(DepotServeurs::class)->lister($this->ws)[0]['manque'])->toBe([]);
});

test('un autre espace ne voit ni l’accès ni la demande', function () {
    $id = (string) $this->postJson(ASB_ROUTE . '/code', asbCorps($this))->json('demande_id');
    $code = asbCode();
    $b = $this->espace(true);
    $this->actingAs($this->compte($b, 'owner'), 'sanctum');
    $this->postJson(ASB_ROUTE . "/{$id}/confirmer", ['code' => $code])->assertStatus(409);
    expect($this->getJson(ASB_ROUTE)->assertOk()->json('serveurs'))->toBe([]);
    expect(app(DepotAccesServeur::class)->lire((string) $b->id, 'srv1'))->toBeNull();
});

test('la table refuse : naître active, changer un contenu chiffré, rouvrir une ligne close, supprimer', function () {
    $refuse = function (\Closure $f): bool {
        try {
            DB::transaction(fn () => WorkspaceContext::run($this->ws, $f));
        } catch (QueryException) {
            return true;
        }

        return false;
    };
    $ligne = ['workspace_id' => $this->ws, 'source' => 'srv1', 'geste' => 'pose', 'acces_chiffre' => 'x', 'cle_empreinte' => 'x', 'demande_par' => $this->proprio->id, 'code_empreinte' => 'x', 'expire_le' => now()->addMinutes(10)];
    $t = fn () => DB::table('envoi_serveurs_acces');
    expect($refuse(fn () => $t()->insert($ligne + ['etat' => 'actif', 'confirme_le' => now()])))->toBeTrue()
        ->and($refuse(fn () => $t()->insert(['acces_chiffre' => null] + $ligne)))->toBeTrue();
    $id = asbPoser($this);
    expect($refuse(fn () => $t()->where('id', $id)->update(['acces_chiffre' => 'autre'])))->toBeTrue()
        ->and($refuse(fn () => $t()->where('id', $id)->update(['tentatives' => 6])))->toBeTrue()
        ->and($refuse(fn () => $t()->where('id', $id)->delete()))->toBeTrue()
        ->and($refuse(fn () => DB::statement('TRUNCATE envoi_serveurs_acces')))->toBeTrue();
    asbPoser($this);
    expect($refuse(fn () => $t()->where('id', $id)->update(['etat' => 'en_attente'])))->toBeTrue();
});

// ───────────────────────── Essais simultanés, vrai rôle applicatif ─────────────────────────

test('huit essais faux en même temps : cinq comptés, le bon code ne passe plus ; trois bons codes en même temps : un seul accepté', function () {
    $owner = DB::connection('pgsql_owner');
    $ws = (string) Str::uuid();
    $u = (string) Str::uuid();
    $cle = (string) config('envoi.serveur.acces_cle');
    $env = getenv() + [];
    $env['ENVOI_SERVEUR_ACCES_CLE'] = $cle;
    $env['CRM_DB_APP_ROLE_ENABLED'] = 'true';
    $avant = DB::getDefaultConnection();
    $lancer = function (string $id, array $codes) use ($ws, $u, $env): array {
        $depart = microtime(true) + 3;
        $procs = $tubes = [];
        foreach ($codes as $i => $code) {
            $procs[$i] = proc_open([PHP_BINARY, base_path('tests/Support/acces-serveur-code-concurrent.php'), $ws, $u, $id, $code, sprintf('%.4F', $depart)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tubes[$i], base_path(), $env);
        }
        $sorties = [];
        foreach ($procs as $i => $p) {
            $texte = stream_get_contents($tubes[$i][1]) . stream_get_contents($tubes[$i][2]);
            $sorties[] = $s = proc_close($p);
            expect($s)->toBeIn([0, 3], $texte);
        }

        return $sorties;
    };
    try {
        $owner->statement("INSERT INTO workspaces (id, name, slug, settings, created_at, updated_at) VALUES (?, 'ASB', ?, '{}', now(), now())", [$ws, 'asb-' . substr($ws, 0, 8)]);
        $owner->statement("INSERT INTO users (id, email, name, password_hash, current_workspace_id, created_at, updated_at) VALUES (?, ?, 'Compte', 'x', ?, now(), now())", [$u, 'asb-' . substr($u, 0, 8) . '@example.test', $ws]);
        $owner->select('SELECT set_config(?, ?, false)', ['app.current_workspace_id', $ws]);
        $owner->statement("INSERT INTO envoi_serveurs (workspace_id, source, url_base) VALUES (?, 'srv1', 'https://envoi.exemple.test')", [$ws]);
        DB::setDefaultConnection('pgsql_app'); // RLS armée, droits réels de l'application
        $service = app(ChangementAccesServeur::class);
        $demander = fn (): string => $service->demander($ws, $u, 'proprio@example.test', 'srv1', 'pose', new AccesServeur('https://envoi.exemple.test', ASB_SECRET, $this->pki['ac'], $this->pki['certificat'], $this->pki['cle_privee']))['demande_id'];
        $tentatives = fn (string $id): int => (int) $owner->table('envoi_serveurs_acces')->where('id', $id)->value('tentatives');

        $id = $demander();
        $code = asbCode();
        $faux = array_values(array_diff(['000001', '000002', '000003', '000004', '000005', '000006', '000007', '000008', '000009'], [$code]));
        expect($lancer($id, array_slice($faux, 0, 8)))->toBe(array_fill(0, 8, 3))->and($tentatives($id))->toBe(5)
            ->and($lancer($id, [$code]))->toBe([3]);

        $id = $demander();
        $sorties = $lancer($id, array_fill(0, 3, asbCode()));
        sort($sorties);
        expect($sorties)->toBe([0, 3, 3])->and(app(DepotAccesServeur::class)->lire($ws, 'srv1')?->secret)->toBe(ASB_SECRET);
    } finally {
        DB::setDefaultConnection($avant);
        DB::connection('pgsql_app')->disconnect();
        EspaceValide::retirer($ws);
        $owner->table('users')->where('id', $u)->delete();
        $owner->disconnect();
    }
});
