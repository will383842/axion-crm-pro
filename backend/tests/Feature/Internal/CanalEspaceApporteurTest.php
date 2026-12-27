<?php

/**
 * V4-02 — canal signé « espace apporteur », ÉTEINT par défaut. Un test par règle.
 *
 * Secrets : valeurs de FIXTURE calculées, sans aucune valeur réelle (dépôt public).
 */

use App\Http\Middleware\EspaceApporteurEteint;
use App\Support\CompteurRefusCanal;
use App\Support\EspaceApporteur\DebitEspace;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const V402_ROUTE = '/api/internal/espace-apporteur/v1/ping';
const V402_CORPS = '{"sonde":true}';

function v402Secret(string $graine): string
{
    return hash('sha256', 'v402-' . $graine);
}

function v402Configurer(string $mode = 'actif', ?string $secrets = null, string $kidEssai = ''): void
{
    config([
        'crm.espace_apporteur.mode' => $mode,
        'crm.espace_apporteur.entrant_secrets' => $secrets ?? ('k1:' . v402Secret('k1') . ',k2:' . v402Secret('k2')),
        'crm.espace_apporteur.kid_essai' => $kidEssai,
        'crm.ingest.max_clock_skew_seconds' => 300,
    ]);
}

/**
 * Envoie une requête signée. `$o` remplace : kid, secret, ts, nonce, chemin, methode, corps (envoyé),
 * signe (corps signé), signature (null = en-tête absent), serveur (variables en plus).
 *
 * @param  array<string, mixed>  $o
 */
function v402Appeler(array $o = []): TestResponse
{
    $kid = $o['kid'] ?? 'k1';
    $ts = (string) ($o['ts'] ?? time());
    $nonce = $o['nonce'] ?? (string) Str::uuid();
    $chemin = $o['chemin'] ?? V402_ROUTE;
    $methode = $o['methode'] ?? 'POST';
    $corps = $o['corps'] ?? V402_CORPS;
    $charge = $ts . '.' . $methode . ' ' . $chemin . '.' . $nonce . '.' . ($o['signe'] ?? $corps);
    $signature = array_key_exists('signature', $o)
        ? $o['signature']
        : hash_hmac('sha256', $charge, $o['secret'] ?? v402Secret($kid));

    $serveur = ['CONTENT_TYPE' => 'application/json', 'HTTP_X_ESPACE_KID' => $kid,
        'HTTP_X_ESPACE_TIMESTAMP' => $ts, 'HTTP_X_ESPACE_NONCE' => $nonce];
    if ($signature !== null) {
        $serveur['HTTP_X_ESPACE_SIGNATURE'] = $signature;
    }
    $serveur = ($o['serveur'] ?? []) + $serveur;

    return test()->call($methode, $chemin, [], [], [], $serveur, $corps);
}

function v402Refuse(TestResponse $reponse): void
{
    expect($reponse->getStatusCode())->toBe(404)
        ->and($reponse->getContent())->toBe('');
}

/** Lignes d'erreur du journal pendant `$geste`. */
function v402Erreurs(Closure $geste): array
{
    $lignes = [];
    Log::listen(function ($m) use (&$lignes) {
        if ($m->level === 'error') {
            $lignes[] = $m->message;
        }
    });
    $geste();

    return $lignes;
}

test('V4-02 — éteint par défaut : le réglage vaut « off »', function () {
    expect(config('crm.espace_apporteur.mode'))->toBe('off');
});

test('V4-02 — éteint : 404 vide pour toute méthode et tout chemin du préfixe, sans trace ni en-tête', function (string $mode) {
    v402Configurer($mode);
    $lignes = DB::table('audit_logs')->count();

    foreach (['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS', 'TRACE', 'PROPFIND', 'INVENTEE'] as $methode) {
        foreach (['', '/', '/ping', '/inconnue', '/p%69ng', '/%FF'] as $fin) {
            $reponse = v402Appeler(['methode' => $methode, 'chemin' => '/api/internal/espace-apporteur/v1' . $fin]);
            v402Refuse($reponse);
            $reponse->assertHeaderMissing('Allow')->assertHeaderMissing('X-RateLimit-Limit');
        }
    }
    v402Refuse(v402Appeler(['chemin' => '/api/internal/espace%2Dapporteur/v1/ping']));
    expect(DB::table('audit_logs')->count())->toBe($lignes);
})->with(['off' => 'off', 'vide' => '', 'mal écrit' => 'Off']);

test('V4-02 — éteint : 404 vide là où le reste de l’API répond autrement', function (array $serveur, string $methode, int $ailleurs, ?string $cas) {
    v402Configurer('off');
    config(['app.debug' => false, 'sanctum.stateful' => ['console.example.test'], 'cors.allowed_origins' => ['https://console.example.test']]);
    if ($cas === 'maintenance') {
        $maintenance = Mockery::mock(MaintenanceMode::class);
        $maintenance->shouldReceive('active')->andReturn(true);
        $maintenance->shouldReceive('data')->andReturn([]);
        app()->instance(MaintenanceMode::class, $maintenance);
    }
    // Laravel ne contrôle pas le jeton de formulaire sous APP_ENV=testing : on en sort le temps du test.
    if ($cas === 'hors test') {
        app()->instance('env', 'production');
    }

    try {
        $temoin = v402Appeler(['chemin' => '/api/internal/partners/v1/ping', 'methode' => $methode, 'serveur' => $serveur]);
        $reponse = v402Appeler(['methode' => $methode, 'serveur' => $serveur]);
    } finally {
        app()->instance('env', 'testing');
    }

    expect($temoin->getStatusCode())->toBe($ailleurs);
    v402Refuse($reponse);
    $reponse->assertHeaderMissing('Allow')->assertHeaderMissing('Access-Control-Allow-Origin');
})->with([
    'méthode remplacée' => [['HTTP_X_HTTP_METHOD_OVERRIDE' => 'INVENTEE'], 'POST', 405, null],
    'pré-vol' => [['HTTP_ORIGIN' => 'https://console.example.test', 'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST'], 'OPTIONS', 204, null],
    'maintenance' => [[], 'POST', 503, 'maintenance'],
    'taille annoncée énorme' => [['CONTENT_LENGTH' => (string) PHP_INT_MAX], 'POST', 413, null],
    'en-tête Origin de l’interface' => [['HTTP_ORIGIN' => 'https://console.example.test'], 'POST', 419, 'hors test'],
]);

test('V4-02 — le middleware global ne change rien aux autres routes', function (string $mode) {
    v402Configurer($mode);
    config(['app.debug' => false]);
    $mesurer = function (): array {
        $vu = [];
        foreach ([['GET', '/'], ['GET', '/api/v1/auth/me'], ['POST', '/api/v1/auth/login'], ['GET', '/api/inconnue'],
            ['POST', '/api/internal/partners/v1/ping'], ['TRACE', '/api/internal/partners/v1/ping'],
            ['OPTIONS', '/api/internal/partners/v1/ping'], ['POST', '/api/internal/site-sync'],
            ['POST', '/api/internal/espace-apporteur'], ['POST', '/api/internal/espace-apporteur/v2/ping'],
            ['POST', '/api/internal/espace-apporteur/v1bis/ping'], ['GET', '/x/api/internal/espace-apporteur/v1/ping']] as [$methode, $chemin]) {
            $reponse = v402Appeler(['methode' => $methode, 'chemin' => $chemin]);
            $entetes = array_diff(array_keys($reponse->headers->all()), ['date']);
            sort($entetes);
            $vu["{$methode} {$chemin}"] = [$reponse->getStatusCode(), $reponse->getContent(), $entetes];
        }

        return $vu;
    };

    $avec = $mesurer();
    $this->withoutMiddleware(EspaceApporteurEteint::class);
    expect($avec)->toBe($mesurer())
        // Sans lui, le préfixe éteint répond bien autrement : la comparaison ci-dessus porte sur le bon middleware.
        ->and(v402Appeler(['methode' => 'TRACE'])->getStatusCode())->toBe(405);
})->with(['off', 'actif']);

test('V4-02 — la route de santé répond à une requête signée ; une autre route du préfixe reste 404', function () {
    v402Configurer();

    v402Appeler()->assertOk()->assertExactJson(['ok' => true]);
    v402Refuse(v402Appeler(['chemin' => '/api/internal/espace-apporteur/v1/inconnue']));
    v402Refuse(v402Appeler(['methode' => 'GET']));
});

test('V4-02 — signature fausse, absente, expirée ou kid inconnu : 404 vide', function (array $options) {
    v402Configurer();

    v402Refuse(v402Appeler($options));
})->with([
    'fausse' => [['signature' => str_repeat('0', 64)]],
    'absente' => [['signature' => null]],
    'expirée' => [['ts' => 1000000000]],
    'trop en avance' => [['ts' => 9999999999]],
    'kid inconnu' => [['kid' => 'k9']],
    'nonce hors format' => [['nonce' => 'pas-un-uuid']],
    'corps trop gros' => [['corps' => str_repeat('a', 65537)]],
]);

test('V4-02 — la fenêtre est de 300 s : juste au-delà, refus', function () {
    v402Configurer();

    v402Refuse(v402Appeler(['ts' => time() - 305]));
    v402Refuse(v402Appeler(['ts' => time() + 305]));
    v402Appeler(['ts' => time() - 290])->assertOk();
});

test('V4-02 — corps de 65 536 octets exactement : accepté', function () {
    v402Configurer();

    v402Appeler(['corps' => str_repeat('a', 65536)])->assertOk();
});

test('V4-02 — le corps exact est signé, ainsi que la méthode et le chemin', function () {
    v402Configurer();

    v402Refuse(v402Appeler(['corps' => '{"sonde": true}', 'signe' => V402_CORPS]));
    $ts = (string) time();
    $nonce = (string) Str::uuid();
    $ailleurs = hash_hmac('sha256', $ts . '.POST /api/internal/espace-apporteur/v1/autre.' . $nonce . '.' . V402_CORPS, v402Secret('k1'));
    v402Refuse(v402Appeler(['ts' => $ts, 'nonce' => $nonce, 'signature' => $ailleurs]));
    // Un paramètre d'URL n'est pas signé : refusé, même avec une signature exacte du chemin.
    $signature = hash_hmac('sha256', $ts . '.POST ' . V402_ROUTE . '.' . $nonce . '.' . V402_CORPS, v402Secret('k1'));
    v402Refuse(v402Appeler(['chemin' => V402_ROUTE . '?x=1', 'ts' => $ts, 'nonce' => $nonce, 'signature' => $signature]));
});

test('V4-02 — nonce déjà vu : 409, même avec l’autre clé ; un inconnu ne peut pas brûler un nonce', function () {
    v402Configurer();
    $nonce = (string) Str::uuid();

    v402Refuse(v402Appeler(['nonce' => $nonce, 'signature' => str_repeat('0', 64)]));
    v402Appeler(['nonce' => $nonce])->assertOk();
    v402Appeler(['nonce' => $nonce])->assertStatus(409);
    v402Appeler(['nonce' => strtoupper($nonce), 'kid' => 'k2'])->assertStatus(409);
});

test('V4-02 — un nonce reste en mémoire tant que son horodatage peut être accepté', function () {
    v402Configurer();
    // Horodatage en avance de 290 s : encore accepté 590 s plus tard, soit près de deux fenêtres.
    $o = ['ts' => time() + 290, 'nonce' => (string) Str::uuid()];
    v402Appeler($o)->assertOk();

    // Seule l'horloge de la mémoire avance : la signature, elle, reste dans la fenêtre.
    $this->travel(595)->seconds();
    v402Appeler($o)->assertStatus(409);
});

test('V4-02 — limiteur de débit indisponible : 503 vide, comme documenté', function () {
    v402Configurer();
    $panne = Mockery::mock(Repository::class);
    $panne->shouldReceive('get', 'add', 'increment', 'has')->andThrow(new RuntimeException('cache injoignable'));
    (fn () => $this->cache = $panne)->call(app(RateLimiter::class));

    $reponse = v402Appeler();
    expect($reponse->getStatusCode())->toBe(503)->and($reponse->getContent())->toBe('');

    v402Configurer('off');
    v402Refuse(v402Appeler());
});

test('V4-02 — au-delà de 600 requêtes par minute : 429, pas 503', function () {
    v402Configurer();
    app(RateLimiter::class)->increment(md5('espace-apporteur127.0.0.1'), 60, 600);

    v402Appeler()->assertStatus(429);
});

test('V4-02 — mémoire anti-rejeu indisponible : 503, jamais d’acceptation sans contrôle', function () {
    v402Configurer();
    config(['crm.ingest.replay_store' => 'magasin-absent']);

    v402Appeler()->assertStatus(503);
});

test('V4-02 — rotation : deux clés actives choisies par kid, pas davantage', function () {
    v402Configurer();
    v402Appeler(['kid' => 'k1'])->assertOk();
    v402Appeler(['kid' => 'k2'])->assertOk();
    v402Refuse(v402Appeler(['kid' => 'k1', 'secret' => v402Secret('k2')]));

    v402Configurer(secrets: 'k1:' . v402Secret('k1') . ',k2:' . v402Secret('k2') . ',k3:' . v402Secret('k3'));
    v402Refuse(v402Appeler());
});

test('V4-02 — clé d’essai acceptée en mode essai seulement', function () {
    v402Configurer('essai', kidEssai: 'k2');
    v402Appeler(['kid' => 'k2'])->assertOk();

    v402Configurer('actif', kidEssai: 'k2');
    v402Refuse(v402Appeler(['kid' => 'k2']));
    v402Appeler(['kid' => 'k1'])->assertOk();
});

test('V4-02 — kid_essai qui ne désigne aucune clé : configuration refusée, aucune clé acceptée', function (string $mode, string $kidEssai) {
    v402Configurer($mode, kidEssai: $kidEssai);

    $erreurs = v402Erreurs(function () {
        v402Refuse(v402Appeler(['kid' => 'k1']));
        v402Refuse(v402Appeler(['kid' => 'k2']));
    });
    expect($erreurs[0] ?? '')->toContain('CRM_ESPACE_APPORTEUR_KID_ESSAI');
})->with(['actif', 'essai'])->with(['K2', 'k3', 'k 2']);

test('V4-02 — comparaison en temps constant : passe par HmacSignature (hash_equals)', function () {
    $source = (string) file_get_contents(app_path('Http/Middleware/VerificateurCanalEspace.php'));

    expect($source)->toContain('HmacSignature::verify(')
        ->not->toMatch('/\$signature\s*[!=]==?\s*\$/');
});

test('V4-02 — clés absentes ou configuration fausse : fermé, jamais ouvert', function (string $mode, string $secrets) {
    v402Configurer($mode, str_replace('VALIDE', v402Secret('k1'), $secrets));

    v402Refuse(v402Appeler(['secret' => '']));
    v402Refuse(v402Appeler());
})->with([
    'aucune clé' => ['actif', ''],
    'secret vide' => ['actif', 'k1:'],
    'secret court' => ['actif', 'k1:abc'],
    'mode inconnu' => ['ouvert', 'k1:VALIDE'],
]);

test('V4-02 — le journal nomme ce canal et sa vraie conséquence, jamais le secret', function (string $mode, string $secrets, string $attendu) {
    v402Configurer($mode, $secrets);

    expect(v402Erreurs(fn () => v402Appeler()))->toBe(['canal espace apporteur fermé : ' . $attendu]);
})->with([
    'secret court' => ['actif', 'k1:abc', 'CRM_ESPACE_APPORTEUR_ENTRANT_SECRETS — entrée n°1 : secret trop court (32 octets au moins)'],
    'mode inconnu' => ['Off', '', 'CRM_ESPACE_APPORTEUR_MODE — mode inconnu ; attendu : off, essai ou actif'],
]);

test('V4-02 — paire écrite à l’envers (secret:kid) : refusée, et le journal ne cite aucune moitié', function (string $secrets, string $attendu) {
    // 32 caractères hexadécimaux : la valeur a aussi la forme d'un identifiant valide.
    $secret = substr(v402Secret('envers'), 0, 32);
    v402Configurer(secrets: str_replace('SECRET', $secret, $secrets));

    $journal = '';
    Log::listen(function ($m) use (&$journal) {
        $journal .= $m->message . json_encode($m->context) . "\n";
    });
    v402Refuse(v402Appeler(['kid' => $secret, 'secret' => 'k1']));

    expect($journal)->toContain($attendu)->not->toContain($secret);
})->with([
    'trop court' => ['SECRET:k1', 'entrée n°1 : secret trop court'],
    'seconde entrée' => ['k1:' . hash('sha256', 'v402-k1') . ',SECRET:k2', 'entrée n°2 : secret trop court'],
    'trop pauvre' => ['SECRET:' . str_repeat('ab', 20), 'entrée n°1 : secret trop pauvre'],
    'préfixe de développement' => ['SECRET:dev-' . hash('sha256', 'v402-dev'), 'entrée n°1 : secret au préfixe de développement'],
    'en double' => ['SECRET:' . hash('sha256', 'v402-a') . ',SECRET:' . hash('sha256', 'v402-b'), 'entrée n°2 : identifiant en double'],
]);

test('V4-02 — le même secret sous deux kid : refusé, la clé d’essai ne passe pas sous un autre nom', function (string $mode) {
    v402Configurer($mode, 'k1:' . v402Secret('k1') . ',essai:' . v402Secret('k1'), 'essai');

    $erreurs = v402Erreurs(fn () => v402Refuse(v402Appeler()));
    expect($erreurs)->toBe(['canal espace apporteur fermé : CRM_ESPACE_APPORTEUR_ENTRANT_SECRETS — même secret sous deux identifiants']);
})->with(['actif', 'essai']);

test('V4-02 — jamais les clés d’un autre canal, même recopiée sous une autre écriture', function (Closure $ecrire) {
    v402Configurer();
    v402Appeler()->assertOk();
    config(['crm.collecte.hmac_secret' => $ecrire(v402Secret('k1'))]);

    v402Refuse(v402Appeler());
})->with([
    'majuscules' => [fn (string $s) => strtoupper($s)],
    'base64' => [fn (string $s) => 'base64:' . base64_encode($s)],
    'base64 sans remplissage' => [fn (string $s) => rtrim(base64_encode($s), '=')],
]);

test('V4-02 — jamais les clés d’un autre canal, même rangée dans un tableau', function (string $reglage, string|array $valeur) {
    $secret = v402Secret('partage');
    v402Configurer(secrets: 'k1:' . $secret);
    v402Appeler(['secret' => $secret])->assertOk();
    config([$reglage => is_array($valeur) ? ['source' => $secret] : str_replace('SECRET', $secret, $valeur)]);

    v402Refuse(v402Appeler(['secret' => $secret]));
})->with([
    'site' => ['crm.ingest.hmac_secret', 'SECRET'],
    'collecte' => ['crm.collecte.hmac_secret', 'SECRET'],
    'partners entrant' => ['crm.partners.entrant_secrets', 'p1:SECRET'],
    'partners sortant' => ['crm.partners.sortant_secrets', 'p1:SECRET'],
    'partners api3' => ['crm.partners.api3_tokens', 'p1:SECRET'],
    'workers' => ['services.worker_internal.hmac_secret', 'SECRET'],
    'usine' => ['usine.secret', 'SECRET'],
    'serveur d’envoi (tableau)' => ['envoi.serveur.secrets', []],
    'webhook courriel' => ['mail.webhooks.zeptomail_token', 'SECRET'],
    'clé de l’application' => ['app.key', 'SECRET'],
    'canal futur, inconnu de ce code' => ['canal_futur.cles', []],
]);

test('V4-02 — un autre canal au secret différent ne ferme pas celui-ci, et sa clé ne l’ouvre pas', function () {
    v402Configurer();
    config(['crm.collecte.hmac_secret' => v402Secret('collecte')]);

    v402Appeler()->assertOk();
    v402Refuse(v402Appeler(['secret' => v402Secret('collecte')]));
});

test('V4-02 — refus comptés par motif, sans donnée personnelle, et jamais en mode off', function () {
    v402Configurer('off');
    v402Appeler(['signature' => null]);
    expect(CompteurRefusCanal::lire(['espace-apporteur'])['total'])->toBe(0);

    v402Configurer();
    $journal = [];
    Log::listen(function ($m) use (&$journal) {
        $journal[] = $m->message . ' ' . json_encode($m->context);
    });
    v402Appeler(['signature' => str_repeat('0', 64)]);
    v402Appeler(['ts' => time() - 999]);
    $nonce = (string) Str::uuid();
    v402Appeler(['nonce' => $nonce]);
    v402Appeler(['nonce' => $nonce]);

    $lu = CompteurRefusCanal::lire(['espace-apporteur']);
    expect($lu['par_motif']['bad_signature'])->toBe(1)
        ->and($lu['par_motif']['stale_signature'])->toBe(2)
        ->and(implode("\n", $journal))->not->toContain('127.0.0.1')->not->toContain('sonde');
});

// ── Finitions du canal ──────────────────────────────────────────────────────

test('V4-02 — taille annoncée non numérique ou trop grande : 404 vide avant toute suite', function (string $annonce) {
    v402Configurer();

    v402Refuse(v402Appeler(['serveur' => ['CONTENT_LENGTH' => $annonce]]));
    expect(CompteurRefusCanal::lire(['espace-apporteur'])['total'])->toBe(0);
})->with(['trop grande' => '65537', 'non numérique' => 'abc', 'négative' => '-1', 'énorme' => (string) PHP_INT_MAX]);

test('V4-02 — taille annoncée de 65 536 : acceptée', function () {
    v402Configurer();

    v402Appeler(['serveur' => ['CONTENT_LENGTH' => '65536']])->assertOk();
});

test('V4-02 — configuration fausse : une seule ligne d’erreur par tranche de 300 s', function (string $mode, string $secrets) {
    v402Configurer($mode, $secrets);
    $trois = fn () => collect(range(1, 3))->each(fn () => v402Refuse(v402Appeler()));

    expect(v402Erreurs($trois))->toHaveCount(1);
    $this->travel(301)->seconds();
    expect(v402Erreurs($trois))->toHaveCount(1);
})->with(['clé fausse' => ['actif', 'k1:abc'], 'mode mal écrit' => ['Off', '']]);

test('V4-02 — mémoire du journal en panne : la ligne d’erreur est écrite quand même', function (string $mode) {
    v402Configurer($mode, 'k1:abc');
    config(['crm.ingest.replay_store' => 'magasin-absent']);

    // En mode ouvert, le limiteur garde sa mémoire : seule celle du canal manque.
    expect(v402Erreurs(fn () => v402Refuse(v402Appeler())))->toHaveCount(1);
})->with(['actif', 'Off']);

test('V4-02 — ouvert : sans authentification, toujours le même 404 vide', function (array $options) {
    v402Configurer();
    config(['app.debug' => false, 'sanctum.stateful' => ['console.example.test'], 'cors.allowed_origins' => ['https://console.example.test']]);
    app()->instance('env', 'production');

    try {
        $reponse = v402Appeler($options);
    } finally {
        app()->instance('env', 'testing');
    }

    v402Refuse($reponse);
    $reponse->assertHeaderMissing('Allow')->assertHeaderMissing('Access-Control-Allow-Origin')
        ->assertHeaderMissing('Set-Cookie')->assertHeaderMissing('X-RateLimit-Limit');
})->with([
    'méthode inconnue' => [['methode' => 'INVENTEE']],
    'méthode remplacée' => [['serveur' => ['HTTP_X_HTTP_METHOD_OVERRIDE' => 'INVENTEE']]],
    'trace' => [['methode' => 'TRACE']],
    'pré-vol' => [['methode' => 'OPTIONS', 'serveur' => ['HTTP_ORIGIN' => 'https://console.example.test', 'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST']]],
    'origine de la console' => [['serveur' => ['HTTP_ORIGIN' => 'https://console.example.test']]],
    'signature fausse avec origine' => [['signature' => 'x', 'serveur' => ['HTTP_ORIGIN' => 'https://console.example.test']]],
    'corps trop grand' => [['serveur' => ['CONTENT_LENGTH' => '999999999']]],
]);

test('V4-02 — ouvert : 429 et 503 restent, sans en-tête de limite', function (string $cas, int $statut) {
    v402Configurer();
    if ($cas === 'débit') {
        app(RateLimiter::class)->increment(md5('espace-apporteur127.0.0.1'), 60, 600);
    } else {
        config(['crm.ingest.replay_store' => 'magasin-absent']);
    }

    $reponse = v402Appeler();

    $reponse->assertStatus($statut)->assertHeaderMissing('X-RateLimit-Limit')
        ->assertHeaderMissing('X-RateLimit-Remaining')->assertHeaderMissing('X-RateLimit-Reset');
    if ($statut === 429) {
        $reponse->assertHeader('Retry-After');
    }
})->with([['débit', 429], ['mémoire', 503]]);

test('V4-02 — ouvert : une requête authentifiée garde sa réponse', function () {
    v402Configurer();
    $nonce = (string) Str::uuid();

    v402Appeler(['nonce' => $nonce])->assertOk();
    v402Appeler(['nonce' => $nonce])->assertStatus(409);
});

test('V4-03 — le verrou du débit dure plus que le délai SQL d’une requête (3 s)', function () {
    v402Configurer();
    $pris = null;

    DebitEspace::attente(function () use (&$pris): int {
        $this->travel(6)->seconds();
        $pris = Cache::store('array')->getStore()->lock('canal-espace:debit-annuaire:verrou', 1)->get();

        return 0;
    });

    expect($pris)->toBeFalse();
});

function v402Vide503(TestResponse $reponse): void
{
    expect($reponse->getStatusCode())->toBe(503)
        ->and($reponse->getContent())->toBe('');
}

test('V4-02 — ouvert : connexion SQL en échec, même 503 vide, requête signée ou non', function () {
    v402Configurer();
    config(['app.debug' => false]);
    $defaut = (string) config('database.default');
    config([
        'database.connections.panne' => ['port' => 1] + (array) config("database.connections.{$defaut}"),
        'database.default' => 'panne',
    ]);

    try {
        $signee = v402Appeler();
        $anonyme = v402Appeler(['signature' => null]);
    } finally {
        config(['database.default' => $defaut]);
        DB::purge('panne');
    }

    v402Vide503($signee);
    v402Vide503($anonyme);
});

test('V4-02 — ouvert : maintenance = 503 vide, requête signée ou non', function () {
    v402Configurer();
    $maintenance = Mockery::mock(MaintenanceMode::class);
    $maintenance->shouldReceive('active')->andReturn(true);
    $maintenance->shouldReceive('data')->andReturn([]);
    app()->instance(MaintenanceMode::class, $maintenance);

    v402Vide503(v402Appeler());
    v402Vide503(v402Appeler(['signature' => null]));
});

test('V4-02 — sans authentification : mêmes en-têtes, canal fermé ou ouvert', function (array $options) {
    $mesurer = function (string $mode) use ($options): array {
        v402Configurer($mode);
        $reponse = v402Appeler($options);
        $entetes = $reponse->headers->all();
        unset($entetes['date']);
        ksort($entetes);

        return [$reponse->getStatusCode(), $reponse->getContent(), $entetes];
    };

    expect($mesurer('actif'))->toBe($mesurer('off'));
})->with([
    'signature absente' => [['signature' => null]],
    'signature fausse' => [['signature' => str_repeat('0', 64)]],
    'autre méthode, sans signature' => [['methode' => 'GET', 'signature' => null]],
    'chemin inconnu, sans signature' => [['chemin' => '/api/internal/espace-apporteur/v1/inconnue', 'signature' => null]],
    'taille annoncée trop grande' => [['serveur' => ['CONTENT_LENGTH' => '999999999']]],
]);

/** La réponse de la suite, vue à travers le seul middleware du préfixe. */
function v402Traverser(Response $suite, bool $authentifiee): Response
{
    return (new EspaceApporteurEteint)->handle(
        Request::create(V402_ROUTE, 'POST'),
        function (Request $requete) use ($suite, $authentifiee): Response {
            if ($authentifiee) {
                $requete->attributes->set(EspaceApporteurEteint::AUTHENTIFIEE, true);
            }

            return $suite;
        },
    );
}

test('V4-02 — ouvert : une requête authentifiée garde ses 200, 422 et son 503 « indisponible »', function (int $statut, array $corps) {
    v402Configurer();
    $suite = new JsonResponse($corps, $statut);

    expect(v402Traverser($suite, true))->toBe($suite);
})->with([
    '200' => [200, ['ok' => true]],
    '422' => [422, ['erreur' => 'corps_invalide']],
    '503 indisponible' => [503, ['erreur' => 'indisponible']],
]);

test('V4-02 — ouvert : tout autre 5xx devient un 503 vide', function (int $statut, bool $authentifiee) {
    v402Configurer();

    $reponse = v402Traverser(new JsonResponse(['message' => 'Server Error'], $statut), $authentifiee);

    expect($reponse->getStatusCode())->toBe(503)->and($reponse->getContent())->toBe('');
})->with([500, 502, 503, 504])->with(['anonyme' => false, 'authentifiée' => true]);
