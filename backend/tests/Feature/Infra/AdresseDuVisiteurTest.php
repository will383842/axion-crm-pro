<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

uses(TestCase::class);

/**
 * L'adresse du visiteur, de Caddy à Laravel.
 *
 * Caddy calcule `{client_ip}` (`trusted_proxies` + `client_ip_headers`) et le transmet dans `REMOTE_ADDR` par
 * chaque transport FastCGI. Laravel lit donc l'adresse, le schéma et l'hôte dans les variables FastCGI.
 */

/** @return list<string> le contenu de chaque bloc `transport fastcgi { … }`, commentaires retirés */
function advTransports(string $caddyfile): array
{
    $lignes = array_filter(preg_split('/\R/', $caddyfile) ?: [], fn (string $l): bool => ! str_starts_with(ltrim($l), '#'));
    preg_match_all('/transport\s+fastcgi\b\s*(\{[^{}]*(?:\{[a-z_.]+\}[^{}]*)*\})?/', implode("\n", $lignes), $m);

    return $m[0];
}

function advLire(string $fichier): string
{
    return (string) file_get_contents(base_path('../infra/caddy/' . $fichier));
}

test('chaque transport FastCGI transmet l adresse calculée par Caddy', function (string $fichier, int $minimum) {
    $transports = advTransports(advLire($fichier));

    expect(count($transports))->toBeGreaterThanOrEqual($minimum);
    foreach ($transports as $bloc) {
        expect(preg_match_all('/^\s*env\s+REMOTE_ADDR\s+\{client_ip\}\s*$/m', $bloc))->toBe(1, "Bloc sans adresse du visiteur dans {$fichier} : {$bloc}");
    }
})->with([['Caddyfile', 7], ['Caddyfile.verif', 1]]);

test('témoin : un transport sans la ligne, ou sans bloc, est bien vu', function () {
    expect(advTransports("transport fastcgi {\n split .php\n}\n# transport fastcgi {\n"))->toHaveCount(1)
        ->and(advTransports("transport fastcgi {\n split .php\n}")[0])->not->toContain('REMOTE_ADDR')
        ->and(advTransports("reverse_proxy api:9000 {\n transport fastcgi\n}"))->toHaveCount(1);
});

test('Caddy ne lit l adresse du visiteur que dans les en-têtes prévus, venant d un relais déclaré', function () {
    expect(advLire('Caddyfile'))->toMatch('/^\s*trusted_proxies static private_ranges [0-9a-f.:\/ ]+$/m')
        ->toMatch('/^\s*client_ip_headers CF-Connecting-IP X-Forwarded-For\s*$/m');
});

test('Laravel : adresse, schéma et hôte viennent des variables FastCGI, les en-têtes n y changent rien', function () {
    Route::get('/_sonde-adresse', fn (Request $r) => response()->json([
        'ip' => $r->ip(), 'https' => $r->isSecure(), 'hote' => $r->getSchemeAndHttpHost(), 'url' => url('/x'),
    ]));

    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.10', 'HTTPS' => 'on', 'SERVER_PORT' => '443', 'HTTP_HOST' => 'crm.example.test'])
        ->get('https://crm.example.test/_sonde-adresse', [
            'X-Forwarded-For' => '192.0.2.99', 'X-Real-IP' => '192.0.2.98', 'CF-Connecting-IP' => '192.0.2.97',
            'X-Forwarded-Proto' => 'http', 'X-Forwarded-Host' => 'autre.example.test', 'X-Forwarded-Port' => '8080',
        ])
        ->assertExactJson([
            'ip' => '192.0.2.10', 'https' => true, 'hote' => 'https://crm.example.test', 'url' => 'https://crm.example.test/x',
        ]);
});
