<?php

/**
 * Une mise en ligne recrée le conteneur `horizon`. Sans `stop_grace_period`, Docker le tue au bout de 10 secondes, et le travail coupé ne
 * repart qu'après `retry_after` (31 minutes).
 */

use Illuminate\Contracts\Queue\ShouldQueue;
use Symfony\Component\Yaml\Yaml;

/** @return array<string, mixed> le service `horizon` de ce fichier Compose */
function harService(string $fichier): array
{
    // `!override`, `!reset` : balises propres à Compose, inconnues de l'analyseur.
    return Yaml::parseFile(dirname(__DIR__, 4) . '/' . $fichier, Yaml::PARSE_CUSTOM_TAGS)['services']['horizon'] ?? [];
}

function harDelai(): int
{
    $delai = (string) (harService('docker-compose.yml')['stop_grace_period'] ?? '10s'); // le défaut de Docker
    expect($delai)->toMatch('/^\d+s$/');

    return (int) $delai;
}

test('Docker laisse à Horizon le temps du plus long superviseur, plus une marge', function () {
    $delais = array_column((array) config('horizon.defaults'), 'timeout');
    expect(count($delais))->toBeGreaterThanOrEqual(4);

    // Horizon attend lui-même ses processus jusqu'au plus long de ces délais, puis sort : au-delà, attendre ne sert à rien.
    expect(harDelai())->toBeGreaterThanOrEqual(max($delais) + 30)->toBeLessThanOrEqual(max($delais) + 60)
        ->and(config('horizon.fast_termination'))->toBeFalse();
});

test('chaque travail en file tient dans ce délai, sauf celui qui est connu', function () {
    $depassent = [];
    $vus = 0;
    foreach ((array) glob(app_path('Jobs') . '/*.php') as $fichier) {
        $reflet = new ReflectionClass('App\\Jobs\\' . basename((string) $fichier, '.php'));
        if (! $reflet->implementsInterface(ShouldQueue::class)) {
            continue;
        }
        $vus++;
        if ((int) ($reflet->getDefaultProperties()['timeout'] ?? 0) >= harDelai()) {
            $depassent[] = $reflet->getShortName();
        }
    }

    // Collecte de zone, 1 800 s : Horizon n'attend que 900 s, un délai Docker plus long n'y changerait rien. Aucun envoi.
    expect($vus)->toBeGreaterThanOrEqual(10)->and($depassent)->toBe(['LaunchZoneScrapingJob']);
});

test('aucune surcouche ne raccourcit ce délai', function (string $fichier) {
    expect(harService($fichier))->not->toHaveKey('stop_grace_period');
})->with(['docker-compose.prod.yml', 'docker-compose.staging.yml', 'docker-compose.local.yml', 'docker-compose.test.yml']);
