<?php

/**
 * GARDE DU WORKFLOW `envoi-produit.yml` — à la main seulement, `etat` par défaut, refus avant toute connexion, journal public
 * réduit. Les deux scripts sont JOUÉS avec un faux `ssh` : aucune connexion.
 */

use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

uses(TestCase::class);

function epSource(): string
{
    return (string) file_get_contents((realpath(base_path('..')) ?: base_path('..')) . '/.github/workflows/envoi-produit.yml');
}

/** @return array<mixed> */
function epYaml(): array
{
    return (array) Yaml::parse(epSource());
}

/** @param array<string, string> $env */
function epJouer(int $etape, array $env, string $fauxSsh = ''): Process
{
    $dossier = sys_get_temp_dir() . '/ep-' . bin2hex(random_bytes(4));
    mkdir($dossier);
    file_put_contents($dossier . '/ssh', "#!/bin/bash\nprintf '%s\\n' \"\${@: -1}\" >> '{$dossier}/appels'\n" . $fauxSsh);
    chmod($dossier . '/ssh', 0755);
    $p = new Process(['bash', '-e', '-c', epYaml()['jobs']['produit']['steps'][$etape]['run']], $dossier, $env + ['PATH' => $dossier . ':/usr/bin:/bin', 'HOST' => 'hote.example.invalid', 'USER' => 'compte']);
    $p->run();

    return $p;
}

it('ne se lance qu\'à la main, etat par défaut, liste fermée, un seul à la fois', function () {
    $wf = epYaml();
    $on = $wf['on'] ?? $wf[1];

    expect(array_keys($on))->toBe(['workflow_dispatch'])
        ->and(array_keys($on['workflow_dispatch']['inputs']))->toBe(['action', 'confirmation'])
        ->and($on['workflow_dispatch']['inputs']['action']['options'])->toBe(['etat', 'activer', 'suspendre'])
        ->and($on['workflow_dispatch']['inputs']['action']['default'])->toBe('etat')
        ->and($wf['concurrency'])->toBe(['group' => 'envoi-produit', 'cancel-in-progress' => false]);
});

it('n\'insère aucune entrée dans un script, et ne lit que les secrets de connexion', function () {
    foreach (epYaml()['jobs']['produit']['steps'] as $etape) {
        expect($etape['run'] ?? '')->not->toContain('${{');
    }
    preg_match_all('/secrets\.([A-Z_]+)/', epSource(), $m);

    expect(array_values(array_unique($m[1])))->toBe(['HETZNER_SSH_PRIVATE_KEY', 'HETZNER_HOST', 'HETZNER_USER']);
});

it('refuse activer et suspendre sans OUI exact, avant la connexion', function (string $action, string $confirmation, int $code) {
    $steps = epYaml()['jobs']['produit']['steps'];

    expect($steps[1]['uses'])->toStartWith('webfactory/ssh-agent')
        ->and(epJouer(0, ['ACTION' => $action, 'CONFIRMATION' => $confirmation])->getExitCode())->toBe($code);
})->with([
    ['etat', '', 0], ['activer', 'OUI', 0], ['suspendre', 'OUI', 0],
    ['activer', '', 1], ['activer', 'oui', 1], ['suspendre', 'OUI ', 1], ['detruire', 'OUI', 1],
]);

it('ne montre que les lignes attendues : ni identifiant, ni chemin, ni hôte, ni erreur brute', function () {
    $faux = "echo 'Warning: added hote.example.invalid' >&2\necho 'SQLSTATE /var/www 00000000-0000-0000-0000-000000000000'\n"
        . "echo 'produit envoi : absent'\necho 'envoi réel : éteint'\necho 'relève des réponses : refusé'\nexit 1\n";
    $p = epJouer(2, ['ACTION' => 'etat'], $faux);

    expect($p->getExitCode())->toBe(1)
        ->and($p->getOutput() . $p->getErrorOutput())->toBe("produit envoi : absent\nenvoi réel : éteint\nrelève des réponses : refusé\n");
});

it('rien de reconnu dans la réponse : « refusé »', function () {
    $p = epJouer(2, ['ACTION' => 'etat'], "echo 'ssh: connect to host hote.example.invalid' >&2\nexit 255\n");

    expect($p->getExitCode())->toBe(255)->and($p->getOutput() . $p->getErrorOutput())->toBe("refusé\n");
});

it('activer lit d\'abord les réglages des files et du planificateur ; un refus n\'active rien', function () {
    $p = epJouer(2, ['ACTION' => 'activer'], "case \"\${@: -1}\" in *scheduler*) exit 1 ;; esac\n");
    $appels = (string) file_get_contents($p->getWorkingDirectory() . '/appels');

    expect($p->getExitCode())->toBe(1)->and($p->getOutput())->toBe("refusé\n")
        ->and($appels)->toContain('-T horizon php artisan produits:envoi etat')
        ->and($appels)->toContain('-T scheduler php artisan produits:envoi etat')
        ->and($appels)->not->toContain('activer');
});
