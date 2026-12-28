<?php

use App\Support\PrefixeIp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/** Clé d'adresse des limiteurs : IPv6 par préfixe /64, IPv4 telle quelle. Adresses de documentation seulement. */
function calDepuis(string $ip): Request
{
    return Request::create('/x', 'POST', server: ['REMOTE_ADDR' => $ip]);
}

test('PrefixeIp : IPv6 ramenée au /64, le reste inchangé', function (?string $ip, ?string $attendu) {
    expect(PrefixeIp::de($ip))->toBe($attendu);
})->with([
    ['2001:db8:1:2:aaaa::1', '2001:db8:1:2::/64'],
    ['2001:0DB8:1:2:ffff:ffff:ffff:ffff', '2001:db8:1:2::/64'],
    ['2001:db8:1:3::1', '2001:db8:1:3::/64'],
    ['192.0.2.10', '192.0.2.10'],
    ['::ffff:192.0.2.10', '192.0.2.10'],
    ['illisible', 'illisible'],
    ['', ''],
    [null, null],
]);

test('limiteurs nommés par adresse : même /64 même clé, autre /64 autre clé', function (string $nom) {
    config(['crm.partners.mode' => 'actif', 'crm.espace_apporteur.mode' => 'actif']);
    $cle = fn (string $ip): mixed => RateLimiter::limiter($nom)(calDepuis($ip))->key;

    expect($cle('2001:db8:1:2::1'))->toBe($cle('2001:db8:1:2:ffff::9'))
        ->not->toBe($cle('2001:db8:1:3::1'))
        ->and($cle('192.0.2.10'))->toBe('192.0.2.10');
})->with(['login', 'magic-link', 'internal', 'partners', 'espace-apporteur']);

test('demandes par courriel : le même /64 partage la limite, un autre /64 a la sienne', function (string $route, int $limite) {
    $demander = fn (string $ip, int $n) => $this->withServerVariables(['REMOTE_ADDR' => $ip])
        ->postJson('/api/v1/auth/' . $route, ['email' => "cal{$n}@exemple.test"])->getStatusCode();
    // Le limiteur de route est écarté : seul le compteur du contrôleur est mesuré.
    $this->withoutMiddleware(ThrottleRequests::class);

    foreach (range(1, $limite) as $n) {
        expect($demander("2001:db8:1:2::{$n}", $n))->toBe(200);
    }
    expect($demander('2001:db8:1:2:ffff::1', 90))->toBe(422)
        ->and($demander('2001:db8:1:3::1', 91))->toBe(200);
})->with([['magic-link', 3], ['password/forgot', 5]]);

test('connexion : le compteur adresse et courriel suit le /64', function () {
    $this->withoutMiddleware(ThrottleRequests::class);
    foreach (['2001:db8:1:2::1', '2001:db8:1:2:ffff::1', '2001:db8:1:3::1'] as $ip) {
        $this->withServerVariables(['REMOTE_ADDR' => $ip])->withHeader('Origin', 'http://localhost')
            ->postJson('/api/v1/auth/login', ['email' => 'cal@exemple.test', 'password' => 'MotDePasseFictif12345!'])->assertClientError();
    }

    expect(RateLimiter::attempts('login:2001:db8:1:2::/64:cal@exemple.test'))->toBe(2)
        ->and(RateLimiter::attempts('login:2001:db8:1:3::/64:cal@exemple.test'))->toBe(1);
});
