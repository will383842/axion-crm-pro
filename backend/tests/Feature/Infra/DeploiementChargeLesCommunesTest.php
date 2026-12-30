<?php

/**
 * LE DÉPLOIEMENT CHARGE LE RÉFÉRENTIEL DES COMMUNES, juste après les migrations, puis en
 * écrit l'état au journal (preuve du chargement). En préproduction aussi.
 *
 * Sans lui, le critère « dans un rayon de … km » est refusé. Un échec est DIT mais n'arrête
 * jamais la mise en ligne. Le bloc du workflow est JOUÉ ici, avec un faux `docker`.
 */

use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

uses(TestCase::class);

function deplCommunesScript(): string
{
    foreach (Yaml::parseFile(dirname(__DIR__, 4) . '/.github/workflows/deploy-direct-ssh.yml')['jobs']['deploy']['steps'] as $etape) {
        if (str_contains($etape['run'] ?? '', "'bash -s'")) {
            return $etape['run'];
        }
    }
    test()->fail('Étape SSH introuvable.');
}

/** Joue le bloc des migrations, chargement compris. @return array{code: ?int, sortie: string, appels: list<string>} */
function deplCommunesJouer(string $docker, string $sauter = 'false'): array
{
    $script = deplCommunesScript();
    $debut = strpos($script, 'if [ "$SKIP_MIGRATE" != "true" ]; then');
    $fin = strpos($script, 'echo "::group::php artisan crm:cache:vider-au-deploiement"');
    expect($debut)->toBeInt()->and($fin)->toBeGreaterThan($debut);

    return deplCommunesLancer(substr($script, $debut, $fin - $debut), $docker, $sauter);
}

/** @return array{code: ?int, sortie: string, appels: list<string>} */
function deplCommunesLancer(string $bloc, string $docker, string $sauter = 'false'): array
{
    $dossier = sys_get_temp_dir() . '/depl-communes-' . bin2hex(random_bytes(6));
    mkdir($dossier, 0700);
    file_put_contents($dossier . '/docker', "#!/bin/bash\nprintf '%s\\n' \"\$*\" >> '{$dossier}/appels'\n{$docker}\n");
    chmod($dossier . '/docker', 0700);
    $p = new Process(
        ['bash', '-s'],
        $dossier,
        ['PATH' => $dossier . ':' . getenv('PATH'), 'SKIP_MIGRATE' => $sauter],
        "set -euo pipefail\n{$bloc}\necho FIN\n",
    );
    $p->run();
    $appels = is_file($dossier . '/appels') ? explode("\n", trim((string) file_get_contents($dossier . '/appels'))) : [];
    array_map(unlink(...), array_filter([$dossier . '/docker', $dossier . '/appels'], is_file(...)));
    rmdir($dossier);

    return ['code' => $p->getExitCode(), 'sortie' => $p->getOutput() . $p->getErrorOutput(), 'appels' => $appels];
}

/** Joue le bloc des migrations de la préproduction. @return array{code: ?int, sortie: string, appels: list<string>} */
function deplCommunesPreprod(string $docker): array
{
    $script = '';
    foreach (Yaml::parseFile(dirname(__DIR__, 4) . '/.github/workflows/deploy-staging.yml')['jobs']['deploy-staging']['steps'] as $etape) {
        if (str_contains($etape['run'] ?? '', "'bash -s'")) {
            $script = $etape['run'];
        }
    }
    $debut = strpos($script, 'echo "::group::migrations"');
    $fin = strpos($script, 'echo "::group::vérifications"');
    expect($debut)->toBeInt()->and($fin)->toBeGreaterThan($debut);

    return deplCommunesLancer(substr($script, $debut, $fin - $debut), $docker);
}

test('les communes sont chargées une fois, juste après les migrations', function () {
    $r = deplCommunesJouer('exit 0');

    expect($r['code'])->toBe(0)->and($r['appels'])->toHaveCount(3)
        ->and($r['appels'][0])->toContain('artisan migrate --force')
        ->and($r['appels'][1])->toContain('artisan crm:communes:charger')
        ->and($r['appels'][2])->toContain('artisan crm:communes:etat')
        ->and($r['sortie'])->toContain('FIN')->not->toContain('::warning::');
});

test('un chargement en échec est dit et n’arrête pas la mise en ligne', function () {
    $r = deplCommunesJouer('case "$*" in *communes*) exit 1;; esac');

    expect($r['code'])->toBe(0)->and($r['sortie'])->toContain('FIN')->toContain('::warning::')->toContain('crm:communes:charger');
});

test('un état en échec est dit et n’arrête pas la mise en ligne', function () {
    $r = deplCommunesJouer('case "$*" in *communes:etat*) exit 1;; esac');

    expect($r['code'])->toBe(0)->and($r['sortie'])->toContain('FIN')->toContain('::warning::')->toContain('crm:communes:etat');
});

test('en préproduction aussi : chargées puis dites, après les migrations', function () {
    $r = deplCommunesPreprod('exit 0');

    expect($r['code'])->toBe(0)->and($r['appels'])->toHaveCount(3)
        ->and($r['appels'][0])->toContain('artisan migrate --force')
        ->and($r['appels'][1])->toContain('axion-crm-staging-api php artisan crm:communes:charger')
        ->and($r['appels'][2])->toContain('axion-crm-staging-api php artisan crm:communes:etat')
        ->and($r['sortie'])->not->toContain('::warning::');
});

test('en préproduction, un échec sur les communes est dit sans rien arrêter', function () {
    $r = deplCommunesPreprod('case "$*" in *communes*) exit 1;; esac');

    expect($r['code'])->toBe(0)->and($r['appels'])->toHaveCount(3)->and($r['sortie'])->toContain('FIN')->toContain('::warning::');
});

test('une migration en échec arrête toujours tout, et rien n’est chargé', function () {
    $r = deplCommunesJouer('case "$*" in *migrate*) exit 1;; esac');

    expect($r['code'])->not->toBe(0)->and($r['sortie'])->not->toContain('FIN')
        ->and(implode("\n", $r['appels']))->not->toContain('communes');
});

test('un échec de la base est dit sans détail technique ni donnée', function () {
    // Une table absente : la commande rend un échec propre, jamais la requête ni ses valeurs.
    config()->set('database.connections.pgsql.search_path', 'information_schema');
    DB::purge('pgsql');
    try {
        $this->artisan('crm:communes:charger', ['--fichier' => base_path('tests/fixtures/communes-essai.json')])
            ->expectsOutputToContain('Rien n\'a été chargé')
            ->doesntExpectOutputToContain('SQLSTATE')
            ->assertFailed();
    } finally {
        config()->set('database.connections.pgsql.search_path', 'public');
        DB::purge('pgsql');
    }
});
