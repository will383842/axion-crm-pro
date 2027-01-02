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

/** Le verrou jusqu'au `git reset`, puis du debut de la construction a la ligne postgres/redis, exclue. */
function apfBloc(string $fichier): string
{
    $script = apfWorkflow($fichier)['script'];
    preg_match('/^APF_SCRIPT=.*?^git reset --hard "\$EXPECTED_SHA"$/ms', $script, $verrou);
    expect($verrou)->not->toBeEmpty("Verrou avant le `git reset` introuvable dans {$fichier}.");
    preg_match('/^echo "::group::(docker compose )?build \+ up"$.*?(?=^docker compose up -d --no-deps postgres redis$)/ms', $script, $m);
    expect($m)->not->toBeEmpty("Bloc de mise en ligne introuvable dans {$fichier}.");

    return $verrou[0] . "\n" . $m[0];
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
    mkdir("{$d}/.git");
    foreach ($etats + ['api' => 'running', 'app' => 'running', 'caddy' => 'running', 'horizon' => 'running', 'scheduler' => 'running'] as $nom => $valeur) {
        $valeur === '' || file_put_contents("{$d}/etat/{$nom}", $valeur);
    }
    file_put_contents("{$d}/bin/docker", <<<'SH'
        #!/bin/bash
        cd "$APF_ETAT" || exit 9
        printf '%s\n' "$*" >> appels
        n="${*: -1}"; n="${n##*-}"
        # `.id` : identite, change a la recreation. `.marque` : « arrete a la main », Docker ne relancera plus ce conteneur.
        demarrer() { echo running > "$1"; rm -f "$1.marque" "$1.gele"; echo "$(cat "$1.id" 2>/dev/null || echo ancien) redemarre" > "$1.id"; } # StartedAt change
        absent() { echo; echo "Error response from daemon: No such container: $1" >&2; exit 1; } # messages releves sur un vrai Docker 29
        refuser() { echo 'failed to connect to the docker API: dial unix /var/run/docker.sock: connect: no such file or directory' >&2; exit 1; }
        # `.gele` : le PID 1 est arrete par SIGSTOP, mais Docker dit toujours `running`.
        # Docker muet, des le depart (`muet`) ou des qu'un conteneur a recu un ordre d'arret (`muet-ensuite`) : il ne rend jamais la main.
        if [ -f muet ] || { [ -f muet-ensuite ] && grep -qE '^(stop|kill) ' appels; }; then exec sleep 60; fi
        # `refus` : juste apres le `up` (ou l'appel nomme par `refus-apres`), le demon redemarre et refuse ce nombre d'appels, aussitot.
        m=$(cat refus-apres 2>/dev/null || echo --force-recreate)
        if [ -f refus ] && [[ "$*" != *"$m"* ]] && grep -qF -- "$m" appels && [ "$(cat refus)" -gt 0 ]; then
          echo $(($(cat refus) - 1)) > refus; refuser
        fi
        # `cible` : motif d'un appel ; `rangs` : lesquels de ces appels sont refuses (le 1er, le 3e…).
        if [ -f cible ] && [[ "$*" =~ $(cat cible) ]] && [[ " $(cat rangs) " == *" $(grep -cE -- "$(cat cible)" appels) "* ]]; then [ ! -f cible-muette ] || exec sleep 60; refuser; fi
        case "$*" in
          'container inspect'*.Id*) [ ! -f "$n" ] || cat "$n.id" 2>/dev/null || echo ancien ;;
          'container inspect'*Status*) cat "$n" 2>/dev/null || absent "${*: -1}" ;;
          'container inspect'*ExitCode*) [ -f "$n" ] || absent "${*: -1}"; cat "$n.code" 2>/dev/null || echo 0 ;;
          'container inspect'*Pid*) echo 100 ;;
          'stop -s'*) if [ -f sans-option ]; then echo "unknown shorthand flag: 's' in -s" >&2; exit 125; fi ;;&
          stop*) touch "$n.marque"; [ ! -f "$n.lent" ] || sleep "$(cat "$n.lent")"; [ ! -f "$n.zombie" ] || exit 1; echo exited > "$n" ;;
          'rm -f'*) [ ! -f "$n.colle" ] || exit 1; rm -f "$n" ;;
          kill*) touch "$n.marque"; echo "$3" > "$n.signal"; case "$3" in STOP) touch "$n.gele" ;; CONT) rm -f "$n.gele" ;; esac; [ "$3" != TERM ] || [ -f "$n.zombie" ] || echo exited > "$n" ;;
          restart*) demarrer "$n" ;;
          # Le passage continu (`.continu`) ne finit que si on le lui demande : il lui reste alors un tour.
          'exec '*verification-continue-reprendre*) c="${2##*-}"; [ ! -f "$c.continu" ] || { rm -f "$c.continu"; echo 1 > "$c.taches"; } ;;
          top*) n="${2##*-}"; r=$(cat "$n.taches" 2>/dev/null || echo 0); printf 'PID STAT COMMAND\n100 %s php artisan schedule:work\n101 Z [php] <defunct>\n' "$([ -f "$n.gele" ] && echo Ts || echo Ss)"
            if [ "$r" -gt 0 ]; then echo $((r - 1)) > "$n.taches"; echo '102 S php artisan fictif'; fi ;;
          start*) [ -f "$n" ] || exit 1; [ "$(cat "$n")" = running ] || demarrer "$n" ;; # deja en marche : sans effet
          'ps -a'*) cat fantomes 2>/dev/null; for f in api horizon scheduler; do [ ! -f $f ] || echo "axion-crm-$f"; done ;;
          'compose build'*) [ ! -f panne-build ] || exit 17 ;;
          'compose up'*--force-recreate*) if [ -f panne-up ]; then for f in $(cat panne-up); do rm -f "$f"; done
              for f in $(cat neufs 2>/dev/null); do echo neuf > $f.id; demarrer $f; done; for f in $(cat crees 2>/dev/null); do echo neuf > $f.id; echo created > $f; done; exit 18; fi
            for f in api app horizon scheduler; do echo neuf > $f.id; demarrer $f; done ;;
          'compose up'*) echo neuf > "$n.id"; demarrer "$n" ;;
        esac
        SH);
    chmod("{$d}/bin/docker", 0700);
    // Le serveur n'a PAS le script sur son disque : seul le commit attendu le fournit.
    file_put_contents("{$d}/bin/git", <<<'SH'
        #!/bin/bash
        echo "git $*" >> "$APF_ETAT/appels"
        [ "$1" != show ] || { [ ! -f "$APF_ETAT/sans-commit" ] && [ "$2" = "$EXPECTED_SHA:infra/scripts/arret-propre-files.sh" ] && cat "$APF_VRAI"; }
        SH);
    chmod("{$d}/bin/git", 0700);
    file_put_contents("{$d}/bloc", "set -euo pipefail\n" . apfBloc($fichier) . "\necho FIN\n");
    // PHP fait heriter un SIGPIPE ignore ; sshd, non : on rend au script le comportement du serveur.
    $p = new Process(['bash', '-c', "env --default-signal=PIPE bash -s < {$d}/bloc {$suite}"], $d, $env + [
        'PATH' => "{$d}/bin:" . getenv('PATH'), 'APF_ETAT' => "{$d}/etat", 'APF_PAS' => '0.01',
        'EXPECTED_SHA' => 'c0ffee', 'APF_VRAI' => apfRacine() . '/infra/scripts/arret-propre-files.sh', 'APF_DOCKER_MAX' => '10',
        'APF_RELANCE_PAUSE' => '0.01', 'APF_RELANCE_MAX' => '2',
    ]);
    if (isset($env['VERROU_TENU'])) {
        $autre = new Process(['flock', "{$d}/.git/axion-mise-en-ligne.lock", 'sleep', $env['VERROU_TENU']]);
        $autre->start();
        usleep(200_000);
    }
    $p->run();
    isset($autre) && $autre->stop(0);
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
    $rangs = [apfRang($r['appels'], '/^compose build api app horizon scheduler$/'), apfRang($r['appels'], '/^stop -s SIGTERM -t (930|929) \S+-horizon$/'), // 929 : une seconde a passé avant l'ordre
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

test('passage continu en cours : on lui demande de s’arreter APRES le gel, sans attendre le delai', function (string $w) {
    $r = apfJouer($w, ['scheduler.taches' => '9999', 'scheduler.continu' => 'oui'], ['APF_PLANIFICATEUR_MAX' => '30']);
    expect($r['code'])->toBe(0, $r['sortie'])->and($r['sortie'])->toContain('Planificateur : arrêté proprement')->not->toContain('::warning::')
        ->and(apfRang($r['appels'], '/^kill -s STOP \S+-scheduler$/'))->toBeLessThan(apfRang($r['appels'], '/^exec \S+-scheduler sh -c /'));
})->with('workflows de mise en ligne');

test('le signal ne vise que le PHP du passage continu, pas le shell qui l’a lance', function () {
    if (! is_dir('/proc/self')) {
        $this->markTestSkipped('/proc absent de cette machine.');
    }
    expect(preg_match("/^APF_ARRET_PASSAGE='([^']*)'$/m", (string) file_get_contents(apfRacine() . '/infra/scripts/arret-propre-files.sh'), $m))->toBe(1);
    $passage = new Process([PHP_BINARY, '-r', 'sleep(30);', '--', 'artisan', 'crm:entreprises:verification-continue-reprendre']);
    $lanceur = new Process(['sh', '-c', 'sleep 30; : php artisan verification-continue-reprendre']);
    $autre = new Process([PHP_BINARY, '-r', 'sleep(30);', '--', 'artisan', 'schedule:work']);
    foreach ([$passage, $lanceur, $autre] as $p) {
        $p->start();
    }
    usleep(300_000);
    try {
        $signal = new Process(['sh', '-c', $m[1]]);
        expect($signal->run())->toBe(0, $signal->getErrorOutput());
        usleep(300_000);
        expect($passage->isRunning())->toBeFalse()->and($lanceur->isRunning())->toBeTrue()->and($autre->isRunning())->toBeTrue();
    } finally {
        foreach ([$passage, $lanceur, $autre] as $p) {
            $p->stop(0);
        }
    }
});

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
        ->and($r['etat']('horizon'))->toBe('running')->and($r['etat']('scheduler'))->toBe('running')
        ->and([$r['etat']('horizon.marque'), $r['etat']('scheduler.marque')])->toBe(['absent', 'absent'])
        ->and(preg_grep('/^restart .*caddy$/', $r['appels']))->toBe([]); // l'API n'a pas bouge
})->with('workflows de mise en ligne')->with(['anciens conteneurs encore la' => [' '], 'conteneurs deja retires' => ['horizon scheduler']]);

test('connexion perdue pendant l’attente : Horizon ne reste pas eteint', function (string $w) {
    $r = apfJouer($w, ['horizon.lent' => '0.5'], [], '| { while read -r l; do case "$l" in *demandé*) exit ;; esac; done; }'); // plus personne ne lit la suite
    expect(preg_grep('/^stop .*horizon$/', $r['appels']))->not->toBe([])->and($r['etat']('horizon'))->toBe('running')->and($r['etat']('scheduler'))->toBe('running');
})->with('workflows de mise en ligne');

test('conteneur qui refuse de s’arreter : retrait force en dernier recours, sinon arret AVANT de toucher a l’API', function (string $w) {
    foreach (['horizon' => 'Horizon', 'scheduler' => 'Planificateur'] as $service => $libelle) {
        $r = apfJouer($w, ["{$service}.zombie" => 'oui'], ['APF_HORIZON_MAX' => '1']);
        expect($r['code'])->toBe(0)->and($r['sortie'])->toContain("::warning::{$libelle} : retiré de force")->not->toContain("{$libelle} : arrêté proprement");
    }
    expect(apfRang($r['appels'], '/^stop .*scheduler$/'))->toBeLessThan(apfRang($r['appels'], '/^rm -f \S+-scheduler$/'));
    $r = apfJouer($w, ['scheduler.zombie' => 'oui', 'scheduler.colle' => 'oui']);
    expect($r['code'])->toBe(1)->and($r['sortie'])->toContain('::error::')->and(preg_grep('/' . APF_UP . '/', $r['appels']))->toBe([])
        ->and($r['etat']('horizon'))->toBe('running')->and($r['etat']('scheduler.signal'))->toBe('CONT') // degele
        ->and($r['etat']('scheduler.marque'))->toBe('absent');
})->with('workflows de mise en ligne');

test('Docker sans « stop -s » : repli sur kill -s TERM, dit au journal, jamais un SIGQUIT', function (string $w) {
    $r = apfJouer($w, ['sans-option' => 'oui']);
    expect($r['code'])->toBe(0)->and($r['sortie'])->toContain("::warning::docker stop : unknown shorthand flag: 's' in -s")
        ->toContain('Horizon : repli')->toContain('Horizon : arrêté proprement')
        ->and($r['appels'])->toContain('kill -s TERM ' . ($w === 'deploy-staging.yml' ? 'axion-crm-staging' : 'axion-crm') . '-horizon')
        ->and(preg_grep('/^stop -t .*horizon$/', $r['appels']))->toBe([]);
    $r = apfJouer($w, ['sans-option' => 'oui', 'panne-up' => ' ']); // la marque du repli ne survit pas a la relance
    expect($r['etat']('horizon'))->toBe('running')->and($r['etat']('horizon.marque'))->toBe('absent');
})->with('workflows de mise en ligne');

test('up en echec APRES un Horizon neuf : il ne recoit rien ; api et app creees mais eteintes sont demarrees, puis Caddy', function (string $w) {
    $r = apfJouer($w, ['panne-up' => ' ', 'neufs' => 'horizon', 'crees' => 'api app']);
    $apres = array_slice($r['appels'], apfRang($r['appels'], '/^' . APF_UP . '$/') + 1);
    expect($r['code'])->toBe(18)->and(preg_grep('/^(kill|stop|restart|start) .*horizon$/', $apres))->toBe([])
        ->and([$r['etat']('api'), $r['etat']('app'), $r['etat']('scheduler')])->toBe(['running', 'running', 'running'])
        ->and(apfRang($apres, '/^restart .*caddy$/'))->toBeGreaterThan(apfRang($apres, '/^start .*-api$/'));
})->with('workflows de mise en ligne');

test('verrou : un deploiement annule finit d’abord ; s’il dure trop, on renonce sans rien arreter', function (string $w) {
    $r = apfJouer($w, [], ['VERROU_TENU' => '1']);
    expect($r['code'])->toBe(0)->and($r['sortie'])->toContain('Un autre déploiement finit encore')->toContain('FIN');
    $r = apfJouer($w, [], ['VERROU_TENU' => '20', 'APF_VERROU_MAX' => '1']);
    expect($r['code'])->toBe(1)->and($r['sortie'])->toContain('::error::Un autre déploiement tourne toujours')
        ->and(preg_grep('/^(stop|kill|rm|start|restart|compose|git reset) /', $r['appels']))->toBe([]); // ni code change, ni construction
})->with('workflows de mise en ligne');

test('verrou pris AVANT le git reset, le .env, les doublons et la construction ; script lu dans le commit attendu', function (string $w) {
    $script = (string) preg_replace('/^\s*#.*$/m', '', apfWorkflow($w)['script']);
    $verrou = strpos($script, "\nverrouiller_mise_en_ligne\n");
    expect($verrou)->toBeInt()->and(strpos($script, 'git show "$EXPECTED_SHA:infra/scripts/arret-propre-files.sh"'))->toBeLessThan($verrou);
    foreach (['git reset', '.env', 'docker rm', 'docker compose build', 'docker compose pull'] as $geste) {
        $rang = strpos($script, $geste, (int) strpos($script, "<<'REMOTE'"));
        expect($rang === false || $rang > $verrou)->toBeTrue("« {$geste} » avant le verrou");
    }
    $r = apfJouer($w, ['sans-commit' => 'oui']);
    expect($r['code'])->not->toBe(0)->and($r['appels'])->toHaveCount(1); // le seul `git show`
})->with('workflows de mise en ligne');

test('Docker muet : erreur claire et rapide, rien d’arrete ; muet en cours de route, l’API n’est pas touchee', function (string $w) {
    $debut = microtime(true);
    $r = apfJouer($w, ['muet' => 'oui'], ['APF_DOCKER_MAX' => '1']);
    expect($r['code'])->toBe(1)->and($r['sortie'])->toContain('::error::Docker ne répond pas')->not->toContain('absent')
        ->and(preg_grep('/^(stop|kill|rm|start|restart|compose|git reset) /', $r['appels']))->toBe([])
        ->and(microtime(true) - $debut)->toBeLessThan(10.0);
    $r = apfJouer($w, ['muet-ensuite' => 'oui'], ['APF_DOCKER_MAX' => '0.3', 'APF_HORIZON_MAX' => '1', 'APF_GESTE_MAX' => '1']);
    expect($r['code'])->toBe(1)->and($r['sortie'])->toContain('::error::Horizon : impossible à retirer')->toContain('état inconnu')
        ->not->toContain('proprement')->not->toContain('en marche')->and(preg_grep('/' . APF_UP . '/', $r['appels']))->toBe([]);
})->with('workflows de mise en ligne');

test('Docker qui REFUSE la connexion pendant la relance : on patiente entre les essais, total borne et dit', function (string $w) {
    $r = apfJouer($w, ['panne-up' => ' ', 'refus' => '8']);
    expect($r['code'])->toBe(18)->and($r['sortie'])->toContain('nouvel essai toutes les 0.01 s, pendant 2 s au plus')->toContain('Docker répond de nouveau')
        ->not->toContain('ÉTEINT')->and($r['etat']('horizon'))->toBe('running')->and($r['etat']('scheduler'))->toBe('running');
    $debut = microtime(true);
    $r = apfJouer($w, ['panne-up' => ' ', 'refus' => '99999'], ['APF_RELANCE_PAUSE' => '1', 'APF_RELANCE_MAX' => '3']);
    $essais = count(preg_grep('/^version$/', array_slice($r['appels'], apfRang($r['appels'], '/^' . APF_UP . '$/'))) ?: []);
    expect($r['code'])->toBe(18)->and($r['sortie'])->toContain('::warning::Docker ne répond toujours pas')->toContain('::error::horizon : ÉTEINT')
        ->and($essais)->toBeGreaterThanOrEqual(2)->toBeLessThanOrEqual(4)->and(microtime(true) - $debut)->toBeLessThan(15.0);
})->with('workflows de mise en ligne');

test('Docker qui REFUSE la connexion pendant l’arret : comme un Docker muet, jamais « absent », l’API n’est pas touchee', function (string $w, string $apres, string $dit) {
    foreach (['1', '99999'] as $refus) { // il revient juste avant le `up`, ou jamais
        $r = apfJouer($w, ['refus' => $refus, 'refus-apres' => $apres], ['APF_HORIZON_MAX' => '1']);
        expect($r['code'])->toBe(1, $r['sortie'])->and($r['sortie'])->toContain("::error::{$dit} : Docker ne répond plus")->not->toContain('absent')
            ->and(preg_grep('/' . APF_UP . '/', $r['appels']))->toBe([]);
        $refus !== '1' || expect([$r['etat']('horizon'), $r['etat']('horizon.marque'), $r['etat']('scheduler')])->toBe(['running', 'absent', 'running']);
    }
})->with('workflows de mise en ligne')->with(['lecture d’Horizon' => ['StartedAt', 'Horizon'], 'lecture du planificateur' => ['ExitCode', 'Planificateur']]);

test('refus a la lecture de l’API : arret AVANT d’arreter qui que ce soit', function (string $w) {
    $r = apfJouer($w, ['cible' => 'Id.*-api$', 'rangs' => '1']);
    expect($r['code'])->toBe(1, $r['sortie'])->and($r['sortie'])->toContain('::error::API : Docker ne répond plus')->not->toContain('Relance après échec')
        ->and(preg_grep('/^(stop|kill|rm|start|restart) |' . APF_UP . '/', $r['appels']))->toBe([]);
})->with('workflows de mise en ligne');

test('planificateur gele et Docker qui refuse pendant la relance : jamais « en marche » sans preuve', function (string $w, string $cible, string $rangs, bool $degele, string $dit) {
    $r = apfJouer($w, ['scheduler.zombie' => 'oui', 'scheduler.colle' => 'oui', 'cible' => $cible, 'rangs' => $rangs], ['APF_DOCKER_MAX' => '1', 'APF_RELANCE_MAX' => '4']);
    expect($r['code'])->toBe(1, $r['sortie'])->and($r['sortie'])->toContain($dit)->and(str_contains($r['sortie'], 'scheduler : en marche'))->toBe($degele)
        ->and($r['etat']('scheduler.marque') === 'absent')->toBe($degele)->and($r['etat']('horizon'))->toBe('running');
})->with('workflows de mise en ligne')->with([
    'un seul refus de l’identite : nouvel essai, puis degel' => ['Id.*-scheduler$', '2', true, 'scheduler : en marche'],
    'identite toujours refusee' => ['Id.*-scheduler$', implode(' ', range(2, 2000)), false, '::error::scheduler : ÉTEINT ou gelé'],
    'un seul refus de l’etat, identite lisible : degele quand meme' => ['Status.*-scheduler$', '5', true, 'scheduler : en marche'],
    'redemarrage refuse' => ['^restart.*-scheduler$', '1', false, '::error::scheduler : pas redémarré'],
]);

// Horizon ne se laisse pas arreter : le deploiement s'arrete AVANT le planificateur, qu'il n'a donc pas touche.
test('planificateur gele par un deploiement PRECEDENT : degele et redemarre, sinon jamais dit « en marche »', function (string $w, array $etats, bool $degele, string $dit) {
    $r = apfJouer($w, $etats + ['scheduler.gele' => 'oui', 'horizon.zombie' => 'oui', 'horizon.colle' => 'oui'], ['APF_HORIZON_MAX' => '1']);
    expect($r['code'])->toBe(1, $r['sortie'])->and($r['sortie'])->toContain($dit)->and(str_contains($r['sortie'], 'scheduler : en marche'))->toBe($degele)
        ->and($r['etat']('scheduler.gele') === 'absent')->toBe($degele)->and(preg_grep('/' . APF_UP . '/', $r['appels']))->toBe([]);
})->with('workflows de mise en ligne')->with([
    'gele' => [[], true, 'scheduler : en marche'],
    'gele, premiere lecture des processus refusee' => [['cible' => '^top', 'rangs' => '1'], false, '::error::scheduler : gelé'],
    'gele, processus jamais lisibles' => [['cible' => '^top', 'rangs' => implode(' ', range(1, 50))], false, '::error::scheduler : état inconnu'],
    'gele, numero du PID 1 illisible' => [['cible' => 'Pid.*-scheduler$', 'rangs' => '1 2'], false, '::error::scheduler : état inconnu'],
]);

test('planificateur sain et non touche : la relance ne lui envoie rien', function (string $w) {
    $r = apfJouer($w, ['horizon.zombie' => 'oui', 'horizon.colle' => 'oui'], ['APF_HORIZON_MAX' => '1']);
    expect($r['code'])->toBe(1, $r['sortie'])->and($r['sortie'])->toContain('scheduler : en marche')
        ->and(preg_grep('/^(kill|stop|restart|start) .*scheduler$/', $r['appels']))->toBe([]);
})->with('workflows de mise en ligne');

test('derniere lecture de l’etat muette ou refusee : « etat inconnu », pas « en marche » ni « ETEINT »', function (string $w, array $panne) {
    // Lectures de l'etat d'un planificateur neuf, cree mais pas demarre : deux ou trois avant le `up`, une pour decider, la derniere pour dire.
    $etats = ['panne-up' => ' ', 'crees' => 'scheduler'];
    $lectures = count(preg_grep('/Status.*-scheduler$/', apfJouer($w, $etats)['appels']) ?: []);
    $r = apfJouer($w, $etats + $panne + ['cible' => 'Status.*-scheduler$', 'rangs' => (string) $lectures], ['APF_DOCKER_MAX' => '1']);
    expect($r['code'])->toBe(18, $r['sortie'])->and($r['sortie'])->toContain('::error::scheduler : état inconnu')
        ->not->toContain('scheduler : en marche')->not->toContain('scheduler : ÉTEINT');
})->with('workflows de mise en ligne')->with(['muette' => [['cible-muette' => 'oui']], 'refusee' => [[]]]);

test('un conteneur qui redemarre en boucle ou suspendu n’est pas dit « en marche »', function (string $w, string $etat) {
    $r = apfJouer($w, ['app' => $etat, 'panne-up' => ' ']);
    expect($r['code'])->toBe(18, $r['sortie'])->and($r['sortie'])->toContain("::error::app : pas en marche ({$etat})")->not->toContain('app : en marche');
})->with('workflows de mise en ligne')->with(['restarting', 'paused']);

test('la relance dit qu’elle continue sur le serveur, puis qu’elle est finie : un journal coupe se reconnait', function (string $w) {
    $r = apfJouer($w, ['panne-up' => ' ']);
    expect($r['code'])->toBe(18)->and($r['sortie'])->toMatch('/Relance après échec \(code 18\).*même si ce journal s\'arrête.*Relance finie en \d+ s$/s');
})->with('workflows de mise en ligne');

test('Docker refuse une lecture juste apres un arret propre : le message dit cela, pas un conteneur qui resiste', function (string $w, string $service, string $libelle) {
    $r = apfJouer($w, ['cible' => "Status.*-{$service}$", 'rangs' => '3']);
    expect($r['code'])->toBe(0, $r['sortie'])->and($r['sortie'])->toContain("::warning::{$libelle} : arrêt demandé, mais Docker n'a pas laissé lire son état")
        ->not->toContain("ne répond pas à l'arrêt")->not->toContain('retiré de force')->not->toContain("{$libelle} : arrêté proprement")->toContain('FIN')
        ->and(apfRang($r['appels'], "/^rm -f \\S+-{$service}$/"))->toBeLessThan(apfRang($r['appels'], '/^' . APF_UP . '$/'));
})->with('workflows de mise en ligne')->with([['horizon', 'Horizon'], ['scheduler', 'Planificateur']]);

test('Docker qui REFUSE des l’ordre d’arret : jamais cru arrete', function (string $w) {
    $r = apfJouer($w, ['refus' => '99999', 'refus-apres' => 'stop -s'], ['APF_HORIZON_MAX' => '1']);
    expect($r['code'])->toBe(1, $r['sortie'])->and($r['sortie'])->toContain('::error::Horizon : impossible à retirer')->toContain('::error::horizon : ÉTEINT')
        ->not->toContain('Horizon : arrêté')->and(preg_grep('/' . APF_UP . '/', $r['appels']))->toBe([]);
})->with('workflows de mise en ligne');

test('doublons prefixes d’un hash : chaque pile ne retire que les siens, jamais ceux de l’autre ni de l’observation', function (string $w) {
    $noms = [];
    foreach (['deploy-direct-ssh.yml' => 'docker-compose.yml', 'deploy-staging.yml' => 'docker-compose.staging.yml', 'observation' => 'docker-compose.observability.yml'] as $pile => $compose) {
        preg_match_all('/^    container_name: (\S+)$/m', (string) file_get_contents(apfRacine() . "/{$compose}"), $m);
        expect(count($m[1]))->toBeGreaterThan(5);
        $noms[$pile] = array_map(fn (string $nom): string => "11768d02a99c_{$nom}", $m[1]);
    }
    $r = apfJouer($w, ['fantomes' => implode("\n", array_merge(...array_values($noms))) . "\n"]);
    $retires = array_map(fn (string $a): string => substr($a, 6), array_values(preg_grep('/^rm -f /', $r['appels']) ?: []));
    // La preproduction ne retire aucun doublon aujourd'hui ; si elle s'y met, seulement les siens.
    expect($r['code'])->toBe(0, $r['sortie'])->and(array_values(array_diff($retires, $noms[$w])))->toBe([])
        ->and($retires)->toBe($w === 'deploy-direct-ssh.yml' ? $noms[$w] : [])
        ->and(substr_count(apfWorkflow($w)['script'], 'docker rm'))->toBe($w === 'deploy-direct-ssh.yml' ? 1 : 0); // aucun retrait hors du bloc joue
})->with('workflows de mise en ligne');

test('reverb, inutilise en production : arrete et prive de relance, jamais retire ; en preproduction, laisse en paix', function () {
    $r = apfJouer('deploy-direct-ssh.yml', ['fantomes' => "axion-crm-staging-reverb\naxion-crm-reverb\n", 'reverb' => 'restarting']);
    expect($r['code'])->toBe(0, $r['sortie'])->and($r['etat']('reverb'))->toBe('exited')
        ->and(array_values(preg_grep('/reverb/', $r['appels']) ?: []))->toBe(['update --restart=no axion-crm-reverb', 'stop -t 10 axion-crm-reverb'])
        ->and($r['sortie'])->toContain('reverb : arrete')->toContain('FIN');

    // Arret impossible : dit au journal, et la mise en ligne continue (la garde des ports tranche a la fin).
    $r = apfJouer('deploy-direct-ssh.yml', ['fantomes' => "axion-crm-reverb\n", 'reverb' => 'running', 'reverb.zombie' => 'oui']);
    expect($r['code'])->toBe(0, $r['sortie'])->and($r['sortie'])->toContain('::warning::reverb : arret en echec')->toContain('FIN');

    // Absent, ou seulement celui de la preproduction : aucun geste.
    foreach ([['deploy-direct-ssh.yml', "axion-crm-staging-reverb\n"], ['deploy-staging.yml', "axion-crm-staging-reverb\naxion-crm-reverb\n"]] as [$w, $noms]) {
        $r = apfJouer($w, ['fantomes' => $noms]);
        expect($r['code'])->toBe(0, $r['sortie'])->and(preg_grep('/reverb/', $r['appels']))->toBe([]);
    }
});

test('la liste fermee des doublons de production nomme TOUS les services de docker-compose.yml, et eux seuls', function () {
    preg_match("/grep -E '\\^\\[0-9a-f\\]\\+_axion-crm-\\(([a-z|-]+)\\)\\$'/", apfWorkflow('deploy-direct-ssh.yml')['script'], $m);
    expect($m)->not->toBeEmpty('Liste fermee introuvable.');
    $services = Yaml::parseFile(apfRacine() . '/docker-compose.yml', Yaml::PARSE_CUSTOM_TAGS)['services'];
    $noms = array_map(fn (string $s): string => $services[$s]['container_name'] ?? "{$s} : sans container_name", array_keys($services));
    expect(array_map(fn (string $n): string => "axion-crm-{$n}", explode('|', $m[1])))->toEqualCanonicalizing($noms);
});

test('les delais tiennent dans le job, couvrent Horizon, et les migrations restent APRES', function (string $w) {
    ['script' => $script, 'minutes' => $minutes] = apfWorkflow($w);
    preg_match_all('/^: "\$\{(APF_\w+):=(\d+)\}"(?: +#.*)?$/m', (string) file_get_contents(apfRacine() . '/infra/scripts/arret-propre-files.sh'), $m);
    $delais = array_map(intval(...), array_combine($m[1], $m[2]));
    $horizon = require apfRacine() . '/backend/config/horizon.php';
    $plusLong = max(array_column($horizon['defaults'], 'timeout'));
    // La RELANCE n'est PAS comptee ici (elle suit un echec) : elle finit sur le serveur, meme si le job est coupe.
    // 15 min : le reste du job (203 s en moyenne et 455 s au plus en production, 603 s en preproduction).
    expect($minutes * 60)->toBeGreaterThan($delais['APF_HORIZON_MAX'] + $delais['APF_PLANIFICATEUR_MAX'] + $delais['APF_VERROU_MAX'] + 120 + 900)
        ->and($delais['APF_VERROU_MAX'])->toBeGreaterThan($delais['APF_HORIZON_MAX'] + $delais['APF_PLANIFICATEUR_MAX'])
        ->and($delais['APF_HORIZON_BORNE'])->toBe($plusLong)->and($delais['APF_HORIZON_MAX'])->toBeGreaterThanOrEqual($plusLong + 30)
        ->and($delais['APF_RELANCE_MAX'])->toBeLessThanOrEqual(150)->and($delais['APF_RELANCE_PAUSE'])->toBeGreaterThanOrEqual(1)
        ->and($delais['APF_RELANCE_MAX'])->toBeGreaterThan($delais['APF_RELANCE_PAUSE']) // sinon aucun nouvel essai
        ->and(strpos($script, 'arreter_files_avant_maj '))->toBeLessThan(strpos($script, 'docker ' . APF_UP))
        ->and(strpos($script, 'docker ' . APF_UP))->toBeLessThan(strpos($script, 'php artisan migrate --force'))
        ->and($script)->toContain('ServerAliveInterval=30');
    // Chaque borne est DURE (`-k`) : un docker qui ignore SIGTERM ne retient ni la mise en ligne, ni la relance.
    expect(preg_grep('/^\s*[^#\s].*\btimeout (?!-k )[\d"$]|^\s*timeout (?!-k )/', file(apfRacine() . '/infra/scripts/arret-propre-files.sh') ?: []))->toBe([]);
    foreach ([(string) file_get_contents(apfRacine() . '/infra/scripts/arret-propre-files.sh'), $script, preg_replace("/.*<<'REMOTE'[^\n]*\n|^REMOTE$.*/ms", '', $script)] as $texte) {
        $p = new Process(['bash', '-n'], null, null, $texte);
        expect($p->run())->toBe(0, $p->getErrorOutput());
    }
})->with('workflows de mise en ligne');
