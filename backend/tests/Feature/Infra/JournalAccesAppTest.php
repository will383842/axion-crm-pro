<?php

/**
 * GARDE — le journal d'accès du conteneur `app` (`frontend/Caddyfile.app`) garde son filtre.
 * Elle lit la configuration ; la CI valide sa syntaxe avec `caddy validate`.
 */

use Tests\TestCase;

uses(TestCase::class);

const JAAP_FILTRE = [
    'log { output stdout format filter { wrap console fields {',
    'request>uri query { delete token delete email delete q }',
    'request>headers>Referer delete',
    'resp_headers>Location query { delete token delete email delete q }',
];

function jaapCaddyfile(): string
{
    return (string) file_get_contents((realpath(base_path('..')) ?: base_path('..')) . '/frontend/Caddyfile.app');
}

/** @return list<string> ce qui manque au filtre ; les commentaires ne comptent pas */
function jaapManques(string $source): array
{
    $code = trim((string) preg_replace(['/^\s*#.*$/m', '/\s+/'], ['', ' '], $source));
    $manques = array_values(array_filter(JAAP_FILTRE, fn (string $attendu) => ! str_contains($code, $attendu)));
    // Un second journal échapperait au filtre.
    if (preg_match_all('/(?<!\S)log(?= )/', $code) !== 1) {
        $manques[] = 'un seul bloc log';
    }

    return $manques;
}

test('le journal d accès de l application porte son filtre complet', function () {
    expect(jaapManques(jaapCaddyfile()))->toBe([]);
});

test('TÉMOIN : la garde rougit si une partie du filtre disparaît, est commentée, ou si un second journal arrive', function () {
    $source = jaapCaddyfile();
    foreach (['format filter {', 'wrap console', 'request>uri query {', 'request>headers>Referer delete', 'resp_headers>Location query {', 'delete token', 'delete email', 'delete q'] as $ligne) {
        expect($source)->toContain($ligne)
            ->and(jaapManques(str_replace($ligne, '# ' . $ligne, $source)))->not->toBe([]);
    }
    expect(jaapManques($source . "\n:5174 {\n    log {\n        format console\n    }\n}\n"))->toContain('un seul bloc log');
});
