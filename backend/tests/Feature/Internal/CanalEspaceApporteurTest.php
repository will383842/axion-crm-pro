<?php

/**
 * V4-02 — canal signé « espace apporteur », ÉTEINT par défaut. Un test par règle.
 *
 * Secrets : valeurs de FIXTURE calculées, sans aucune valeur réelle (dépôt public).
 */

use App\Support\CompteurRefusCanal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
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
 * signe (corps signé), signature (null = en-tête absent).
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

    return test()->call($methode, $chemin, [], [], [], $serveur, $corps);
}

function v402Refuse(TestResponse $reponse): void
{
    expect($reponse->getStatusCode())->toBe(404)
        ->and($reponse->getContent())->toBe('');
}

test('V4-02 — éteint par défaut : le réglage vaut « off »', function () {
    expect(config('crm.espace_apporteur.mode'))->toBe('off');
});

test('V4-02 — mode off : 404 vide sur toute route et toute méthode du préfixe, même bien signée', function () {
    v402Configurer('off');

    v402Refuse(v402Appeler());
    v402Refuse(v402Appeler(['chemin' => '/api/internal/espace-apporteur/v1/inconnue']));
    v402Refuse(v402Appeler(['chemin' => '/api/internal/espace-apporteur/v1']));
    foreach (['GET', 'PUT', 'DELETE'] as $methode) {
        v402Refuse(v402Appeler(['methode' => $methode]));
    }
    v402Appeler()->assertHeaderMissing('X-RateLimit-Limit');
});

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

test('V4-02 — jamais les clés d’un autre canal, ni ses en-têtes', function (string $reglage, string $valeur) {
    $secret = v402Secret('partage');
    v402Configurer(secrets: 'k1:' . $secret);
    config([$reglage => str_replace('SECRET', $secret, $valeur)]);

    v402Refuse(v402Appeler(['secret' => $secret]));
})->with([
    'site' => ['crm.ingest.hmac_secret', 'SECRET'],
    'collecte' => ['crm.collecte.hmac_secret', 'SECRET'],
    'partners entrant' => ['crm.partners.entrant_secrets', 'p1:SECRET'],
    'partners sortant' => ['crm.partners.sortant_secrets', 'p1:SECRET'],
]);

test('V4-02 — la clé d’un autre canal, non recopiée ici, est refusée', function () {
    v402Configurer();
    config(['crm.collecte.hmac_secret' => v402Secret('collecte')]);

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
