<?php

/**
 * AVANT `up --force-recreate`, HORIZON FINIT SON TRAVAIL ET LE PLANIFICATEUR SES TACHES, PENDANT QUE L'API SERT.
 *
 * Le bloc « construction + arret + up » des DEUX workflows est JOUE pour de vrai, avec un faux `docker` qui tient l'etat des
 * conteneurs dans un dossier jetable et note chaque appel. Le script commun est le vrai : `infra/scripts/arret-propre-files.sh`.
 */

use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

const APF_UP = 'compose up -d --build --force-recreate --no-deps api app horizon scheduler';

function apfRacine(): string
{
    return dirname(__DIR__, 4);
}

/** @return array{script: string, minutes: int} */
function apfWorkflow(string $fichier): array
{
    foreach (Yaml::parseFile(apfRacine() . "/.github/workflows/{$fichier}")['jobs'] as $job) {
        foreach ($job['steps'] ?? [] as $etape) {
            if (str_contains($etape['run'] ?? '', "'bash -s'")) {
                return ['script' => $etape['run'], 'minutes' => $job['timeout-minutes']];
            }
        }
    }
    test()->fail("Etape SSH introuvable dans {$fichier}.");
}

/** Du debut de la construction a la ligne postgres/redis, exclue. */
function apfBloc(string $fichier): string
{
    preg_match('/^echo "::group::(docker compose )?build \+ up"$.*?(?=^docker compose up -d --no-deps postgres redis$)/ms', apfWorkflow($fichier)['script'], $m);
    expect($m)->not->toBeEmpty("Bloc de mise en ligne introuvable dans {$fichier}.");

    return $m[0];
}

/**
 * @param  array<string, string>  $etats  fichiers d'etat : `horizon` => running, `horizon.code`, `scheduler.taches`, `panne-up`…
 * @return array{sortie: string, code: ?int, appels: list<string>, etat: Closure(string): string}
 */
function apfJouer(string $fichier, array $etats = [], array $env = [], string $suite = ''): array
{
    $d = sys_get_temp_dir() . '/apf-' . bin2hex(random_bytes(6));
    mkdir("{$d}/bin", 0700, true);
    mkdir("{$d}/etat");
    foreach ($etats + ['api' => 'running', 'horizon' => 'running', 'scheduler' => 'running'] as $nom => $valeur) {
        $valeur === '' || file_put_contents("{$d}/etat/{$nom}", $valeur);
    }
    file_put_contents("{$d}/bin/docker", <<<'SH'
        #!/bin/bash
        cd "$APF_ETAT" || exit 9
        printf '%s\n' "$*" >> appels
        n="${*: -1}"; n="${n##*-}"
        case "$*" in
          'container inspect'*Status*) cat "$n" 2>/dev/null ;;
          'container inspect'*ExitCode*) cat "$n.code" 2>/dev/null || echo 0 ;;
          'container inspect'*Pid*) echo 100 ;;
          stop*) [ ! -f "$n.lent" ] || sleep "$(cat "$n.lent")"; [ ! -f "$n.zombie" ] || exit 1; echo exited > "$n" ;;
          'rm -f'*) [ ! -f "$n.colle" ] || exit 1; rm -f "$n" ;;
          kill*) echo "$3" > "$n.signal" ;;
          top*) n="${2##*-}"; r=$(cat "$n.taches" 2>/dev/null || echo 0); printf 'PID STAT COMMAND\n100 Ts php artisan schedule:work\n101 Z [php] <defunct>\n'
            if [ "$r" -gt 0 ]; then echo $((r - 1)) > "$n.taches"; echo '102 S php artisan fictif'; fi ;;
          start*) [ -f "$n" ] && echo running > "$n" ;;
          'ps -a'*) for f in api horizon scheduler; do [ ! -f $f ] || echo "axion-crm-$f"; done ;;
          'compose build'*) [ ! -f panne-build ] || exit 17 ;;
          'compose up'*--force-recreate*) if [ -f panne-up ]; then for f in $(cat panne-up); do rm -f "$f"; done; exit 18; fi
            for f in api horizon scheduler; do echo running > $f; done ;;
          'compose up'*) echo running > "$n" ;;
        esac
        SH);
    chmod("{$d}/bin/docker", 0700);
    file_put_contents("{$d}/bloc", "set -euo pipefail\n" . apfBloc($fichier) . "\necho FIN\n");
    // PHP fait heriter un SIGPIPE ignore ; sshd, non : on rend au script le comportement du serveur.
    $p = new Process(['bash', '-c', "env --default-signal=PIPE bash -s < {$d}/bloc {$suite}"], $d, $env + [
        'PATH' => "{$d}/bin:" . getenv('PATH'), 'APF_ETAT' => "{$d}/etat", 'APF_PAS' => '0.01',
        'PROJECT_PATH' => apfRacine(), 'CHEMIN' => apfRacine(),
    ]);
    $p->run();
    $fichiers = [];
    foreach (glob("{$d}/etat/*") ?: [] as $f) {
        $fichiers[basename($f)] = trim((string) file_get_contents($f));
    }
    (new Process(['rm', '-rf', $d]))->run();

    return ['sortie' => $p->getOutput() . $p->getErrorOutput(), 'code' => $p->getExitCode(),
        'appels' => explode("\n", $fichiers['appels'] ?? ''), 'etat' => fn (string $n): string => $fichiers[$n] ?? 'absent'];
}

/** @param list<string> $appels */
function apfRang(array $appels, string $motif): int
{
    $rangs = array_keys(preg_grep($motif, $appels) ?: []);
    expect($rangs)->not->toBeEmpty("Appel absent : {$motif}\n" . implode("\n", $appels));

    return $rangs[0];
}

dataset('workflows de mise en ligne', ['production' => ['deploy-direct-ssh.yml'], 'preproduction' => ['deploy-staging.yml']]);

test('cas normal : construire, arreter Horizon, geler et arreter le planificateur, PUIS recreer', function (string $w) {
    $r = apfJouer($w, ['scheduler.taches' => '3']);
    $rangs = [apfRang($r['appels'], '/^compose build api app horizon scheduler$/'), apfRang($r['appels'], '/^stop -t 930 \S+-horizon$/'),
        apfRang($r['appels'], '/^kill -s STOP \S+-scheduler$/'), apfRang($r['appels'], '/^stop -t 1 \S+-scheduler$/'), apfRang($r['appels'], '/^' . APF_UP . '$/')];
    $tri = $rangs;
    sort($tri);
    expect($r['code'])->toBe(0, $r['sortie'])->and($rangs)->toBe($tri)
        ->and(count(preg_grep('/^top /', $r['appels']) ?: []))->toBe(4) // trois tours occupes, un vide
        ->and(preg_grep('/^rm |^(stop|kill|start) .*-(api|app)$/', $r['appels']))->toBe([])
        ->and($r['sortie'])->toContain('Horizon : arrêté proprement')->toContain('Planificateur : arrêté proprement')->toContain('FIN')->not->toContain('::warning::');
})->with('workflows de mise en ligne');

test('delai d’Horizon depasse : c’est dit, et le deploiement continue avec un Horizon neuf', function (string $w) {
    $r = apfJouer($w, ['horizon.code' => '137']);
    expect($r['code'])->toBe(0)->and($r['sortie'])->toContain('::warning::Horizon : arrêté de force')->toContain('FIN')->and($r['etat']('horizon'))->toBe('running');
    // Horizon abandonne de lui-meme a sa propre borne, avec un code 0 : ne pas appeler cela « proprement ».
    $r = apfJouer($w, ['horizon.lent' => '1.1'], ['APF_HORIZON_BORNE' => '1']);
    expect($r['sortie'])->toContain('::warning::Horizon : arrêté à sa propre limite')->not->toContain('Horizon : arrêté proprement');
})->with('workflows de mise en ligne');

test('tache planifiee trop longue : coupee au bout du delai, et c’est dit', function (string $w) {
    $r = apfJouer($w, ['scheduler.taches' => '9999'], ['APF_PLANIFICATEUR_MAX' => '1']);
    expect($r['code'])->toBe(0)->and($r['sortie'])->toContain('::warning::Planificateur : délai de 1 s dépassé')->and($r['etat']('scheduler'))->toBe('running');
})->with('workflows de mise en ligne');

test('absents ou deja arretes : rien a arreter, tout demarre', function (string $w, string $etat, string $dit) {
    $r = apfJouer($w, ['horizon' => $etat, 'scheduler' => $etat]);
    expect($r['code'])->toBe(0)->and(preg_grep('/^(stop|kill|rm) /', $r['appels']))->toBe([])
        ->and($r['sortie'])->toContain("Horizon : {$dit}")->toContain("Planificateur : {$dit}")->and($r['etat']('horizon'))->toBe('running');
})->with('workflows de mise en ligne')->with(['absents' => ['', 'absent'], 'arretes' => ['exited', 'déjà arrêté']]);

test('construction en echec : personne n’a ete arrete', function (string $w) {
    $r = apfJouer($w, ['panne-build' => 'oui']);
    expect($r['code'])->toBe(17)->and(preg_grep('/^(stop|kill|rm) |' . APF_UP . '/', $r['appels']))->toBe([]);
})->with('workflows de mise en ligne');

test('up en echec : le job echoue, mais Horizon et le planificateur sont relances', function (string $w, string $perdus) {
    $r = apfJouer($w, ['panne-up' => $perdus]);
    expect($r['code'])->toBe(18)->and($r['sortie'])->not->toContain('FIN')->toContain('Relance après échec')
        ->and($r['etat']('horizon'))->toBe('running')->and($r['etat']('scheduler'))->toBe('running');
})->with('workflows de mise en ligne')->with(['anciens conteneurs encore la' => [' '], 'conteneurs deja retires' => ['horizon scheduler']]);

test('connexion perdue pendant l’attente : Horizon ne reste pas eteint', function (string $w) {
    $r = apfJouer($w, ['horizon.lent' => '0.5'], [], '| { while read -r l; do case "$l" in *demandé*) exit ;; esac; done; }'); // plus personne ne lit la suite
    expect(preg_grep('/^stop .*horizon$/', $r['appels']))->not->toBe([])->and($r['etat']('horizon'))->toBe('running')->and($r['etat']('scheduler'))->toBe('running');
})->with('workflows de mise en ligne');

test('conteneur qui refuse de s’arreter : retrait force en dernier recours, sinon arret AVANT de toucher a l’API', function (string $w) {
    $r = apfJouer($w, ['scheduler.zombie' => 'oui']);
    expect($r['code'])->toBe(0)->and(apfRang($r['appels'], '/^stop .*scheduler$/'))->toBeLessThan(apfRang($r['appels'], '/^rm -f \S+-scheduler$/'));
    $r = apfJouer($w, ['scheduler.zombie' => 'oui', 'scheduler.colle' => 'oui']);
    expect($r['code'])->toBe(1)->and($r['sortie'])->toContain('::error::')->and(preg_grep('/' . APF_UP . '/', $r['appels']))->toBe([])
        ->and($r['etat']('horizon'))->toBe('running')->and($r['etat']('scheduler.signal'))->toBe('CONT'); // degele
})->with('workflows de mise en ligne');

test('les delais tiennent dans le job, couvrent Horizon, et les migrations restent APRES', function (string $w) {
    ['script' => $script, 'minutes' => $minutes] = apfWorkflow($w);
    preg_match_all('/^: "\$\{(APF_\w+):=(\d+)\}"$/m', (string) file_get_contents(apfRacine() . '/infra/scripts/arret-propre-files.sh'), $m);
    $delais = array_map(intval(...), array_combine($m[1], $m[2]));
    $horizon = require apfRacine() . '/backend/config/horizon.php';
    $plusLong = max(array_column($horizon['defaults'], 'timeout'));
    // 15 min : le reste du job (203 s en moyenne et 455 s au plus en production, 603 s en preproduction).
    expect($minutes * 60)->toBeGreaterThan($delais['APF_HORIZON_MAX'] + $delais['APF_PLANIFICATEUR_MAX'] + 120 + 900)
        ->and($delais['APF_HORIZON_BORNE'])->toBe($plusLong)->and($delais['APF_HORIZON_MAX'])->toBeGreaterThanOrEqual($plusLong + 30)
        ->and(strpos($script, 'arreter_files_avant_maj '))->toBeLessThan(strpos($script, 'docker ' . APF_UP))
        ->and(strpos($script, 'docker ' . APF_UP))->toBeLessThan(strpos($script, 'php artisan migrate --force'))
        ->and($script)->toContain('ServerAliveInterval=30');
    foreach ([(string) file_get_contents(apfRacine() . '/infra/scripts/arret-propre-files.sh'), $script, preg_replace("/.*<<'REMOTE'[^\n]*\n|^REMOTE$.*/ms", '', $script)] as $texte) {
        $p = new Process(['bash', '-n'], null, null, $texte);
        expect($p->run())->toBe(0, $p->getErrorOutput());
    }
})->with('workflows de mise en ligne');
