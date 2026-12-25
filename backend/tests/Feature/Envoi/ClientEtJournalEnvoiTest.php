<?php

use App\Envoi\Serveur\ClientServeurEnvoiHmac;
use App\Envoi\Serveur\Contrat\CommandeurServeur;
use App\Envoi\Serveur\Contrat\TireurEvenements;
use App\Envoi\Serveur\FluxReponsePlafonne;
use App\Envoi\Serveur\JournalCommandes;
use App\Envoi\Serveur\RejoueurCommandes;
use App\Envoi\Serveur\ServeurEnvoiRefuse;
use App\Envoi\Serveur\SignatureEnvoi;
use App\Envoi\Serveur\VerificateurHmacEnvoi;
use App\Envoi\Smtp\ResolveurHote;
use App\Support\WorkspaceContext;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const ENVOI_EPOQUE_A = '0123456789abcdef';
const ENVOI_EPOQUE_B = 'fedcba9876543210';

beforeEach(function () {
    // m7 : horloge figée, en UTC (jamais de dépendance à l'heure de la machine ni à son fuseau).
    Carbon::setTestNow(Carbon::now('UTC')->startOfSecond());
    // M1 : TLS mutuel + AC privée OBLIGATOIRES dès que reel_actif est vrai (fichiers factices, rien n'est lu par Http::fake).
    $this->pki = [];
    foreach (['ca', 'cert', 'cle'] as $n) {
        $f = (string) tempnam(sys_get_temp_dir(), 'envoi-k1-' . $n);
        file_put_contents($f, "-----BEGIN FAKE-----\n-----END FAKE-----\n");
        $this->pki[$n] = $f;
    }
    config([
        'crm.ingest.replay_store' => 'array',
        'envoi.reel_actif' => true,
        'envoi.k1_actif' => true,
        'envoi.serveur.secrets' => ['srv1' => 'secret-de-test'],
        'envoi.serveur.urls' => ['srv1' => 'https://envoi.exemple.test'],
        'envoi.serveur.ca_path' => $this->pki['ca'],
        'envoi.serveur.client_cert_path' => $this->pki['cert'],
        'envoi.serveur.client_key_path' => $this->pki['cle'],
        'envoi.serveur.tolere_transaction_englobante' => true, // RefreshDatabase ouvre une transaction englobante
    ]);
    app()->instance(ResolveurHote::class, new class implements ResolveurHote
    {
        public function resoudre(string $hote): array
        {
            return ['93.184.216.34'];
        }
    });
    $this->ws = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $this->ws, 'name' => 'T', 'slug' => 'k1-' . substr($this->ws, 0, 8), 'created_at' => now(), 'updated_at' => now()]);
    WorkspaceContext::run($this->ws, fn () => DB::table('envoi_serveurs')->insert(['workspace_id' => $this->ws, 'source' => 'srv1', 'url_base' => 'https://zz.invalid']));
});

afterEach(function () {
    Carbon::setTestNow();
    foreach ($this->pki as $f) {
        @unlink($f);
    }
});

/** Réponse signée comme le ferait le serveur, liée au nonce de la requête. */
function envoiReponseSignee(array $donnees, ?string $ws = null, string $secret = 'secret-de-test', int $statut = 200): Closure
{
    return function (Request $r) use ($donnees, $ws, $secret, $statut) {
        $espace = $ws ?? $r->header('X-Envoi-Workspace')[0];
        // Audit #461 : la passerelle répond TOUJOURS avec son époque ; `'epoque' => null` explicite la retire.
        $donnees = array_key_exists('evenements', $donnees) ? $donnees + ['epoque' => ENVOI_EPOQUE_A] : $donnees;
        // Comme la vraie passerelle : la réponse à une commande porte son commande_id.
        $commandeId = json_decode($r->body(), true)['commande_id'] ?? null;
        $corps = json_encode($donnees + ['workspace_id' => $espace] + ($commandeId === null ? [] : ['commande_id' => $commandeId]), JSON_THROW_ON_ERROR);
        $sig = SignatureEnvoi::signer($secret, SignatureEnvoi::chargeReponse($r->header('X-Envoi-Nonce')[0], $espace, $statut, $corps));

        return Http::response($corps, $statut, ['X-Envoi-Signature' => SignatureEnvoi::entete('1', $sig)]);
    };
}

function envoiCmd(): string
{
    return (string) Str::uuid();
}

test('journal : intention unique par espace, rejeu = no-op, autre corps = refus', function () {
    $j = app(JournalCommandes::class);
    $id = envoiCmd();
    expect($j->enregistrer($this->ws, $id, 'pause', 'srv1'))->toBeTrue()
        ->and($j->enregistrer($this->ws, $id, 'pause', 'srv1'))->toBeFalse()
        ->and(fn () => $j->enregistrer($this->ws, $id, 'retrait', 'srv1'))->toThrow(ServeurEnvoiRefuse::class);
    expect(WorkspaceContext::run($this->ws, fn () => DB::table('envoi_journal_commandes')->whereNotNull('commande_id')->count()))->toBe(1);
});

test('journal : le même commande_id peut exister dans deux espaces (UNIQUE par espace)', function () {
    $ws2 = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $ws2, 'name' => 'T2', 'slug' => 'k1b-' . substr($ws2, 0, 8), 'created_at' => now(), 'updated_at' => now()]);
    $id = envoiCmd();
    $j = app(JournalCommandes::class);
    expect($j->enregistrer($this->ws, $id, 'pause', 'srv1'))->toBeTrue()->and($j->enregistrer($ws2, $id, 'pause', 'srv1'))->toBeTrue();
});

test('commander : requête signée (méthode+chemin+nonce+corps) acceptée ; second appel après acquittement = déjà émis', function () {
    Http::fake(['*' => envoiReponseSignee([])]);
    $client = app(CommandeurServeur::class);
    $id = envoiCmd();
    expect($client)->toBeInstanceOf(ClientServeurEnvoiHmac::class)
        ->and($client->commander($this->ws, 'srv1', $id, 'pause'))->toBeTrue()
        ->and($client->commander($this->ws, 'srv1', $id, 'pause'))->toBeFalse();
    Http::assertSentCount(1);
    Http::assertSent(function (Request $r) {
        $ent = $r->header('X-Envoi-Signature')[0];
        $v = new VerificateurHmacEnvoi;

        return $r->url() === 'https://envoi.exemple.test/v1/commandes/pause'
            && str_starts_with($ent, 'k=1,sha256=')
            && $v->verifier('secret-de-test', 'srv1', $r->header('X-Envoi-Timestamp')[0], $r->header('X-Envoi-Nonce')[0], $ent, $r->body(), 'POST', '/v1/commandes/pause', $r->header('X-Envoi-Workspace')[0]) === 200;
    });
});

test('COMMANDE PERDUE : panne réseau = pas d’acquittement ; renvoi avec le même commande_id', function () {
    $id = envoiCmd();
    $panne = true;
    $ok = envoiReponseSignee([]);
    // Capture PAR RÉFÉRENCE : une fonction fléchée figerait $panne à true et la « fin de panne » ne serait jamais vue.
    Http::fake(['*' => function (Request $r) use (&$panne, $ok) {
        return $panne ? Http::response('boom', 500) : $ok($r);
    }]);
    $client = app(CommandeurServeur::class);
    expect(fn () => $client->commander($this->ws, 'srv1', $id, 'pause'))->toThrow(ServeurEnvoiRefuse::class);
    expect(WorkspaceContext::run($this->ws, fn () => DB::table('envoi_journal_commandes')->where('commande', JournalCommandes::ACQUITTEMENT)->count()))->toBe(0);

    $panne = false;
    expect($client->commander($this->ws, 'srv1', $id, 'pause'))->toBeTrue();
    Http::assertSentCount(2);
    Http::assertSent(fn (Request $r) => str_contains($r->body(), $id));
    expect(WorkspaceContext::run($this->ws, fn () => DB::table('envoi_journal_commandes')->where('commande', JournalCommandes::ACQUITTEMENT)->count()))->toBe(1);
});

test('même commande_id avec un autre corps : refus, aucun appel', function () {
    Http::fake(['*' => envoiReponseSignee([])]);
    $client = app(CommandeurServeur::class);
    $id = envoiCmd();
    $client->commander($this->ws, 'srv1', $id, 'pause');
    expect(fn () => $client->commander($this->ws, 'srv1', $id, 'retrait'))->toThrow(ServeurEnvoiRefuse::class);
    Http::assertSentCount(1);
});

test('commande_id non UUID ou nom de commande invalide : refus', function () {
    Http::fake();
    $c = app(CommandeurServeur::class);
    expect(fn () => $c->commander($this->ws, 'srv1', 'cmd-1', 'pause'))->toThrow(ServeurEnvoiRefuse::class)
        ->and(fn () => $c->commander($this->ws, 'srv1', envoiCmd(), '../x'))->toThrow(ServeurEnvoiRefuse::class);
    Http::assertNothingSent();
});

test('transaction ouverte : appel refusé (sans la dérogation de test)', function () {
    config(['envoi.serveur.tolere_transaction_englobante' => false]);
    Http::fake();
    expect(DB::transactionLevel())->toBeGreaterThan(0)
        ->and(fn () => app(CommandeurServeur::class)->commander($this->ws, 'srv1', envoiCmd(), 'pause'))->toThrow(ServeurEnvoiRefuse::class);
    Http::assertNothingSent();
});

test('interrupteur ENVOI_REEL_ACTIF éteint : aucun appel', function () {
    config(['envoi.reel_actif' => false]);
    Http::fake();
    expect(fn () => app(TireurEvenements::class)->tirer($this->ws, 'srv1', null, 10, new DateTimeImmutable))->toThrow(ServeurEnvoiRefuse::class)
        ->and(fn () => app(CommandeurServeur::class)->commander($this->ws, 'srv1', envoiCmd(), 'pause'))->toThrow(ServeurEnvoiRefuse::class);
    Http::assertNothingSent();
});

test('SSRF : l’adresse vient de la configuration, jamais de envoi_serveurs.url_base', function () {
    Http::fake(['*' => envoiReponseSignee(['evenements' => []])]);
    app(TireurEvenements::class)->tirer($this->ws, 'srv1', null, 10, new DateTimeImmutable);
    Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://envoi.exemple.test/v1/evenements?') && ! str_contains($r->url(), 'zz.invalid'));
});

test('SSRF : configuration http, hôte privé ou absente = refus, aucun appel', function (string $url, array $ips) {
    config(['envoi.serveur.urls' => ['srv1' => $url]]);
    app()->instance(ResolveurHote::class, new class($ips) implements ResolveurHote
    {
        public function __construct(private array $ips) {}

        public function resoudre(string $hote): array
        {
            return $this->ips;
        }
    });
    Http::fake();
    expect(fn () => app(TireurEvenements::class)->tirer($this->ws, 'srv1', null, 10, new DateTimeImmutable))->toThrow(ServeurEnvoiRefuse::class);
    Http::assertNothingSent();
})->with([
    'http' => ['http://envoi.exemple.test', ['93.184.216.34']],
    'privé' => ['https://envoi.exemple.test', ['10.1.2.3']],
    'absente' => ['', ['93.184.216.34']],
]);

test('tirer : lit un lot signé (GET /v1/evenements), plafonne limite à 500, sans ouverture', function () {
    Http::fake(['*' => envoiReponseSignee(['evenements' => [['event_id' => 'e1', 'seq' => 1, 'type' => 'livre', 'id_injection' => 'm1']], 'curseur_suivant' => '1'])]);
    $lot = app(TireurEvenements::class)->tirer($this->ws, 'srv1', '0', 100000, new DateTimeImmutable('-1 hour'));
    expect($lot->evenements)->toHaveCount(1)->and($lot->curseurSuivant)->toBe('1');
    Http::assertSent(function (Request $r) {
        parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);

        return $r->method() === 'GET' && $q['limite'] === '500'
            && (new VerificateurHmacEnvoi)->verifier('secret-de-test', 'srv1', $r->header('X-Envoi-Timestamp')[0], $r->header('X-Envoi-Nonce')[0], $r->header('X-Envoi-Signature')[0], (string) parse_url($r->url(), PHP_URL_QUERY), 'GET', '/v1/evenements', $r->header('X-Envoi-Workspace')[0]) === 200;
    });
});

test('réponse : signature fausse, autre espace, non signée = rejetées', function (Closure $reponse) {
    Http::fake(['*' => $reponse]);
    expect(fn () => app(TireurEvenements::class)->tirer($this->ws, 'srv1', null, 10, new DateTimeImmutable))->toThrow(ServeurEnvoiRefuse::class);
})->with([
    'secret différent' => [fn () => envoiReponseSignee(['evenements' => []], null, 'autre-secret')],
    'autre espace' => [fn () => envoiReponseSignee(['evenements' => []], (string) Str::uuid())],
    'non signée' => [fn () => Http::response(['workspace_id' => 'x', 'evenements' => []], 200)],
]);

test('réponse rejouée (signée pour un autre nonce) : rejetée', function () {
    $ancienne = null;
    Http::fake(['*' => function (Request $r) use (&$ancienne) {
        $corps = json_encode(['workspace_id' => $this->ws, 'evenements' => []]);
        $sig = SignatureEnvoi::signer('secret-de-test', SignatureEnvoi::chargeReponse((string) Str::uuid(), $this->ws, 200, $corps));

        return Http::response($corps, 200, ['X-Envoi-Signature' => $sig]);
    }]);
    expect(fn () => app(TireurEvenements::class)->tirer($this->ws, 'srv1', null, 10, new DateTimeImmutable))->toThrow(ServeurEnvoiRefuse::class);
});

test('réponse : clés manquantes, > 500 événements, trop grosse, curseur qui recule = erreur propre', function (array $donnees) {
    Http::fake(['*' => envoiReponseSignee($donnees)]);
    expect(fn () => app(TireurEvenements::class)->tirer($this->ws, 'srv1', '50', 1000, new DateTimeImmutable))->toThrow(ServeurEnvoiRefuse::class);
})->with([
    'sans evenements' => [[]],
    'événement incomplet' => [['evenements' => [['event_id' => 'e1']]]],
    'type invalide' => [['evenements' => [['event_id' => 'e1', 'seq' => 1, 'type' => 'Ouvert!', 'id_injection' => 'm']]]],
    '501 événements' => [['evenements' => array_fill(0, 501, ['event_id' => 'e', 'seq' => 1, 'type' => 'livre', 'id_injection' => 'm'])]],
    'curseur en arrière' => [['evenements' => [], 'curseur_suivant' => '10']],
]);

test('réponse trop volumineuse : refus', function () {
    Http::fake(['*' => envoiReponseSignee(['evenements' => [], 'bourrage' => str_repeat('a', 1_100_000)])]);
    expect(fn () => app(TireurEvenements::class)->tirer($this->ws, 'srv1', null, 10, new DateTimeImmutable))->toThrow(ServeurEnvoiRefuse::class);
});

test('le message d’exception ne contient aucun extrait de la réponse', function () {
    Http::fake(['*' => Http::response('SECRET-DANS-LA-REPONSE', 500)]);
    try {
        app(TireurEvenements::class)->tirer($this->ws, 'srv1', null, 10, new DateTimeImmutable);
        $this->fail('attendu');
    } catch (ServeurEnvoiRefuse $e) {
        expect($e->getMessage())->not->toContain('SECRET-DANS-LA-REPONSE');
    }
});

test('secret par serveur et identifiant de clé configurables', function () {
    config(['envoi.serveur.secrets' => ['srv1' => 'secret-srv1'], 'envoi.serveur.cles' => ['srv1' => '9']]);
    Http::fake(['*' => envoiReponseSignee(['evenements' => []], null, 'secret-srv1')]);
    app(TireurEvenements::class)->tirer($this->ws, 'srv1', null, 10, new DateTimeImmutable);
    Http::assertSent(fn (Request $r) => str_starts_with($r->header('X-Envoi-Signature')[0], 'k=9,'));
});

test('secret vide : aucun appel réseau, refus', function () {
    config(['envoi.serveur.secrets' => ['srv1' => '']]);
    Http::fake();
    expect(fn () => app(CommandeurServeur::class)->commander($this->ws, 'srv1', envoiCmd(), 'pause'))->toThrow(RuntimeException::class);
    Http::assertNothingSent();
});

test('serveur inconnu : refus', function () {
    Http::fake();
    expect(fn () => app(TireurEvenements::class)->tirer($this->ws, 'autre', null, 10, new DateTimeImmutable))->toThrow(RuntimeException::class);
    Http::assertNothingSent();
});

test('le client n’est pas un singleton', function () {
    expect(app(ClientServeurEnvoiHmac::class))->not->toBe(app(ClientServeurEnvoiHmac::class));
});

// ───────────────────────── Audit sécurité (PR #446) ─────────────────────────

function envoiNbIntentions($t): int
{
    return WorkspaceContext::run($t->ws, fn () => DB::table('envoi_journal_commandes')->whereNotNull('commande_id')->count());
}

test('m10 : interrupteur propre à K1 éteint (même avec reel_actif) : aucun appel, aucune trace', function () {
    config(['envoi.k1_actif' => false]);
    Http::fake();
    expect(config('envoi.k1_actif'))->toBeFalse()
        ->and(fn () => app(CommandeurServeur::class)->commander($this->ws, 'srv1', envoiCmd(), 'pause'))->toThrow(ServeurEnvoiRefuse::class)
        ->and(fn () => app(TireurEvenements::class)->tirer($this->ws, 'srv1', null, 10, new DateTimeImmutable))->toThrow(ServeurEnvoiRefuse::class);
    Http::assertNothingSent();
    expect(envoiNbIntentions($this))->toBe(0);
});

test('m10 : ENVOI_K1_ACTIF est faux par défaut dans la configuration', function () {
    expect((require config_path('envoi.php'))['k1_actif'])->toBeFalse();
});

test('m6 : source sans configuration propre = refus (jamais de repli sur un secret ou une URL globaux)', function (array $config) {
    config($config + ['envoi.serveur.secret' => 'global', 'envoi.serveur.url' => 'https://global.exemple.test']);
    Http::fake();
    expect(fn () => app(TireurEvenements::class)->tirer($this->ws, 'srv1', null, 10, new DateTimeImmutable))->toThrow(ServeurEnvoiRefuse::class);
    Http::assertNothingSent();
})->with([
    'sans secret propre' => [['envoi.serveur.secrets' => []]],
    'sans URL propre' => [['envoi.serveur.urls' => []]],
]);

test('m5 : source inactive, adresse absente ou hôte refusé = AUCUNE intention enregistrée', function (Closure $preparer) {
    $preparer($this);
    Http::fake();
    expect(fn () => app(CommandeurServeur::class)->commander($this->ws, 'srv1', envoiCmd(), 'pause'))->toThrow(ServeurEnvoiRefuse::class);
    Http::assertNothingSent();
    expect(envoiNbIntentions($this))->toBe(0);
})->with([
    'source inactive' => [fn ($t) => WorkspaceContext::run($t->ws, fn () => DB::table('envoi_serveurs')->where('source', 'srv1')->update(['actif' => false]))],
    'adresse absente' => [fn () => config(['envoi.serveur.urls' => ['srv1' => '']])],
    'hôte http' => [fn () => config(['envoi.serveur.urls' => ['srv1' => 'http://envoi.exemple.test']])],
    'TLS mutuel incomplet' => [fn () => config(['envoi.serveur.client_key_path' => ''])],
]);

test('m1 : liste blanche des commandes, nom réservé « injection » interdit', function (string $nom, bool $ok) {
    Http::fake(['*' => envoiReponseSignee(['statut' => 'ok'])]);
    // Contrat v3 (C3-3) : un retrait porte ses cibles ; les autres commandes n'en ont jamais.
    $appel = fn () => app(CommandeurServeur::class)->commander($this->ws, 'srv1', envoiCmd(), $nom, $nom === 'retrait' ? [(string) Str::uuid()] : []);
    if ($ok) {
        expect($appel())->toBeTrue();
    } else {
        expect($appel)->toThrow(ServeurEnvoiRefuse::class);
        Http::assertNothingSent();
        expect(envoiNbIntentions($this))->toBe(0);
    }
})->with([
    ['pause', true], ['reprise', true], ['retrait', true],
    ['injection', false], ['acquittement', false], ['inconnue', false], ['Pause', false],
]);

test('m3 : workspace_id dans la charge SIGNÉE : le changer invalide la signature', function () {
    Http::fake(['*' => envoiReponseSignee([])]);
    app(CommandeurServeur::class)->commander($this->ws, 'srv1', envoiCmd(), 'pause');
    Http::assertSent(function (Request $r) {
        $v = new VerificateurHmacEnvoi;
        $args = ['secret-de-test', 'srv1', $r->header('X-Envoi-Timestamp')[0], $r->header('X-Envoi-Nonce')[0], $r->header('X-Envoi-Signature')[0], $r->body(), 'POST', '/v1/commandes/pause'];

        return $v->verifier(...[...$args, (string) Str::uuid()]) === 401 // autre espace : rejeté (sans consommer le nonce)
            && $v->verifier(...[...$args, '']) === 401                      // espace absent : rejeté
            && $v->verifier(...[...$args, $r->header('X-Envoi-Workspace')[0]]) === 200;
    });
});

test('m7 : horodatage signé = horloge figée en UTC ; « depuis » toujours en UTC', function () {
    Http::fake(['*' => envoiReponseSignee(['evenements' => []])]);
    app(TireurEvenements::class)->tirer($this->ws, 'srv1', null, 10, new DateTimeImmutable('2026-01-01 01:00:00', new DateTimeZone('Europe/Paris')));
    Http::assertSent(function (Request $r) {
        parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);

        return $r->header('X-Envoi-Timestamp')[0] === (string) Carbon::now('UTC')->getTimestamp()
            && $q['depuis'] === '2026-01-01T00:00:00+00:00';
    });
});

test('m3 : délais bornés 1..30 s (jamais 0 = infini) ; m2 : flux plafonné ; M2 : aucune AC publique', function (int $demande, int $attendu) {
    config(['envoi.serveur.connect_timeout' => $demande, 'envoi.serveur.timeout' => $demande]);
    $vu = null;
    Http::fake(['*' => function (Request $r, array $options) use (&$vu) {
        $vu = $options;

        return envoiReponseSignee(['evenements' => []])($r);
    }]);
    app(TireurEvenements::class)->tirer($this->ws, 'srv1', null, 10, new DateTimeImmutable);
    expect($vu['timeout'])->toBe($attendu)->and($vu['connect_timeout'])->toBe($attendu)
        ->and($vu['sink'])->toBeInstanceOf(FluxReponsePlafonne::class)
        ->and($vu['verify'])->toBe($this->pki['ca'])
        ->and($vu['cert'])->toBe($this->pki['cert'])->and($vu['ssl_key'])->toBe($this->pki['cle'])
        ->and(is_dir($vu['curl'][CURLOPT_CAPATH]))->toBeTrue()
        ->and(glob(rtrim($vu['curl'][CURLOPT_CAPATH], '/') . '/*'))->toBe([]);
})->with([[0, 1], [-5, 1], [7, 7], [999, 30]]);

test('M4 : la source est enregistrée dans l’intention du journal', function () {
    Http::fake(['*' => envoiReponseSignee([])]);
    $id = envoiCmd();
    app(CommandeurServeur::class)->commander($this->ws, 'srv1', $id, 'pause');
    $ligne = WorkspaceContext::run($this->ws, fn () => DB::table('envoi_journal_commandes')->where('commande_id', $id)->first());
    expect($ligne->source)->toBe('srv1')->and($ligne->commande)->toBe('pause');
});

test('M4 : rejeu des intentions non acquittées, idempotent par commande_id', function () {
    $panne = true;
    $ok = envoiReponseSignee(['statut' => 'ok']); // réponse réelle de la passerelle : une reprise n'est acquittée que sur « ok »
    Http::fake(['*' => function (Request $r) use (&$panne, $ok) {
        return $panne ? Http::response('boom', 500) : $ok($r);
    }]);
    $perdue = envoiCmd();
    $livree = envoiCmd();
    $client = app(CommandeurServeur::class);
    // E4 : une pause perdue suivie d'une reprise livrée n'est plus rejouée (état périmé, cf. tests E4) ; un RETRAIT, lui, l'est toujours.
    $cible = (string) Str::uuid(); // contrat v3 : un retrait porte ses cibles (le rejeu les relit du journal)
    expect(fn () => $client->commander($this->ws, 'srv1', $perdue, 'retrait', [$cible]))->toThrow(ServeurEnvoiRefuse::class);
    $panne = false;
    $client->commander($this->ws, 'srv1', $livree, 'reprise');
    Http::assertSentCount(2);

    $bilan = app(RejoueurCommandes::class)->rejouer();
    expect($bilan)->toBe(['rejouees' => 1, 'echecs' => 0]);
    Http::assertSentCount(3);
    Http::assertSent(fn (Request $r) => str_contains($r->body(), $perdue) && str_contains($r->body(), $cible) && str_ends_with($r->url(), '/v1/commandes/retrait'));

    // Idempotent : plus rien à rejouer, aucun nouvel appel, aucun doublon d'acquittement.
    expect(app(RejoueurCommandes::class)->rejouer())->toBe(['rejouees' => 0, 'echecs' => 0]);
    Http::assertSentCount(3);
    expect(WorkspaceContext::run($this->ws, fn () => DB::table('envoi_journal_commandes')->where('commande', JournalCommandes::ACQUITTEMENT)->count()))->toBe(2);
});

test('M4 : le rejeu compte les échecs sans les perdre, et ne fait rien si K1 est éteint', function () {
    Http::fake(['*' => Http::response('boom', 500)]);
    $id = envoiCmd();
    expect(fn () => app(CommandeurServeur::class)->commander($this->ws, 'srv1', $id, 'pause'))->toThrow(ServeurEnvoiRefuse::class);
    expect(app(RejoueurCommandes::class)->rejouer())->toBe(['rejouees' => 0, 'echecs' => 1]);
    config(['envoi.k1_actif' => false]);
    Http::fake();
    expect(app(RejoueurCommandes::class)->rejouer())->toBe(['rejouees' => 0, 'echecs' => 0]);
    Http::assertNothingSent();
    expect(envoiNbIntentions($this))->toBe(1);
});

test('M4 : commande artisan envoi:rejouer-commandes', function () {
    Http::fake();
    $this->artisan('envoi:rejouer-commandes')->assertExitCode(0);
    Http::assertNothingSent();
});

test('m4 : acquittement unique par (espace, commande_id) en base', function () {
    $id = envoiCmd();
    $ligne = ['workspace_id' => $this->ws, 'commande' => JournalCommandes::ACQUITTEMENT, 'auteur' => 'serveur-k1', 'details' => '{}', 'cle_idempotence' => $id];
    WorkspaceContext::run($this->ws, function () use ($ligne) {
        DB::table('envoi_journal_commandes')->insert($ligne);
        expect(fn () => DB::transaction(fn () => DB::table('envoi_journal_commandes')->insert($ligne)))->toThrow(QueryException::class);
    });
    // Deux appels de acquitter() restent sans effet de bord (idempotent).
    $autre = envoiCmd();
    app(JournalCommandes::class)->acquitter($this->ws, $autre);
    app(JournalCommandes::class)->acquitter($this->ws, $autre);
    expect(app(JournalCommandes::class)->estAcquittee($this->ws, $autre))->toBeTrue();
});

test('m9 : commande_id doit être un UUID (CHECK en base) ; plus d’index global créé puis supprimé', function () {
    WorkspaceContext::run($this->ws, function () {
        expect(fn () => DB::transaction(fn () => DB::table('envoi_journal_commandes')->insert([
            'workspace_id' => $this->ws, 'commande' => 'pause', 'auteur' => 'x', 'commande_id' => 'pas-un-uuid', 'source' => 'srv1',
        ])))->toThrow(QueryException::class);
    });
    $index = collect(DB::select("SELECT indexname FROM pg_indexes WHERE tablename = 'envoi_journal_commandes'"))->pluck('indexname')->all();
    expect($index)->toContain('envoi_journal_commandes_ws_commande_id_uniq')
        ->and($index)->not->toContain('envoi_journal_commandes_commande_id_uniq')
        ->and(glob(database_path('migrations/*envoi_k1_unicite_par_espace_et_https*')))->toBe([]);
});

// --- Audit #461 (1) : K1 mémorise l'époque de la passerelle et la renvoie à chaque tirage ---

function envoiEtatTirage(string $ws): object
{
    return WorkspaceContext::run($ws, fn () => DB::table('envoi_serveurs')->where('workspace_id', $ws)->where('source', 'srv1')->first());
}

function envoiParametresEnvoyes(): array
{
    $dernier = Http::recorded()->last()[0];
    parse_str((string) parse_url($dernier->url(), PHP_URL_QUERY), $q);

    return $q;
}

/** Réponse 409 de la passerelle, signée comme elle le fait. */
function envoiReponse409(array $corps = ['erreur' => 'curseur_desynchronise', 'epoque' => ENVOI_EPOQUE_B, 'dernier' => 3]): Closure
{
    return envoiReponseSignee($corps, null, 'secret-de-test', 409);
}

test('époque : le premier tirage ne l’envoie pas, la mémorise, puis la renvoie à chaque tirage', function () {
    Http::fake(['*' => envoiReponseSignee(['evenements' => [], 'curseur_suivant' => '0'])]);
    app(TireurEvenements::class)->tirer($this->ws, 'srv1', null, 10, new DateTimeImmutable);
    expect(envoiParametresEnvoyes())->not->toHaveKey('epoque')
        ->and(envoiEtatTirage($this->ws)->epoque_passerelle)->toBe(ENVOI_EPOQUE_A);
    $lot = app(TireurEvenements::class)->tirer($this->ws, 'srv1', '0', 10, new DateTimeImmutable);
    expect(envoiParametresEnvoyes()['epoque'])->toBe(ENVOI_EPOQUE_A)
        ->and($lot->epoque)->toBe(ENVOI_EPOQUE_A);
    app(TireurEvenements::class)->tirer($this->ws, 'srv1', '0', 10, new DateTimeImmutable);
    expect(envoiParametresEnvoyes()['epoque'])->toBe(ENVOI_EPOQUE_A);
});

test('époque : 409 curseur_desynchronise = alerte critique + arrêt du tirage de ce serveur, sans aucun appel ensuite', function () {
    Log::spy();
    $courante = envoiReponseSignee(['evenements' => []]);
    Http::fake(['*' => function (Request $r) use (&$courante) {
        return $courante($r);
    }]);
    app(TireurEvenements::class)->tirer($this->ws, 'srv1', null, 10, new DateTimeImmutable); // époque mémorisée
    $courante = envoiReponse409();
    expect(fn () => app(TireurEvenements::class)->tirer($this->ws, 'srv1', '2', 10, new DateTimeImmutable))->toThrow(ServeurEnvoiRefuse::class);
    Log::shouldHaveReceived('critical')->once();
    expect(envoiEtatTirage($this->ws)->tirage_bloque_le)->not->toBeNull()
        ->and(envoiEtatTirage($this->ws)->epoque_passerelle)->toBe(ENVOI_EPOQUE_A, 'l’ancienne époque n’est JAMAIS écrasée en silence');
    $avant = Http::recorded()->count();
    expect(fn () => app(TireurEvenements::class)->tirer($this->ws, 'srv1', '2', 10, new DateTimeImmutable))->toThrow(ServeurEnvoiRefuse::class)
        ->and(Http::recorded()->count())->toBe($avant, 'aucun appel réseau une fois le tirage arrêté');
});

test('époque : base recréée dont le compteur a rattrapé le curseur (200 mais autre époque) = alerte, pas de saut silencieux', function () {
    Log::spy();
    $courante = envoiReponseSignee(['evenements' => []]);
    Http::fake(['*' => function (Request $r) use (&$courante) {
        return $courante($r);
    }]);
    app(TireurEvenements::class)->tirer($this->ws, 'srv1', null, 10, new DateTimeImmutable);
    // Une passerelle qui ignorerait `epoque` et répondrait 200 avec des événements d'une AUTRE base :
    $courante = (envoiReponseSignee(['evenements' => [['event_id' => 'x:' . ENVOI_EPOQUE_B . ':3', 'seq' => 3, 'type' => 'bounce', 'id_injection' => 'm']], 'curseur_suivant' => '3', 'epoque' => ENVOI_EPOQUE_B]));
    expect(fn () => app(TireurEvenements::class)->tirer($this->ws, 'srv1', '2', 10, new DateTimeImmutable))->toThrow(ServeurEnvoiRefuse::class);
    Log::shouldHaveReceived('critical')->once();
    expect(envoiEtatTirage($this->ws)->tirage_bloque_le)->not->toBeNull()
        ->and(envoiEtatTirage($this->ws)->epoque_passerelle)->toBe(ENVOI_EPOQUE_A);
});

test('époque : 409 non signé ou autre 409 (nonce rejoué) ne bloque pas le tirage', function (Closure $reponse) {
    Log::spy();
    Http::fake(['*' => $reponse]);
    expect(fn () => app(TireurEvenements::class)->tirer($this->ws, 'srv1', '2', 10, new DateTimeImmutable))->toThrow(ServeurEnvoiRefuse::class);
    expect(envoiEtatTirage($this->ws)->tirage_bloque_le)->toBeNull();
    Log::shouldNotHaveReceived('critical');
})->with([
    '409 non signé' => [fn () => Http::response(['erreur' => 'curseur_desynchronise', 'workspace_id' => 'x'], 409)],
    '409 signé avec un autre secret' => [fn () => envoiReponseSignee(['erreur' => 'curseur_desynchronise'], null, 'autre-secret', 409)],
    '409 nonce_rejoue' => [fn () => envoiReponse409(['erreur' => 'nonce_rejoue'])],
]);

test('époque : réponse sans époque valide = refus (pas de tirage sans époque)', function (mixed $epoque) {
    Http::fake(['*' => envoiReponseSignee(['evenements' => [], 'epoque' => $epoque])]);
    expect(fn () => app(TireurEvenements::class)->tirer($this->ws, 'srv1', null, 10, new DateTimeImmutable))->toThrow(ServeurEnvoiRefuse::class);
    expect(envoiEtatTirage($this->ws)->epoque_passerelle)->toBeNull();
})->with(['absente' => [null], 'courte' => ['abc'], 'majuscules' => ['0123456789ABCDEF'], 'nombre' => [123]]);

test('époque : le blocage du tirage ne bloque pas les commandes (pause/retrait restent possibles)', function () {
    WorkspaceContext::run($this->ws, fn () => DB::table('envoi_serveurs')->where('source', 'srv1')->update(['tirage_bloque_le' => now(), 'epoque_passerelle' => ENVOI_EPOQUE_A]));
    Http::fake(['*' => envoiReponseSignee(['commande_id' => 'x', 'statut' => 'ok'])]);
    expect(app(CommandeurServeur::class)->commander($this->ws, 'srv1', envoiCmd(), 'pause'))->toBeTrue();
    Http::assertSentCount(1);
});

test('époque : la migration ne fait qu’ajouter (aucun DROP/DELETE)', function () {
    $f = glob(database_path('migrations/*envoi_serveurs_epoque*.php'));
    expect($f)->toHaveCount(1);
    expect((string) file_get_contents($f[0]))->not->toMatch('/\b(DROP|DELETE|TRUNCATE)\s/i');
});

test('K7 : le drapeau « observation » de la passerelle est conservé par K1 (faux s’il manque)', function () {
    Http::fake(['*' => envoiReponseSignee(['evenements' => [
        ['event_id' => 'e1', 'seq' => 1, 'type' => 'rebond_dur', 'id_injection' => 'm1', 'observation' => true],
        ['event_id' => 'e2', 'seq' => 2, 'type' => 'rebond_dur', 'id_injection' => 'm2'],
        ['event_id' => 'e3', 'seq' => 3, 'type' => 'rebond_dur', 'id_injection' => 'm3', 'observation' => 'oui'],
    ], 'curseur_suivant' => '3'])]);
    $lot = app(TireurEvenements::class)->tirer($this->ws, 'srv1', '0', 10, new DateTimeImmutable('-1 hour'));
    expect(array_map(fn ($e) => $e->observation, $lot->evenements))->toBe([true, false, false]);
});

/** E4 : ids rejouables (commande_id) pour l'espace de test, dans l'ordre de rejeu. */
function envoiRejouables(string $ws): array
{
    return array_column(app(JournalCommandes::class)->nonAcquittees($ws, 50), 'commande_id');
}

test('E4 : pause non acquittée suivie d’une reprise acquittée => la pause n’est pas rejouée', function () {
    $j = app(JournalCommandes::class);
    [$p, $r] = [envoiCmd(), envoiCmd()];
    $j->enregistrer($this->ws, $p, 'pause', 'srv1');
    $j->enregistrer($this->ws, $r, 'reprise', 'srv1');
    $j->acquitter($this->ws, $r);

    expect(envoiRejouables($this->ws))->toBe([]);
});

test('E4 : pause acquittée, reprise non acquittée, pause non acquittée => seule la dernière pause est rejouée', function () {
    $j = app(JournalCommandes::class);
    [$p1, $r, $p2] = [envoiCmd(), envoiCmd(), envoiCmd()];
    $j->enregistrer($this->ws, $p1, 'pause', 'srv1');
    $j->acquitter($this->ws, $p1);
    $j->enregistrer($this->ws, $r, 'reprise', 'srv1');
    $j->enregistrer($this->ws, $p2, 'pause', 'srv1');

    expect(envoiRejouables($this->ws))->toBe([$p2]);
});

test('E4 : un retrait non acquitté est TOUJOURS rejoué, même suivi d’une pause ou d’une reprise', function () {
    $j = app(JournalCommandes::class);
    [$x, $p, $r] = [envoiCmd(), envoiCmd(), envoiCmd()];
    $j->enregistrer($this->ws, $x, 'retrait', 'srv1');
    $j->enregistrer($this->ws, $p, 'pause', 'srv1');
    $j->enregistrer($this->ws, $r, 'reprise', 'srv1');

    expect(envoiRejouables($this->ws))->toBe([$x, $r]);
});

test('E4 : le filtre est propre à la source et le journal reste en ajout seul', function () {
    $j = app(JournalCommandes::class);
    [$a, $b] = [envoiCmd(), envoiCmd()];
    $j->enregistrer($this->ws, $a, 'pause', 'srv1');
    $j->enregistrer($this->ws, $b, 'reprise', 'srv2');
    $avant = WorkspaceContext::run($this->ws, fn () => DB::table('envoi_journal_commandes')->count());

    expect(envoiRejouables($this->ws))->toBe([$a, $b]);
    expect(WorkspaceContext::run($this->ws, fn () => DB::table('envoi_journal_commandes')->count()))->toBe($avant);
});

test('E4 : pause non acquittée puis retrait seul => le journal à rejouer vaut [pause, retrait]', function () {
    $j = app(JournalCommandes::class);
    [$p, $x] = [envoiCmd(), envoiCmd()];
    $j->enregistrer($this->ws, $p, 'pause', 'srv1');
    $j->enregistrer($this->ws, $x, 'retrait', 'srv1');

    expect(envoiRejouables($this->ws))->toBe([$p, $x]); // un retrait n'est pas une pause/reprise : il ne périme pas la pause
});
