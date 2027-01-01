<?php

/**
 * ATELIER « CRM — Podcasts » : le fichier vient d'un dépôt privé et le journal
 * (PUBLIC) ne dit que des nombres. Les scripts de l'atelier sont EXÉCUTÉS ici
 * avec de faux `curl` et `ssh` : aucun réseau, aucun serveur, données fictives.
 */

use Symfony\Component\Yaml\Yaml;

const PODW_CLE = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA';

/** @return array<string, mixed> */
function podwAtelier(): array
{
    return Yaml::parseFile(dirname(__DIR__, 4) . '/.github/workflows/crm-podcasts.yml');
}

/** Le script d'un pas, désigné par son `id`. */
function podwScript(string $id): string
{
    foreach (podwAtelier()['jobs']['podcasts']['steps'] as $pas) {
        if (($pas['id'] ?? null) === $id) {
            return $pas['run'];
        }
    }
    throw new RuntimeException('pas introuvable : ' . $id);
}

/**
 * @param  array<string, string>  $env
 * @param  list<string>  $restesAvant  fichiers laissés par un pas tué
 * @return array{code: int, journal: string, ssh: string, git: string, restes: list<string>}
 */
function podwJouer(string $id, array $env, array $restesAvant = []): array
{
    $dossier = sys_get_temp_dir() . '/zz-podw-' . bin2hex(random_bytes(6));
    mkdir($dossier . '/bin', 0700, true);
    foreach ($restesAvant as $nom) {
        file_put_contents($dossier . '/' . $nom, 'ZZ SECRET');
    }
    // Le faux git « clone » le dépôt privé, et note comment il a été appelé.
    file_put_contents($dossier . '/bin/git', "#!/bin/bash\nprintf '%s\\n' \"\$*\" \"\$GIT_SSH_COMMAND\" >> \"\$PODW_GIT\"\n[ -n \"\$PODW_PANNE\" ] && { echo 'ZZ SECRET' >&2; exit 128; }\n"
        . "d=\"\${@: -1}\"; mkdir -p \"\$d/podcasts\"; printf '{\"nom\":\"ZZ SECRET\"}\\n' > \"\$d/podcasts/podcasts.jsonl\"\n");
    // Le faux serveur bavarde : il cite une donnée au milieu de ses compteurs.
    file_put_contents($dossier . '/bin/ssh', "#!/bin/bash\nprintf '%s\\n' \"\$*\" >> \"\$PODW_SSH\"; cat >> \"\$PODW_SSH\"\n"
        . "printf '%s\\n' 'Warning: ZZ SECRET' '| compteur | nombre |' '| lignes | 3 |' '  podcast_note_invalide : 1' 'ligne 2 : ZZ SECRET' 'Import appliqué.'\n");
    chmod($dossier . '/bin/git', 0700);
    chmod($dossier . '/bin/ssh', 0700);
    file_put_contents($dossier . '/script.sh', podwScript($id));
    $env += [
        'PATH' => $dossier . '/bin:' . getenv('PATH'), 'RUNNER_TEMP' => $dossier, 'PODW_SSH' => $dossier . '/ssh.log', 'PODW_GIT' => $dossier . '/git.log', 'PODW_PANNE' => '',
        'MODE' => 'a-blanc', 'CONFIRMATION' => '', 'REFERENCE' => 'refs/heads/main', 'EMPREINTE' => '', 'FICHIER' => 'podcasts.jsonl',
        'CLE_SERVEUR' => PODW_CLE, 'DEPOT' => 'zz/depot', 'CLE_DEPOT' => 'zz-cle-privee', 'HOST' => 'serveur.example.invalid', 'SSH_USER' => 'zz',
    ];
    $tubes = [];
    $p = proc_open(['bash', $dossier . '/script.sh'], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $tubes, $dossier, $env);
    $journal = (string) stream_get_contents($tubes[1]);
    $code = proc_close($p);
    $ssh = is_file($dossier . '/ssh.log') ? (string) file_get_contents($dossier . '/ssh.log') : '';
    $git = is_file($dossier . '/git.log') ? (string) file_get_contents($dossier . '/git.log') : '';
    $restes = array_values(array_filter(['donnees', 'cle-depot', 'podcasts.jsonl'], static fn (string $n): bool => file_exists($dossier . '/' . $n)));
    exec('rm -rf ' . escapeshellarg($dossier));

    return ['code' => $code, 'journal' => $journal, 'ssh' => $ssh, 'git' => $git, 'restes' => $restes];
}

test('lancé à la main seulement, à blanc par défaut, sans pièce jointe ni dépôt du fichier', function () {
    $y = podwAtelier();
    $brut = (string) file_get_contents(dirname(__DIR__, 4) . '/.github/workflows/crm-podcasts.yml');
    $declencheurs = $y['on'] ?? $y[true];

    expect(array_keys($declencheurs))->toBe(['workflow_dispatch'])
        ->and($declencheurs['workflow_dispatch']['inputs']['mode']['default'])->toBe('a-blanc')
        ->and($brut)->not->toContain('upload-artifact')->not->toContain('actions/checkout')->not->toContain('StrictHostKeyChecking=no');
});

test('les gardes refusent avant toute connexion', function (array $env) {
    expect(podwJouer('gardes', $env)['code'])->not->toBe(0);
})->with([
    'importer sans OUI' => [['MODE' => 'importer', 'EMPREINTE' => str_repeat('a', 64)]],
    'importer hors main' => [['MODE' => 'importer', 'CONFIRMATION' => 'OUI', 'EMPREINTE' => str_repeat('a', 64), 'REFERENCE' => 'refs/heads/autre']],
    'importer sans empreinte' => [['MODE' => 'importer', 'CONFIRMATION' => 'OUI']],
    'chemin qui remonte' => [['FICHIER' => '../secret.jsonl']],
    'nom avec un dossier' => [['FICHIER' => 'podcasts/podcasts.jsonl']],
    'nom avec espace' => [['FICHIER' => 'a b.jsonl']],
    'fichier à vérifier' => [['FICHIER' => '01-zz.crm-a-verifier.jsonl']],
    'sans clé de dépôt' => [['CLE_DEPOT' => '']],
    'serveur sans identité' => [['CLE_SERVEUR' => '']],
    'dépôt privé non réglé' => [['DEPOT' => '']],
    'mode inconnu' => [['MODE' => 'effacer']],
]);

test('les gardes laissent passer l essai à blanc et l import confirmé', function () {
    expect(podwJouer('gardes', [])['code'])->toBe(0)
        ->and(podwJouer('gardes', ['MODE' => 'importer', 'CONFIRMATION' => 'OUI', 'EMPREINTE' => str_repeat('a', 64)])['code'])->toBe(0);
});

test('à blanc : --dry-run, identité du serveur exigée, et le journal ne dit que des nombres', function () {
    $r = podwJouer('import', []);

    expect($r['code'])->toBe(0)
        ->and($r['journal'])->toContain('| lignes | 3 |')->toContain('podcast_note_invalide : 1')->not->toContain('SECRET')
        ->and($r['ssh'])->toContain('StrictHostKeyChecking=yes')->toContain('--compteurs-seulement')->toContain(' a-blanc');
});

test('importer : refusé si l empreinte ne désigne pas le fichier lu, rien ne part au serveur', function () {
    $r = podwJouer('import', ['MODE' => 'importer', 'EMPREINTE' => str_repeat('a', 64)]);

    expect($r['code'])->not->toBe(0)->and($r['ssh'])->toBe('')->and($r['journal'])->not->toContain('SECRET');
});

test('importer : avec la bonne empreinte, le mode transmis est importer', function () {
    $r = podwJouer('import', ['MODE' => 'importer', 'EMPREINTE' => hash('sha256', "{\"nom\":\"ZZ SECRET\"}\n")]);

    expect($r['code'])->toBe(0)->and($r['ssh'])->toContain(' importer')->toContain('rm -f');
});

test('le nom des fichiers de la collecte est admis', function () {
    expect(podwJouer('gardes', ['FICHIER' => '01-zz-region.crm.jsonl'])['code'])->toBe(0);
});

test('lecture par clé de dépôt : identité de github.com écrite ici, données et clé effacées, même en échec', function () {
    $brut = (string) file_get_contents(dirname(__DIR__, 4) . '/.github/workflows/crm-podcasts.yml');
    expect($brut)->not->toContain('DONNEES_PRIVEES_JETON')->not->toContain('api.github.com')->toContain('secrets.DONNEES_PRIVEES_CLE')
        ->toContain('github.com ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJl');

    $r = podwJouer('import', []);
    expect($r['code'])->toBe(0)->and($r['restes'])->toBe([])
        ->and($r['git'])->toContain('git@github.com:zz/depot.git')->toContain('StrictHostKeyChecking=yes')->toContain('IdentitiesOnly=yes')
        ->and($r['journal'])->not->toContain('zz-cle-privee');

    $panne = podwJouer('import', ['PODW_PANNE' => '1']);
    expect($panne['code'])->not->toBe(0)->and($panne['restes'])->toBe([])->and($panne['ssh'])->toBe('')
        ->and($panne['journal'])->not->toContain('SECRET');

    $refus = podwJouer('import', ['MODE' => 'importer', 'EMPREINTE' => str_repeat('a', 64)]);
    expect($refus['restes'])->toBe([]);
});

test('🔴 une annulation qui tue l import n y laisse rien : le dernier pas efface données, clé et copies du serveur', function () {
    $pas = podwAtelier()['jobs']['podcasts']['steps'];
    $dernier = end($pas);
    expect($dernier['id'])->toBe('nettoyage')->and($dernier['if'])->toStartWith('always()');

    $r = podwJouer('nettoyage', [], ['donnees', 'cle-depot', 'serveur-connu']);
    expect($r['code'])->toBe(0)->and($r['restes'])->toBe([])->and($r['journal'])->not->toContain('SECRET')
        ->and($r['ssh'])->toContain('StrictHostKeyChecking=yes')->toContain('rm -f /tmp/crm-podcasts.jsonl')->toContain('exec -u root -T api rm -f');

    // Rien n'était parti : aucune connexion.
    expect(podwJouer('nettoyage', [], ['donnees'])['ssh'])->toBe('');
});
