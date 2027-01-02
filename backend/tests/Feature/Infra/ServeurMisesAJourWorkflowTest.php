<?php

/**
 * GARDE DE L'ATELIER `serveur-mises-a-jour.yml`. Les étapes sont JOUÉES avec le vrai script : faux ssh, docker, apt, systemctl…
 * Le planificateur est un vrai processus (`sleep`) : son gel et son réveil se lisent dans `/proc`.
 */

use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

uses(TestCase::class);

const SMJ_CLE = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJl';
const SMJ_PLAN = "Inst paquet-secret [1.0-1] (1.0-2 Ubuntu:24.04/noble-updates, Ubuntu:24.04/noble-security [amd64])\n1 upgraded, 0 newly installed, 0 to remove and 1 not upgraded.\n";
const SMJ_GESTES = '/apt-get .*(update|-y)|horizon:pause|systemd-run|CHECKPOINT|restart/';

function smjSource(): string
{
    return (string) file_get_contents(base_path('../.github/workflows/serveur-mises-a-jour.yml'));
}

/** @return array<mixed> */
function smjEtape(int $n): array
{
    return ((array) Yaml::parse(smjSource()))['jobs']['serveur']['steps'][$n];
}

/** @param array<string, string> $change fichier => contenu, pour dérégler une chose à la fois */
function smjServeur(array $change = []): string
{
    $d = sys_get_temp_dir() . '/smj-' . bin2hex(random_bytes(4));
    foreach (['.git', 'infra/scripts', 'etc', 'proc/sys/kernel/random', 'var/log', 'var/run', 'var/lib/apt/lists', 'bin'] as $dossier) {
        mkdir("{$d}/{$dossier}", 0755, true);
    }
    foreach (['arret-propre-files.sh', 'serveur-mises-a-jour.sh'] as $f) {
        copy(base_path("../infra/scripts/{$f}"), "{$d}/infra/scripts/{$f}");
    }
    $noms = ['postgres', 'redis', 'api', 'horizon', 'scheduler', 'app', 'caddy', 'voisin'];
    foreach ($noms as $nom) {
        mkdir("{$d}/docker/containers/id-axion-crm-{$nom}", 0755, true);
        file_put_contents("{$d}/docker/containers/id-axion-crm-{$nom}/config.v2.json", '{"HasBeenManuallyStopped":false}');
    }
    $planificateur = (int) shell_exec('sleep 120 > /dev/null 2>&1 & echo $!');
    $fichiers = $change + [
        'etc/os-release' => "ID=ubuntu\nVERSION_CODENAME=noble\n", 'proc/sys/kernel/random/boot_id' => "demarrage-1\n",
        'infra/scripts/verifier-sauvegarde.sh' => "echo '    âge    : 4 h'; echo '    taille : 900 Mo (943718400 octets)'\n",
        'heure' => '0700', 'plan' => SMJ_PLAN, 'plan-apres' => "0 upgraded, 0 newly installed, 0 to remove and 1 not upgraded.\n", 'installe' => '0', 'liste' => '',
        'libre' => '9000000', 'audit' => '', 'noms' => "axion-crm-api\naxion-crm-voisin\n", 'politique' => 'unless-stopped', 'sante' => 'running healthy',
        'active' => '0', 'hote' => '1', 'paquets' => '1', 'pg' => '0', 'reserves' => '0', 'taches' => '', 'programme' => '0', 'web' => '200', 'pid' => (string) $planificateur,
        'top-api' => '', 'top-horizon' => " 7 900 php artisan horizon:work redis\n",
        'top-scheduler' => " 8 900 php artisan schedule:work\n 9 900 php artisan crm:entreprises:verification-continue-reprendre\n 10 30 php artisan anomaly:detect\n",
    ];
    foreach ($fichiers as $f => $contenu) {
        file_put_contents("{$d}/{$f}", $contenu);
    }
    foreach ([
        'ssh' => "echo 'BANNIERE hote.invalid' >&2; echo \"ssh \$*\" >> appels-ssh; while [ \"\$1\" != bash ]; do shift; done; exec \"\$@\"",
        'id' => 'echo 0', 'sleep' => 'exec /usr/bin/sleep 0.05',
        'date' => '[ "$*" = "-u +%H%M" ] && exec cat heure; exec /usr/bin/date "$@"',
        'df' => 'printf "Filesystem\nd 1 1 %s 1%% /\n" "$(cat libre)"', 'dpkg' => 'cat audit', 'apt' => 'cat liste',
        'pgrep' => 'case "$1" in -x) exit "$(cat paquets)" ;; *) exit "$(cat hote)" ;; esac',
        'apt-get' => 'echo "apt-get $*" >> appels; for a; do case "$a" in Dir::Etc::Preferences=*) cp "${a#*=}" preferences ;; esac; done; case " $* " in *" --with-new-pkgs "*" update "*) exit 100 ;; *" -s "*) cat plan ;; *" -d "* | *update*) ;; *) echo paquet-secret; cp plan-apres plan; exit "$(cat installe)" ;; esac',
        'systemctl' => 'exit "$(cat active)"',
        'systemd-run' => 'echo "systemd-run $*" >> appels; [ "$(cat programme)" = 0 ] || exit 1; [ -e fige ] || echo demarrage-2 > proc/sys/kernel/random/boot_id',
        'curl' => 'cat web',
        'docker' => <<<'SH'
            echo "docker $*" >> appels
            nom() { echo "${!#}"; }
            case "$*" in
              ps*) cat noms ;; info*) echo "$PWD/docker" ;;
              *RestartPolicy*) echo "$(cat politique) id-$(nom "$@")" ;; *State.Health*) cat sante ;; *State.Pid*) cat pid ;;
              *pid,etimes,args) c=${2#axion-crm-}; echo "PID ELAPSED COMMAND"; cat "top-$c" ;;
              *pid,stat,args) echo "PID STAT COMMAND"; echo "$(cat pid) T php artisan schedule:work"; cat taches ;;
              *horizon:pause) touch pause ;; *horizon:continue) rm -f pause ;;
              *horizon:status) if [ -e pause ]; then echo 'Horizon is paused.'; else echo running; fi ;;
              *psql*'select 1') echo 1 ;; *psql*) cat pg ;;
              *' php -r '*) cat reserves ;;
              *restart*caddy) echo 200 > web ;;
              logs*) echo 'LOG: database system was shut down at 2027-01-02' >&2 ;;
            esac
            SH,
    ] as $nom => $corps) {
        file_put_contents("{$d}/bin/{$nom}", "#!/bin/bash\n{$corps}\n");
        chmod("{$d}/bin/{$nom}", 0755);
    }

    return $d;
}

/** @param array<string, string> $env */
function smjJouer(string $d, string $action, array $env = []): Process
{
    $p = new Process(['bash', '-e', '-c', smjEtape(3)['run']], $d, $env + [
        'PATH' => "{$d}/bin:/usr/bin:/bin", 'RUNNER_TEMP' => $d, 'HOST' => '127.0.0.1', 'USER' => 'compte', 'ACTION' => $action, 'PROJET' => $d, 'SMJ_RACINE' => $d, 'SMJ_PAS' => '0',
        'SMJ_ATTENTE_TACHES' => '1', 'SMJ_ATTENTE_SAINS' => '1', 'RETOUR' => '20', 'PAUSE' => '0', 'HEALTH_URL' => 'https://api.example.test/up', 'APP_URL' => 'https://app.example.test',
    ]);
    $p->setTimeout(60);
    $p->run();
    // Journal public : ni paquet, ni version, ni adresse, ni chemin, ni nom de conteneur.
    expect($p->getErrorOutput())->toBe('')->and($p->getOutput())->not->toMatch('/paquet-secret|1\.0-|invalid|127\.0|BANNIERE|\/tmp|axion-crm|demarrage-/');

    return $p;
}

function smjAppels(string $d): string
{
    return (string) @file_get_contents("{$d}/appels");
}

/** L'état du processus planificateur : T (gelé) ou S (vivant). */
function smjPlanificateur(string $d): string
{
    return explode(' ', (string) file_get_contents('/proc/' . file_get_contents("{$d}/pid") . '/stat'))[2];
}

it('à la main seulement, etat par défaut, file des mises en ligne, rien d’inséré dans un script, identité stricte', function () {
    $w = (array) Yaml::parse(smjSource());
    $on = (array) ($w['on'] ?? $w[true]);
    $modele = (array) Yaml::parseFile(base_path('../.github/workflows/alertes-reglage.yml'));
    $mises = (array) Yaml::parseFile(base_path('../.github/workflows/deploy-direct-ssh.yml'));

    expect(array_keys($on))->toBe(['workflow_dispatch'])->and($on['workflow_dispatch']['inputs']['action']['options'])->toBe(['etat', 'appliquer', 'redemarrer'])
        ->and($on['workflow_dispatch']['inputs']['action']['default'])->toBe('etat')->and($w['permissions'])->toBe(['contents' => 'read'])
        ->and($w['concurrency'])->toBe($mises['concurrency'])->and(smjEtape(2))->toBe($modele['jobs']['alertes']['steps'][1])
        ->and(smjEtape(0)['run'] . smjEtape(3)['run'])->not->toContain('${{')
        ->and(smjSource())->not->toMatch('/StrictHostKeyChecking=(no|accept-new)|UserKnownHostsFile=\/dev\/null|ssh-keyscan/')
        ->and(substr_count(smjSource(), '| ssh -o '))->toBe(1)->and(smjSource())->toContain('-o StrictHostKeyChecking=yes -o HostKeyAlias=serveur');
});

it('refuse avant la connexion : hors de main, sans OUI exact, action inconnue, clé du serveur absente', function (string $action, string $oui, int $code, string $ref = 'refs/heads/main', string $cle = SMJ_CLE) {
    $d = smjServeur();
    $p = new Process(['bash', '-e', '-c', smjEtape(0)['run']], $d, ['ACTION' => $action, 'CONFIRMATION' => $oui, 'REF' => $ref, 'CLE_SERVEUR' => $cle, 'RUNNER_TEMP' => $d]);
    expect($p->run())->toBe($code, $p->getOutput())->and(is_file("{$d}/serveur-connu"))->toBe($code === 0);
})->with([
    ['etat', '', 0], ['appliquer', 'OUI', 0], ['redemarrer', 'OUI', 0], ['appliquer', '', 1], ['redemarrer', 'oui', 1], ['verifier', 'OUI', 1],
    ['etat', '', 1, 'refs/heads/autre'], ['etat', '', 1, 'refs/heads/main', ''], ['etat', '', 1, 'refs/heads/main', 'ssh-rsa AAAA'],
]);

it('etat : lecture seule, compteurs et oui ou non', function () {
    $d = smjServeur(['var/run/reboot-required' => '', 'liste' => "docker-ce/noble 29 amd64\n"]);
    $p = smjJouer($d, 'etat');

    expect($p->getExitCode())->toBe(0)->and($p->getOutput())->toBe("mises à jour de sécurité en attente : 2\nlistes de paquets récentes : oui\nDocker ou PostgreSQL de l'hôte en attente (à décider à part) : oui\nredémarrage demandé : oui\n"
        . "sauvegarde récente et non vide : oui\nplace disque suffisante : oui\npaquets en ordre : oui\nconteneurs en marche et sains : oui\nconteneurs relancés au démarrage : oui\ndocker lancé au démarrage : oui\ncalcul long en cours : non\n")
        ->and(smjAppels($d))->not->toMatch(SMJ_GESTES)->and(smjPlanificateur($d))->toBe('S');
});

it('chaque garde : dite par etat, et elle arrête appliquer et redemarrer avant tout geste', function (array $change, string $dit) {
    expect(smjJouer(smjServeur($change), 'etat')->getOutput())->toContain("{$dit}\n");
    foreach (['appliquer', 'redemarrer'] as $action) {
        $d = smjServeur($change);
        $p = smjJouer($d, $action);
        expect($p->getExitCode())->toBe(1)->and($p->getOutput())->toContain('refusé : ')
            ->and(smjAppels($d))->not->toMatch(SMJ_GESTES)->and(smjPlanificateur($d))->toBe('S');
    }
})->with([
    'sauvegarde vieille' => [['infra/scripts/verifier-sauvegarde.sh' => "echo '    âge    : 26 h'; echo '    taille : 900 Mo (1 octets)'\n"], 'sauvegarde récente et non vide : non'],
    'sauvegarde vide' => [['infra/scripts/verifier-sauvegarde.sh' => "echo '    âge    : 4 h'; echo '    taille : 0 Mo (18497 octets)'\n"], 'sauvegarde récente et non vide : non'],
    'sauvegarde illisible' => [['infra/scripts/verifier-sauvegarde.sh' => "exit 1\n"], 'sauvegarde récente et non vide : non'],
    'disque' => [['libre' => '3000000'], 'place disque suffisante : non'],
    'paquets à moitié posés' => [['audit' => 'paquet-secret'], 'paquets en ordre : non'],
    'conteneur malade' => [['sante' => 'running unhealthy'], 'conteneurs en marche et sains : non'],
    'politique' => [['politique' => 'no'], 'conteneurs relancés au démarrage : non'],
    'marqué arrêté à la main' => [['docker/containers/id-axion-crm-voisin/config.v2.json' => '{"HasBeenManuallyStopped":true}'], 'conteneurs relancés au démarrage : non'],
    'docker au démarrage' => [['active' => '1'], 'docker lancé au démarrage : non'],
    'commande détachée' => [['top-api' => " 5 3 php artisan crm:entreprises:verifier-sites\n"], 'calcul long en cours : oui'],
    'tâche planifiée longue' => [['top-scheduler' => " 8 600 php artisan media:enrich\n"], 'calcul long en cours : oui'],
    'sauvegarde en cours' => [['hote' => '0'], 'calcul long en cours : oui'],
    'processus illisibles' => [['hote' => '3'], 'calcul long en cours : oui'],
    'base occupée' => [['pg' => '1'], 'calcul long en cours : oui'],
    'base illisible' => [['pg' => ''], 'calcul long en cours : oui'],
    'files actives' => [['reserves' => '2'], 'calcul long en cours : oui'],
    'paquet hors sécurité' => [['plan' => str_replace('-security', '-backports', SMJ_PLAN)], 'mises à jour de sécurité en attente : inconnu'],
    'paquet retiré' => [['plan' => "Remv paquet-secret [1.0-1]\n" . SMJ_PLAN], 'mises à jour de sécurité en attente : inconnu'],
    'Docker dans le plan' => [['plan' => str_replace('paquet-secret', 'docker.io', SMJ_PLAN)], 'mises à jour de sécurité en attente : inconnu'],
    'autre distribution' => [['etc/os-release' => "ID=debian\nVERSION_CODENAME=bookworm\n"], 'refusé : distribution inattendue'],
    '02:30' => [['heure' => '0230'], 'refusé : heure des sauvegardes (02:30 à 04:15 UTC)'],
    '04:14' => [['heure' => '0414'], 'refusé : heure des sauvegardes (02:30 à 04:15 UTC)'],
]);

it('les bords de la plage des sauvegardes sont admis', function (string $heure) {
    expect(smjJouer(smjServeur(['heure' => $heure]), 'etat')->getExitCode())->toBe(0);
})->with(['0229', '0415', '0808']);

it('une mise en ligne en cours fait refuser', function () {
    $d = smjServeur();
    $tenu = new Process(['flock', "{$d}/.git/axion-mise-en-ligne.lock", '/usr/bin/sleep', '20']);
    $tenu->start();
    usleep(300000);
    $p = smjJouer($d, 'appliquer', ['APF_VERROU_MAX' => '1']);
    $tenu->stop(0);

    expect($p->getExitCode())->toBe(1)->and($p->getOutput())->toStartWith("refusé : mise en ligne en cours\n")->and(smjAppels($d))->not->toMatch(SMJ_GESTES);
});

it('appliquer : dépôt de sécurité seul, fichiers locaux gardés, sans retrait, puis état relu', function () {
    $d = smjServeur();
    $p = smjJouer($d, 'appliquer');

    expect($p->getExitCode())->toBe(0, $p->getOutput())
        ->and($p->getOutput())->toEndWith("installées : 1\nmises à jour de sécurité restantes : 1\nredémarrage demandé : non\nconteneurs en marche et sains : oui\napplication et API : 200\n")
        ->and(file_get_contents("{$d}/preferences"))->toBe("Package: *\nPin: release o=Ubuntu,a=noble-security\nPin-Priority: 900\n\nPackage: *\nPin: release a=*\nPin-Priority: -1\n\nPackage: docker* containerd* runc* postgresql*\nPin: release a=*\nPin-Priority: -1\n");
    preg_match_all('/^apt-get .* -y .*$/m', smjAppels($d), $m);
    expect($m[0])->toHaveCount(2);
    foreach ($m[0] as $appel) {
        expect($appel)->toContain('--force-confold')->toContain('--no-remove')->toContain('DPkg::Lock::Timeout=300')->toEndWith(' upgrade');
    }
    expect(smjAppels($d))->not->toMatch('/dist-upgrade|full-upgrade|autoremove|systemd-run/');
});

it('appliquer : un échec est dit', function (array $change, string $dit) {
    $p = smjJouer(smjServeur($change), 'appliquer');
    expect($p->getExitCode())->toBe(1)->and($p->getOutput())->toContain("{$dit}\n");
})->with([[['installe' => '100'], 'installées : inconnu'], [['web' => '502'], 'application et API : en échec']]);

it('redemarrer : files en pause, planificateur gelé, base prête, aucun conteneur arrêté par Docker, puis retour vérifié', function () {
    $d = smjServeur();
    $p = smjJouer($d, 'redemarrer');

    expect($p->getExitCode())->toBe(0, $p->getOutput())
        ->and($p->getOutput())->toEndWith("redémarrage programmé\nserveur redémarré : oui\nconteneurs en marche et sains : oui\nbase : répond\nbase arrêtée proprement : oui\napplication et API : 200\nports internes fermés : oui\nretour : complet\n")
        ->and(smjAppels($d))->toMatch('/horizon:pause.*CHECKPOINT.*systemd-run/s')->not->toMatch('/^docker (stop|kill|rm|update|compose)/m')
        ->and(smjAppels($d))->toContain('systemctl stop --no-block docker.socket docker.service; sleep 15; kill -KILL ' . file_get_contents("{$d}/pid") . '; systemctl reboot')
        ->and(smjPlanificateur($d))->toBe('T');
});

it('redemarrer abandonne proprement : rien de programmé, files et planificateur repris', function (array $change, string $dit) {
    $d = smjServeur($change);
    $p = smjJouer($d, 'redemarrer');

    expect($p->getExitCode())->toBe(1)->and($p->getOutput())->toEndWith("refusé : {$dit}\nfiles et planificateur repris\n")
        ->and(is_file("{$d}/pause"))->toBeFalse()->and(smjPlanificateur($d))->toBe('S')
        ->and(file_get_contents("{$d}/proc/sys/kernel/random/boot_id"))->toBe("demarrage-1\n");
})->with([
    'tâche sans fin' => [['taches' => "77 S php artisan media:enrich\n"], "des travaux ne finissent pas, rien n'a été redémarré"],
    'programmation impossible' => [['programme' => '1'], 'redémarrage impossible à programmer'],
]);

it('redemarrer : refusé pendant une installation de paquets', function () {
    $d = smjServeur(['paquets' => '0']);
    expect(smjJouer($d, 'redemarrer')->getOutput())->toEndWith("refusé : installation de paquets en cours\n")->and(smjAppels($d))->not->toMatch(SMJ_GESTES);
});

it('retour : le proxy est relancé une fois si l’API ne répond pas', function () {
    $d = smjServeur(['web' => '502']);
    expect(smjJouer($d, 'redemarrer')->getOutput())->toEndWith("retour : complet\n")->and(substr_count(smjAppels($d), 'restart -t 10 axion-crm-caddy'))->toBe(1);
});

it('retour incomplet : échec clair, avec la marche à suivre', function (string $cas, string $dit) {
    $d = smjServeur($cas === 'fige' ? ['fige' => ''] : []);
    $serveur = $cas === 'port' ? @stream_socket_server('tcp://127.0.0.1:55432') : null;
    $p = smjJouer($d, 'redemarrer', ['RETOUR' => '2']);
    expect($p->getExitCode())->toBe(1)->and($p->getOutput())->toContain("{$dit}\n")->toContain('docs/recettes/SERVEUR-MISES-A-JOUR.md');
    unset($serveur);
})->with([['fige', 'serveur redémarré : pas de réponse reconnue'], ['port', 'ports internes fermés : non']]);

afterEach(function (): void {
    foreach (glob(sys_get_temp_dir() . '/smj-????????/pid') ?: [] as $f) {
        exec('kill -KILL ' . (int) file_get_contents($f) . ' 2>/dev/null');
    }
    exec('rm -rf ' . escapeshellarg(sys_get_temp_dir()) . '/smj-????????');
});
