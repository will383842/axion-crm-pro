<?php

/**
 * GARDE DU WORKFLOW `secours-connexion.yml` — à la main, propriétaire et main seulement, `etat` par défaut, refus avant toute
 * connexion, journal public réduit à une ligne. Les scripts sont JOUÉS avec un faux `ssh` : aucune connexion.
 */

use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

uses(TestCase::class);

function scwSource(): string
{
    return (string) file_get_contents((realpath(base_path('..')) ?: base_path('..')) . '/.github/workflows/secours-connexion.yml');
}

/** @return array<mixed> */
function scwYaml(): array
{
    return (array) Yaml::parse(scwSource());
}

/** @param array<string, string> $env */
function scwJouer(int $etape, array $env, string $fauxSsh = ''): Process
{
    $dossier = sys_get_temp_dir() . '/scw-' . bin2hex(random_bytes(4));
    mkdir($dossier);
    file_put_contents($dossier . '/ssh', "#!/bin/bash\n" . $fauxSsh);
    chmod($dossier . '/ssh', 0755);
    $p = new Process(['bash', '-e', '-c', scwYaml()['jobs']['secours']['steps'][$etape]['run']], $dossier, $env + ['PATH' => $dossier . ':/usr/bin:/bin', 'HOST' => 'hote.example.invalid', 'USER' => 'compte']);
    $p->run();

    return $p;
}

it('ne se lance qu\'à la main, par le propriétaire, depuis main, un seul à la fois', function () {
    $wf = scwYaml();
    $on = $wf['on'] ?? $wf[1];

    expect(array_keys($on))->toBe(['workflow_dispatch'])
        ->and($on['workflow_dispatch']['inputs']['action']['options'])->toBe(['etat', 'envoyer'])
        ->and($on['workflow_dispatch']['inputs']['action']['default'])->toBe('etat')
        ->and($wf['concurrency'])->toBe(['group' => 'secours-connexion', 'cancel-in-progress' => false])
        ->and($wf['jobs']['secours']['timeout-minutes'])->toBe(10)
        ->and($wf['jobs']['secours']['if'])->toBe("github.actor == github.repository_owner && github.triggering_actor == github.repository_owner && github.ref == 'refs/heads/main'");
});

it('n\'insère aucune entrée dans un script, et ne lit que les secrets de connexion', function () {
    foreach (scwYaml()['jobs']['secours']['steps'] as $etape) {
        expect($etape['run'] ?? '')->not->toContain('${{');
    }
    preg_match_all('/secrets\.([A-Z_]+)/', scwSource(), $m);

    expect(array_values(array_unique($m[1])))->toBe(['HETZNER_SSH_PRIVATE_KEY', 'HETZNER_HOST', 'HETZNER_USER']);
});

it('refuse envoyer sans OUI exact, avant la connexion', function (string $action, string $confirmation, int $code) {
    expect(scwYaml()['jobs']['secours']['steps'][1]['uses'])->toStartWith('webfactory/ssh-agent')
        ->and(scwJouer(0, ['ACTION' => $action, 'CONFIRMATION' => $confirmation])->getExitCode())->toBe($code);
})->with([
    ['etat', '', 0], ['envoyer', 'OUI', 0],
    ['envoyer', '', 1], ['envoyer', 'oui', 1], ['envoyer', 'OUI ', 1], ['retirer', 'OUI', 1],
]);

it('ne montre que la ligne attendue, même si le serveur renvoie une adresse ou un code', function () {
    $faux = "echo 'Warning: added hote.example.invalid' >&2\necho 'personne@example.test aB3dE6gH9J'\necho 'secours : envoyé aB3dE6gH9J'\necho 'secours : envoyé'\n";
    $p = scwJouer(2, ['ACTION' => 'envoyer'], $faux);

    expect($p->getExitCode())->toBe(0)->and($p->getOutput() . $p->getErrorOutput())->toBe("secours : envoyé\n");
});

it('rien de reconnu dans la réponse : « refusé »', function () {
    $p = scwJouer(2, ['ACTION' => 'etat'], "echo 'ssh: connect to host hote.example.invalid' >&2\nexit 255\n");

    expect($p->getExitCode())->toBe(255)->and($p->getOutput() . $p->getErrorOutput())->toBe("secours : refusé\n");
});
