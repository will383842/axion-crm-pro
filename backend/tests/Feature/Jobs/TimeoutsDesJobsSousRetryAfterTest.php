<?php

/**
 * CHAQUE JOB FINIT AVANT QUE LA FILE LE CROIE PERDU (relecture R1 de la
 * PR #255, 2026-09-29).
 *
 * Laravel relance une tâche dont il n'a pas de nouvelles après `retry_after`
 * secondes (connexion `redis`, `config/queue.php`). Un job dont le
 * `$timeout` atteint ou dépasse cette valeur tourne donc EN DOUBLE, puis en
 * triple, tant que la première copie n'a pas fini. `VerifierEffacementRgpd`
 * était à 1 800 s : jusqu'à trois preuves simultanées sur 4,3 M de fiches.
 *
 * La garde lit chaque job de `app/Jobs` (catalogue, jamais une liste à la
 * main) et exige `$timeout < retry_after` de SA connexion — celle de
 * production (`redis`) quand le job n'en nomme pas.
 *
 * 24/12/2026 : les quatre jobs tolérés jusque-là (`EnrichCompanyJob`,
 * `LaunchCampaignJob`, `LaunchZoneScrapingJob`, `RefreshAudienceChunkJob`) sont
 * rentrés dans la règle, `retry_after` étant passé au-dessus du plus long. Plus
 * aucune exception. Un job sans `$timeout` suit celui de son superviseur
 * Horizon : il est contrôlé aussi.
 */

use Illuminate\Contracts\Queue\ShouldQueue;
use Tests\TestCase;

uses(TestCase::class);

test('R1 — le timeout de chaque job est sous le retry_after de sa connexion', function () {
    $jobs = [];
    foreach ((array) glob(app_path('Jobs') . '/*.php') as $fichier) {
        $classe = 'App\\Jobs\\' . basename((string) $fichier, '.php');
        if (! class_exists($classe)) {
            continue;
        }
        $reflet = new ReflectionClass($classe);
        if ($reflet->isAbstract() || ! $reflet->implementsInterface(ShouldQueue::class)) {
            continue;
        }
        $jobs[$classe] = $reflet->getDefaultProperties();
    }
    // TÉMOIN DE COUVERTURE : le balayage voit bien les jobs.
    expect(count($jobs))->toBeGreaterThanOrEqual(7)
        ->and($jobs)->toHaveKey('App\\Jobs\\VerifierEffacementRgpd');

    $fautifs = [];
    foreach ($jobs as $classe => $defauts) {
        $timeout = $defauts['timeout'] ?? null;
        if (! is_int($timeout)) {
            continue; // pas de timeout propre : celui du worker s'applique
        }
        $connexion = is_string($defauts['connection'] ?? null) ? $defauts['connection'] : 'redis';
        $retryAfter = (int) config("queue.connections.{$connexion}.retry_after", 0);
        expect($retryAfter)->toBeGreaterThan(0);

        if ($timeout < $retryAfter) {
            continue;
        }
        $fautifs[] = "{$classe} (timeout {$timeout} >= retry_after {$retryAfter} de « {$connexion} »)";
    }

    expect($fautifs)->toBe([]);
});

test('le délai de chaque superviseur Horizon est sous le retry_after de sa connexion', function () {
    $superviseurs = (array) config('horizon.defaults');
    expect(count($superviseurs))->toBeGreaterThanOrEqual(4);
    foreach ($superviseurs as $nom => $s) {
        expect((int) $s['timeout'])->toBeGreaterThan(0)
            ->toBeLessThan((int) config("queue.connections.{$s['connection']}.retry_after"), (string) $nom);
    }
});
