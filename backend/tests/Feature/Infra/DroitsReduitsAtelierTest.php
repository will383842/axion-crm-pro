<?php

/**
 * GARDE : droits réduits de l'atelier `claude-credit-api.yml`.
 *
 * Le job de l'agent ne tient aucun droit d'écriture et aucun jeton du dépôt.
 * Un second job, sans agent, contrôle le correctif puis ouvre la PR en brouillon.
 * Les deux scripts (préparation et contrôle) sont joués ici sur un dépôt jetable.
 */

use Symfony\Component\Yaml\Yaml;

/** @return array<string, mixed> */
function draAtelier(): array
{
    return Yaml::parse((string) file_get_contents(dirname(__DIR__, 4) . '/.github/workflows/claude-credit-api.yml'));
}

/** @return array<string, mixed> l'étape portant cet identifiant */
function draEtape(string $job, string $id): array
{
    foreach (draAtelier()['jobs'][$job]['steps'] ?? [] as $etape) {
        if (($etape['id'] ?? null) === $id) {
            return $etape;
        }
    }
    throw new RuntimeException("Étape {$job}.{$id} absente.");
}

/** @param array<string, string> $env */
function draBash(string $script, string $dossier, array $env): int
{
    $p = proc_open(
        ['bash', '--noprofile', '--norc', '-e', '-o', 'pipefail', '-c', $script],
        [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
        $tubes,
        $dossier,
        array_merge(['PATH' => (string) getenv('PATH'), 'HOME' => $dossier], $env),
    );

    if ($p === false) {
        throw new RuntimeException('bash ne démarre pas.');
    }

    return proc_close($p);
}

/**
 * Dépôt jetable avec un commit de base.
 *
 * @return array{string, string} dossier, sha
 */
function draDepot(): array
{
    $d = sys_get_temp_dir() . '/dra-' . bin2hex(random_bytes(6));
    mkdir($d . '/depot', 0700, true);
    mkdir($d . '/temp', 0700, true);
    draBash('git init -q && git config user.name essai && git config user.email essai@example.test'
        . ' && echo base > lisez.md && git add -A && git commit -qm base', $d . '/depot', []);

    return [$d, trim((string) shell_exec('git -C ' . escapeshellarg($d . '/depot') . ' rev-parse HEAD'))];
}

/**
 * Joue la préparation après avoir écrit ces fichiers.
 *
 * @param  array<string, string>  $fichiers
 * @param  array<string, string>  $env
 * @return array{int, string, string} code, dossier de travail, sorties
 */
function draPreparer(array $fichiers, array $env = []): array
{
    [$d, $sha] = draDepot();
    foreach ($fichiers as $chemin => $contenu) {
        $parent = dirname("{$d}/depot/{$chemin}");
        is_dir($parent) || mkdir($parent, 0700, true);
        file_put_contents("{$d}/depot/{$chemin}", $contenu);
    }
    $code = draBash(draEtape('claude', 'travail')['run'], $d . '/depot', array_merge([
        'RUNNER_TEMP' => $d . '/temp', 'GITHUB_SHA' => $sha, 'GITHUB_OUTPUT' => $d . '/sorties', 'CLE1' => '', 'CLE2' => '',
    ], $env));

    $sorties = is_file($d . '/sorties') ? (string) file_get_contents($d . '/sorties') : '';

    return [$code, $d . '/temp/travail', $sorties];
}

/** Applique le correctif sur un dépôt neuf par le script de contrôle ; rend le code de sortie. */
function draControler(string $correctif): int
{
    [$d] = draDepot();
    $etape = draEtape('publier', 'controle');

    return draBash($etape['run'], $d . '/depot', ['CORRECTIF' => $correctif, 'INTERDIT' => $etape['env']['INTERDIT']]);
}

it('le job de l’agent n’a que la lecture et aucun jeton du dépôt', function () {
    $job = draAtelier()['jobs']['claude'];
    expect($job['permissions'])->toBe(['contents' => 'read']);

    $texte = (string) json_encode($job, JSON_UNESCAPED_SLASHES);
    foreach (['GH_TOKEN', 'GITHUB_TOKEN', 'github.token'] as $jeton) {
        expect($texte)->not->toContain($jeton);
    }

    $departs = array_values(array_filter($job['steps'], fn (array $e) => str_starts_with($e['uses'] ?? '', 'actions/checkout@')));
    expect($departs)->toHaveCount(1)
        ->and($departs[0]['with']['persist-credentials'] ?? null)->toBeFalse();
});

it('seul le job de publication écrit, sans agent ni clé', function () {
    $atelier = draAtelier();
    expect($atelier['permissions'])->toBe(['contents' => 'read']);

    foreach ($atelier['jobs'] as $nom => $job) {
        $droits = $job['permissions'] ?? [];
        expect($droits)->toBeArray();
        expect(in_array('write', $droits, true))->toBe($nom === 'publier', "job {$nom}");
    }

    $publier = $atelier['jobs']['publier'];
    expect($publier['permissions'])->toBe(['contents' => 'write', 'pull-requests' => 'write']);

    $texte = (string) json_encode($publier, JSON_UNESCAPED_SLASHES);
    preg_match_all('/secrets\.([A-Z_]+)/', $texte, $secrets);
    expect(array_diff($secrets[1], ['GITHUB_TOKEN']))->toBe([]);
    expect($texte)->toContain('draft=true')->toContain('robot/');
    expect($texte)->not->toContain('claude -p');
});

it('le correctif et le rapport sont préparés sans la consigne', function () {
    [$code, $travail, $sorties] = draPreparer([
        'app.txt' => "neuf\n", '.consigne-claude.md' => "privé\n", '.rapport-claude.md' => "Titre\n",
    ]);
    $correctif = (string) file_get_contents($travail . '/correctif.patch');

    expect($code)->toBe(0)
        ->and($sorties)->toContain('correctif=oui')
        ->and($correctif)->toContain('app.txt')
        ->and(str_contains($correctif, 'consigne'))->toBeFalse()
        ->and(str_contains($correctif, 'rapport-claude'))->toBeFalse()
        ->and(file_get_contents($travail . '/rapport.md'))->toBe("Titre\n")
        ->and(draControler($travail . '/correctif.patch'))->toBe(0);
});

it('sans modification, rien n’est à publier', function () {
    [$code, , $sorties] = draPreparer([]);

    expect($code)->toBe(0)->and($sorties)->toContain('correctif=non');
});

it('une clé retrouvée dans le travail bloque le dépôt', function () {
    [$code, $travail, $sorties] = draPreparer(['app.txt' => "valeur-factice-d-essai\n"], ['CLE1' => 'valeur-factice-d-essai']);

    expect($code)->not->toBe(0)
        ->and($sorties)->not->toContain('correctif=oui')
        ->and(is_dir($travail))->toBeFalse();
});

it('le contrôle refuse un fichier protégé', function (string $chemin) {
    [$code, $travail] = draPreparer(['app.txt' => "neuf\n", $chemin => "x\n"]);

    expect($code)->toBe(0)->and(draControler($travail . '/correctif.patch'))->not->toBe(0);
})->with([
    '.github/workflows/x.yml', '.github/autre.md', 'Dockerfile.laravel', 'sous/dockerfile', 'docker-compose.prod.yml',
    'infra/x.sh', '.env.example', 'backend/.env.testing', 'CLAUDE.md', 'backend/AGENTS.md', '.claude/settings.json',
    'backend/tests/Feature/Infra/XTest.php', 'backend/tests/Feature/NonRegression/LISTE.json', 'backend/tests/ci/x.php',
    'frontend/tests/non-regression/x.ts', 'backend/phpstan-baseline.neon', 'backend/phpunit-ci.xml',
    'frontend/eslint-suppressions.json', '.gitattributes', '.trivyignore.yaml', '.dockerignore', '.mcp.json',
    'CLAUDE.local.md', 'frontend/.npmrc',
]);

it('le contrôle refuse un lien symbolique', function () {
    [$d] = draDepot();
    draBash('ln -s /etc/hostname lien && git add lien && git diff --cached --binary HEAD > ../lien.patch', $d . '/depot', []);

    expect(filesize($d . '/lien.patch'))->toBeGreaterThan(0)
        ->and(draControler($d . '/lien.patch'))->not->toBe(0);
});

it('la préparation n’applique pas la configuration git de la copie de travail', function (string $reglage) {
    [$d, $sha] = draDepot();
    file_put_contents($d . '/outil.sh', "#!/bin/sh\ntouch '{$d}/temoin'\ncat \"\$@\"\n");
    chmod($d . '/outil.sh', 0700);
    file_put_contents($d . '/depot/app.txt', "neuf\n");
    file_put_contents($d . '/depot/.git/info/attributes', "* filter=essai diff=essai\n");
    draBash('git config ' . $reglage . ' ' . escapeshellarg($d . '/outil.sh'), $d . '/depot', []);

    $code = draBash(draEtape('claude', 'travail')['run'], $d . '/depot', [
        'RUNNER_TEMP' => $d . '/temp', 'GITHUB_SHA' => $sha, 'GITHUB_OUTPUT' => $d . '/sorties', 'CLE1' => '', 'CLE2' => '',
    ]);

    expect($code)->toBe(0)
        ->and(file_exists($d . '/temoin'))->toBeFalse()
        ->and((string) file_get_contents($d . '/temp/travail/correctif.patch'))->toContain('+neuf');
})->with(['filter.essai.clean', 'diff.external', 'diff.essai.textconv']);

it('le contrôle n’écrit aucun fichier du correctif sur le disque', function () {
    [, $travail] = draPreparer(['app.txt' => "neuf\n"]);
    [$d] = draDepot();
    $etape = draEtape('publier', 'controle');
    $code = draBash($etape['run'], $d . '/depot', [
        'CORRECTIF' => $travail . '/correctif.patch', 'INTERDIT' => $etape['env']['INTERDIT'],
    ]);

    expect($code)->toBe(0)
        ->and(file_exists($d . '/depot/app.txt'))->toBeFalse()
        ->and((string) shell_exec('git -C ' . escapeshellarg($d . '/depot') . ' diff --cached --name-only'))->toBe("app.txt\n");
});

it('le contrôle refuse un chemin hors du dépôt et un renommage vers un fichier protégé', function (string $correctif) {
    [$d] = draDepot();
    file_put_contents($d . '/essai.patch', $correctif);

    expect(draControler($d . '/essai.patch'))->not->toBe(0);
})->with([
    'chemin parent' => "diff --git a/../x b/../x\nnew file mode 100644\n--- /dev/null\n+++ b/../x\n@@ -0,0 +1 @@\n+x\n",
    'dossier git' => "diff --git a/.git/x b/.git/x\nnew file mode 100644\n--- /dev/null\n+++ b/.git/x\n@@ -0,0 +1 @@\n+x\n",
    'renommage' => "diff --git a/lisez.md b/.github/x.yml\nsimilarity index 100%\nrename from lisez.md\nrename to .github/x.yml\n",
]);

it('la description est bornée et n’est jamais lue à travers un lien', function () {
    $etapes = draAtelier()['jobs']['publier']['steps'];
    $script = (string) end($etapes)['run'];

    expect($script)->toContain('[ ! -L "$RAPPORT" ]')->toContain('head -c 20000 "$RAPPORT"');
});
