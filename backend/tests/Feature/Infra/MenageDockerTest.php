<?php

/**
 * GARDE DU MÉNAGE DOCKER : le cache de construction (réserve gardée) et les images sans étiquette, RIEN d'autre.
 * Le script, l'atelier et l'étape de mise en ligne sont JOUÉS (faux `docker`, faux `ssh`).
 */

use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

uses(TestCase::class);

const MD_SCRIPT = 'infra/scripts/menage-docker.sh';
const MD_INTERDITS = '/\bvolumes?\b|\bsystem\s+prune|\bcontainer\s+prune|\bimage\s+prune\b[^\n]*\s(-[a-zA-Z]*a|--all)|\brm\b|\brmi\b|--volumes|--all\b/';

/** @return array{code:int,sortie:string,appels:list<string>} */
function mdJouer(string $aide = '--reserved-space', array $env = [], bool $verrouPris = false): array
{
    $d = sys_get_temp_dir() . '/menage-' . bin2hex(random_bytes(6));
    mkdir("{$d}/bin", 0700, true);
    mkdir("{$d}/projet/.git", 0700, true);
    mkdir("{$d}/projet/infra/scripts", 0700, true);
    copy(base_path('../' . MD_SCRIPT), "{$d}/projet/" . MD_SCRIPT);
    file_put_contents("{$d}/bin/docker", "#!/bin/sh\necho \"\$*\" >> {$d}/appels\n"
        . "case \"\$*\" in *--help) echo '      {$aide} bytes   Amount of disk space'; exit 0;; esac\n"
        . "echo 'Total: secret-id'; echo bruit >&2; exit \${FAUX_CODE:-0}\n");
    file_put_contents("{$d}/bin/df", "#!/bin/sh\necho entete; echo '/dev/x 100 90 7500 90% /'\n");
    chmod("{$d}/bin/docker", 0700);
    chmod("{$d}/bin/df", 0700);
    $verrou = null;
    if ($verrouPris) {
        $verrou = fopen("{$d}/projet/.git/axion-mise-en-ligne.lock", 'c');
        flock($verrou, LOCK_EX);
    }
    $p = new Process(['bash', "{$d}/projet/" . MD_SCRIPT], '/', $env + ['PATH' => "{$d}/bin:/usr/bin:/bin", 'MENAGE_A_BLANC' => false]);
    $p->run();
    $appels = is_file("{$d}/appels") ? file("{$d}/appels", FILE_IGNORE_NEW_LINES) : [];
    (new Process(['rm', '-rf', $d]))->run();

    return ['code' => (int) $p->getExitCode(), 'sortie' => $p->getOutput() . $p->getErrorOutput(), 'appels' => $appels ?: []];
}

const MD_AVANT_APRES = "ménage : place libre avant : 7500 Mo\nménage : place libre après : 7500 Mo\n";

test('ménage — seulement le cache avec sa réserve et les images sans étiquette, journal en liste fermée', function (string $option) {
    $r = mdJouer($option);

    expect($r['code'])->toBe(0)->and($r['sortie'])->toBe(MD_AVANT_APRES)
        ->and($r['appels'])->toBe(['builder prune --help', "builder prune --force {$option} 2GB", 'image prune --force']);
})->with(['--reserved-space', '--keep-storage']);

test('ménage — option de réserve inconnue : le cache n’est pas touché, et rien n’échoue', function () {
    $r = mdJouer('--autre');

    expect($r['code'])->toBe(0)->and($r['sortie'])->toContain('cache non nettoyé')
        ->and($r['appels'])->toBe(['builder prune --help', 'image prune --force']);
});

test('ménage — à blanc, ou pendant une mise en ligne : aucun appel à docker', function (array $env, bool $verrou, string $ligne) {
    $r = mdJouer(env: $env, verrouPris: $verrou);

    expect($r['code'])->toBe(0)->and($r['appels'])->toBe([])->and($r['sortie'])->toContain($ligne);
})->with([
    'à blanc' => [['MENAGE_A_BLANC' => '1'], false, 'à blanc, rien effacé'],
    'verrou de mise en ligne pris' => [[], true, 'reporté (mise en ligne en cours)'],
]);

test('ménage — un nettoyage en échec le dit et sort en erreur, sans bruit', function () {
    $r = mdJouer(env: ['FAUX_CODE' => '1']);

    expect($r['code'])->toBe(1)->and($r['sortie'])->toContain('nettoyage incomplet')->not->toContain('bruit')->not->toContain('secret-id');
});

test('ménage — aucune commande destructrice n’est écrite (témoin : chacune serait vue)', function () {
    foreach (['docker volume prune', 'docker system prune', 'docker container prune', 'docker image prune -a', 'docker image prune --force --all', 'docker image prune -fa', 'docker rm -f x', 'docker image rm x', 'rm -rf /x', 'docker compose down --volumes'] as $interdit) {
        expect($interdit)->toMatch(MD_INTERDITS);
    }
    foreach ([MD_SCRIPT, '.github/workflows/menage-docker.yml'] as $fichier) {
        $code = (string) preg_replace('/^\s*#.*$/m', '', (string) file_get_contents(base_path('../' . $fichier)));
        expect($code)->not->toBe('')->not->toMatch(MD_INTERDITS);
    }
    if (trim((string) shell_exec('command -v shellcheck')) !== '') {
        exec('shellcheck ' . escapeshellarg(base_path('../' . MD_SCRIPT)) . ' 2>&1', $sortie, $retour);
        expect(implode("\n", $sortie))->toBe('')->and($retour)->toBe(0);
    }
});

/** @return array<mixed> */
function mdWorkflow(string $fichier): array
{
    return (array) Yaml::parseFile(base_path('../.github/workflows/' . $fichier));
}

/** Joue le `run` d'une étape avec un faux ssh qui rend $sortie puis sort avec $code. */
function mdEtape(string $run, string $sortie, int $code, array $env = []): array
{
    $d = sys_get_temp_dir() . '/menage-' . bin2hex(random_bytes(6));
    mkdir($d, 0700);
    file_put_contents("{$d}/rendu", $sortie);
    file_put_contents("{$d}/ssh", "#!/bin/sh\necho \"\$*\" > {$d}/demande\ncat {$d}/rendu\necho BANNIERE >&2\nexit {$code}\n");
    chmod("{$d}/ssh", 0700);
    $p = new Process(['bash', '-e', '-c', $run], null, $env + ['PATH' => "{$d}:/usr/bin:/bin", 'HOST' => 'h', 'USER' => 'u', 'PROJECT_PATH' => '/opt/p', 'GITHUB_REF' => 'refs/heads/main', 'GITHUB_STEP_SUMMARY' => '/dev/null']);
    $p->run();
    $demande = is_file("{$d}/demande") ? (string) file_get_contents("{$d}/demande") : '';
    (new Process(['rm', '-rf', $d]))->run();

    return [(int) $p->getExitCode(), $p->getOutput() . $p->getErrorOutput(), $demande];
}

test('mise en ligne — le ménage vient après les contrôles, borné, entrée fermée, jamais bloquant', function () {
    $etapes = (array) mdWorkflow('deploy-direct-ssh.yml')['jobs']['deploy']['steps'];
    $dernier = end($etapes);
    $run = (string) $dernier['run'];

    expect($etapes[count($etapes) - 2]['name'])->toBe('Smoke test prod')
        ->and($dernier['if'])->toBe('success()')->and($dernier['continue-on-error'])->toBeTrue()
        ->and($dernier['timeout-minutes'])->toBe(7)->and($run)->toContain('</dev/null');
    [$code, $journal, $demande] = mdEtape($run, MD_AVANT_APRES . "fuite\n", 0);
    expect($code)->toBe(0)->and($journal)->toBe(MD_AVANT_APRES)->and($demande)->toContain('timeout -k 10 300 bash infra/scripts/menage-docker.sh')
        ->not->toContain('MENAGE_A_BLANC=1');
    [$code, $journal] = mdEtape($run, '', 255);
    expect($code)->toBe(0)->and($journal)->toContain('::warning::')->not->toContain('BANNIERE');
});

test('atelier — à blanc à la main, réel le dimanche, file à part, même verrou que la mise en ligne', function () {
    $w = mdWorkflow('menage-docker.yml');
    $on = (array) ($w['on'] ?? $w[true]);
    $etape = array_values((array) $w['jobs'])[0]['steps'];
    $run = (string) end($etape)['run'];

    // Dans la file de la mise en ligne, GitHub annulerait une mise en ligne déjà en attente : le verrou du serveur suffit.
    preg_match('/APF_VERROU:=([^}]+)\}/', (string) file_get_contents(base_path('../infra/scripts/arret-propre-files.sh')), $verrou);
    expect((string) file_get_contents(base_path('../infra/scripts/menage-docker.sh')))->toContain('exec 9>' . ($verrou[1] ?? 'verrou introuvable'));
    expect($w['concurrency'])->toBe(['group' => 'menage-docker', 'cancel-in-progress' => false])
        ->and($on['schedule'])->toBe([['cron' => '40 11 * * 0']])
        ->and($on['workflow_dispatch']['inputs']['reel']['default'])->toBeFalse()
        ->and(end($etape)['env']['REEL'])->toBe("\${{ github.event_name == 'schedule' || inputs.reel }}");
    foreach (['false' => 'MENAGE_A_BLANC=1', '' => 'MENAGE_A_BLANC=1', 'true' => 'MENAGE_A_BLANC=0'] as $reel => $attendu) {
        expect(mdEtape($run, MD_AVANT_APRES, 0, ['REEL' => (string) $reel])[2])->toContain($attendu);
    }
    [$code, $journal] = mdEtape($run, MD_AVANT_APRES . "fuite hote.invalid\n", 0, ['REEL' => 'true']);
    expect($code)->toBe(0)->and($journal)->toBe(MD_AVANT_APRES);
    [$code, $journal] = mdEtape($run, '', 255, ['REEL' => 'true']);
    expect($code)->toBe(1)->and($journal)->toBe("ménage : indisponible\n");
    expect(mdEtape($run, MD_AVANT_APRES, 0, ['REEL' => 'true', 'GITHUB_REF' => 'refs/heads/autre'])[2])->toBe('');
});
