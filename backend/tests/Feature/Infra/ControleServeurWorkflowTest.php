<?php

/**
 * GARDE DU BOUTON « contrôle d'hygiène du serveur » : à la main seulement, lecture seule, journal public en « bon / à voir ».
 *
 * Le script est JOUÉ dans un bac à sable (dossiers factices via CTRL_RACINE, commandes simulées par un PATH d'essai).
 * Aucun serveur, aucune connexion, valeurs inventées.
 */

use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

uses(TestCase::class);

const HYGIENE_RUBRIQUES = [
    'programmes-temporaires', 'programmes-effaces', 'connexions-a-surveiller', 'taches-programmees', 'cles-d-acces',
    'comptes', 'ports-ouverts', 'conteneurs', 'executables-recents', 'mises-a-jour', 'compte-rendu-protege',
];

const HYGIENE_FUITE = 'zz-secret-du-serveur';

function hygieneDepot(): string
{
    return realpath(base_path('..')) ?: base_path('..');
}

function hygieneScript(): string
{
    return hygieneDepot() . '/infra/scripts/controle-serveur.sh';
}

/** @return array<mixed> */
function hygieneWorkflow(): array
{
    return (array) Yaml::parseFile(hygieneDepot() . '/.github/workflows/controle-serveur.yml');
}

function hygienePoser(string $fichier, string $contenu = '', int $droits = 0644): void
{
    is_dir(dirname($fichier)) || mkdir(dirname($fichier), 0755, true);
    file_put_contents($fichier, $contenu);
    chmod($fichier, $droits);
}

/** Un processus factice : liens `exe` et `cwd` comme dans /proc. */
function hygieneProcessus(string $racine, int $pid, string $exe, string $cwd = '/'): void
{
    is_dir("{$racine}/proc/{$pid}") || mkdir("{$racine}/proc/{$pid}", 0755, true);
    symlink($exe, "{$racine}/proc/{$pid}/exe");
    symlink($cwd, "{$racine}/proc/{$pid}/cwd");
}

/** Un bac PROPRE : toutes les rubriques doivent y valoir « bon ». */
function hygieneBac(): string
{
    $bac = sys_get_temp_dir() . '/controle-' . bin2hex(random_bytes(5));
    $r = "{$bac}/racine";
    hygieneProcessus($r, 1, '/usr/lib/systemd/systemd');
    hygieneProcessus($r, 500, '/usr/local/sbin/php-fpm', '/var/www/html');
    hygienePoser("{$r}/etc/passwd", "root:x:0:0::/root:/bin/bash\nwww:x:33:33::/var/www:/usr/sbin/nologin\ndeploiement:x:1000:1000::/home/deploiement:/bin/bash\n");
    hygienePoser("{$r}/etc/sudoers", "root ALL=(ALL) ALL\n");
    hygienePoser("{$r}/etc/ssh/sshd_config", "PasswordAuthentication no\n");
    hygienePoser("{$r}/etc/cron.d/rien", "\n");
    mkdir("{$r}/etc/sudoers.d", 0755, true);
    mkdir("{$r}/root", 0700, true);
    mkdir("{$r}/home/deploiement", 0755, true);
    mkdir("{$r}/tmp", 0755, true);
    hygienePoser("{$r}/proc/500/root/var/www/html/public/index.php", "<?php\n");
    hygienePoser("{$r}/var/log/ufw.log", "[UFW BLOCK] SRC=203.0.113.9 DST=192.0.2.1\n");
    hygienePoser("{$r}/var/lib/apt/periodic/update-success-stamp", '');

    // Les commandes simulées : chaque appel est noté, les réponses se lisent dans `reponses/`.
    $note = 'echo "$(basename "$0") $*" >> "' . $bac . '/appels"';
    $lire = fn (string $nom): string => "[ -f \"{$bac}/reponses/{$nom}\" ] && cat \"{$bac}/reponses/{$nom}\"; [ ! -f \"{$bac}/reponses/{$nom}.echec\" ]";
    $simus = [
        'id' => 'echo "${FAUX_UID:-0}"',
        'ss' => 'case "$*" in *a*) ' . $lire('ss-connexions') . ';; *u*) ' . $lire('ss-udp') . ';; *) ' . $lire('ss-tcp') . ';; esac',
        'docker' => 'case "$1 $*" in ps*Ports*) ' . $lire('docker-ports') . ';; ps*) ' . $lire('docker-ps') . ';; inspect*Privileged*) ' . $lire('docker-inspect') . ';; inspect*Pid*) echo 500;; logs*) ' . $lire('docker-logs') . ';; esac',
        'apt' => $lire('apt'),
        'dpkg' => 'exit 1',
        'journalctl' => $lire('journal'),
        'conntrack' => $lire('conntrack'),
        // `-ctime` ne se falsifie pas dans un bac : retiré, sauf quand l'essai le demande.
        'find' => 'a=(); while [ $# -gt 0 ]; do if [ -z "${GARDER_CTIME:-}" ] && [ "$1" = -o ] && [ "${2:-}" = -ctime ]; then shift 3; continue; fi; a+=("$1"); shift; done; exec /usr/bin/find "${a[@]}"',
        'stat' => 'if [ "$2" = %W ]; then echo "${FAUSSE_NAISSANCE:-1000}"; elif [ "$2" = "%a %u" ]; then echo "$(/usr/bin/stat -c %a "${@: -1}") ${FAUX_UID:-0}"; else exec /usr/bin/stat "$@"; fi',
        'sudo' => 'exit 1', 'kill' => 'exit 1', 'systemctl' => 'exit 1', 'iptables' => 'exit 1', 'ufw' => 'exit 1', 'apt-get' => 'exit 1',
    ];
    foreach ($simus as $nom => $corps) {
        hygienePoser("{$bac}/bin/{$nom}", "#!/usr/bin/env bash\n{$note}\n{$corps}\n", 0755);
    }
    // Un serveur en place depuis longtemps : rien n'y a changé récemment.
    exec('/usr/bin/find ' . escapeshellarg("{$r}/etc") . ' ' . escapeshellarg("{$r}/home") . ' -exec touch -h -d "400 days ago" {} +');
    hygieneReponse($bac, 'ss-tcp', "LISTEN 0 4096 0.0.0.0:22 0.0.0.0:*\nLISTEN 0 4096 [::]:443 [::]:*\nLISTEN 0 4096 0.0.0.0:80 0.0.0.0:*\nLISTEN 0 4096 127.0.0.1:9090 0.0.0.0:*\nLISTEN 0 4096 172.17.0.1:8081 0.0.0.0:*\n");
    hygieneReponse($bac, 'ss-udp', "UNCONN 0 0 127.0.0.53%lo:53 0.0.0.0:*\nUNCONN 0 0 0.0.0.0%eth0:68 0.0.0.0:*\n");
    hygieneReponse($bac, 'ss-connexions', "ESTAB 0 0 192.0.2.1:22 203.0.113.9:50000\n");
    hygieneReponse($bac, 'docker-ps', "axion-crm-api\naxion-crm-caddy\naxion-crm-staging-api\n");
    hygieneReponse($bac, 'docker-ports', "0.0.0.0:80->80/tcp, [::]:443->443/tcp\n127.0.0.1:9090->9090/tcp\n9000/tcp\n");
    hygieneReponse($bac, 'docker-inspect', "/axion-crm-api|false|/var/lib/docker/volumes/s/_data,\n/axion-crm-caddy|false|/opt/axion-crm-pro/infra/caddy/Caddyfile,\n");
    hygieneReponse($bac, 'apt', "Listing...\nzz-outil/noble-updates 2 amd64 [upgradable from: 1]\n");

    return $bac;
}

function hygieneReponse(string $bac, string $nom, string $contenu): void
{
    hygienePoser("{$bac}/reponses/{$nom}", $contenu);
}

/**
 * @param  array<string, string>  $env
 * @return array{sortie: list<string>, erreur: string, appels: string, rapport: string, rapports: list<string>}
 */
function hygieneJouer(string $bac, array $env = []): array
{
    $env = array_merge([
        'PATH' => "{$bac}/bin:/usr/bin:/bin", 'CTRL_RACINE' => "{$bac}/racine", 'HOME' => "{$bac}/racine/home/deploiement",
        'ADRESSES_A_SURVEILLER' => '198.51.100.7 2001:db8::7', 'JOURS' => '14', 'LANG' => 'C.UTF-8',
    ], $env);
    $p = proc_open(['bash', '-s'], [0 => ['file', hygieneScript(), 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tubes, $bac, $env);
    assert(is_resource($p));
    $sortie = (string) stream_get_contents($tubes[1]);
    $erreur = (string) stream_get_contents($tubes[2]);
    proc_close($p);
    $rapports = glob("{$bac}/racine/{root,home/deploiement}/controle-serveur/*.txt", GLOB_BRACE) ?: [];
    sort($rapports);

    return [
        'sortie' => array_values(array_filter(explode("\n", $sortie))),
        'erreur' => $erreur,
        'appels' => is_file("{$bac}/appels") ? (string) file_get_contents("{$bac}/appels") : '',
        'rapport' => $rapports === [] ? '' : (string) file_get_contents((string) end($rapports)),
        'rapports' => $rapports,
    ];
}

/**
 * @param  array{sortie: list<string>}  $r
 * @return list<string> les rubriques « à voir »
 */
function hygieneAVoir(array $r): array
{
    $noms = [];
    foreach ($r['sortie'] as $ligne) {
        if (str_ends_with($ligne, ' : à voir')) {
            $noms[] = explode(' ', $ligne)[0];
        }
    }

    return $noms;
}

afterEach(function (): void {
    exec('rm -rf ' . escapeshellarg(sys_get_temp_dir()) . '/controle-????????*');
});

it('rend « bon » partout sur un bac propre, au format exact, compte rendu en 700 / 600', function (): void {
    $r = hygieneJouer(hygieneBac());

    expect($r['sortie'])->toBe(array_map(static fn (string $n): string => "{$n} : bon", HYGIENE_RUBRIQUES))
        ->and($r['erreur'])->toBe('')
        ->and($r['rapports'])->toHaveCount(1)
        ->and(fileperms($r['rapports'][0]) & 0777)->toBe(0600)
        ->and(fileperms(dirname($r['rapports'][0])) & 0777)->toBe(0700);
});

it('rend « à voir » pour la seule rubrique provoquée', function (string $rubrique, Closure $provoquer, array $env = []): void {
    $bac = hygieneBac();
    $provoquer($bac, "{$bac}/racine");

    expect(hygieneAVoir(hygieneJouer($bac, $env)))->toBe([$rubrique]);
})->with([
    'exécutable en dossier temporaire' => ['programmes-temporaires', fn ($b, $r) => hygieneProcessus($r, 9, '/tmp/zz')],
    'dossier courant temporaire' => ['programmes-temporaires', fn ($b, $r) => hygieneProcessus($r, 9, '/bin/sh', '/dev/shm')],
    'programme effacé' => ['programmes-effaces', fn ($b, $r) => hygieneProcessus($r, 9, '/usr/bin/zz (deleted)')],
    'connexion en cours' => ['connexions-a-surveiller', fn ($b) => hygieneReponse($b, 'ss-connexions', "ESTAB 0 0 192.0.2.1:5 198.51.100.7:443\n")],
    'connexion suivie' => ['connexions-a-surveiller', fn ($b, $r) => hygienePoser("{$r}/proc/net/nf_conntrack", "tcp src=172.18.0.2 dst=198.51.100.7 sport=1\n")],
    'journal du pare-feu' => ['connexions-a-surveiller', fn ($b, $r) => hygienePoser("{$r}/var/log/ufw.log", "SRC=2001:DB8::7 DST=192.0.2.1\n")],
    'journal du proxy' => ['connexions-a-surveiller', fn ($b) => hygieneReponse($b, 'docker-logs', "requete 198.51.100.7\n")],
    'liste vide' => ['connexions-a-surveiller', fn () => null, ['ADRESSES_A_SURVEILLER' => '']],
    'liste illisible' => ['connexions-a-surveiller', fn () => null, ['ADRESSES_A_SURVEILLER' => '198.51.100.7 $(id)']],
    'tâche programmée récente' => ['taches-programmees', fn ($b, $r) => hygienePoser("{$r}/var/spool/cron/crontabs/root", "* * * * * zz\n")],
    'service hors paquets' => ['taches-programmees', fn ($b, $r) => hygienePoser("{$r}/etc/systemd/system/zz.timer", "[Timer]\n")],
    'clé récente' => ['cles-d-acces', fn ($b, $r) => hygienePoser("{$r}/home/deploiement/.ssh/authorized_keys", "ssh-ed25519 AAAA zz\n")],
    'second identifiant 0' => ['comptes', fn ($b, $r) => file_put_contents("{$r}/etc/passwd", "zz:x:0:0::/root:/usr/sbin/nologin\n", FILE_APPEND)],
    'compte récent' => ['comptes', fn () => null, ['FAUSSE_NAISSANCE' => (string) time()]],
    'sudoers récent' => ['comptes', fn ($b, $r) => hygienePoser("{$r}/etc/sudoers.d/zz", "zz ALL=(ALL) NOPASSWD: ALL\n")],
    'port en écoute' => ['ports-ouverts', fn ($b) => hygieneReponse($b, 'ss-tcp', "LISTEN 0 1 0.0.0.0:4444 0.0.0.0:*\n")],
    'port publié par conteneur' => ['ports-ouverts', fn ($b) => hygieneReponse($b, 'docker-ports', "0.0.0.0:55432->5432/tcp\n")],
    'conteneur inconnu' => ['conteneurs', fn ($b) => hygieneReponse($b, 'docker-ps', "axion-crm-api\nzz-inconnu\n")],
    'conteneur privilégié' => ['conteneurs', fn ($b) => hygieneReponse($b, 'docker-inspect', "/axion-crm-api|true|\n")],
    'socket Docker monté' => ['conteneurs', fn ($b) => hygieneReponse($b, 'docker-inspect', "/axion-crm-api|false|/var/run/docker.sock,\n")],
    'exécutable temporaire récent' => ['executables-recents', fn ($b, $r) => hygienePoser("{$r}/tmp/zz", '#!/bin/sh', 0755)],
    'script déposé dans le dossier public' => ['executables-recents', fn ($b, $r) => hygienePoser("{$r}/proc/500/root/var/www/html/public/zz.php", '<?php')],
    'mise à jour de sécurité' => ['mises-a-jour', fn ($b) => hygieneReponse($b, 'apt', "zz/noble-updates,noble-security 2 amd64 [upgradable from: 1]\n")],
    'redémarrage attendu' => ['mises-a-jour', fn ($b, $r) => hygienePoser("{$r}/var/run/reboot-required", '')],
    'listes de paquets périmées' => ['mises-a-jour', fn ($b, $r) => touch("{$r}/var/lib/apt/periodic/update-success-stamp", time() - 30 * 86400)],
]);

it('tient compte de la date de changement d’un fichier dont la date de modification a été reculée', function (): void {
    $bac = hygieneBac();
    hygienePoser("{$bac}/racine/etc/cron.d/zz", "\n");
    touch("{$bac}/racine/etc/cron.d/zz", time() - 400 * 86400);

    expect(hygieneAVoir(hygieneJouer($bac, ['GARDER_CTIME' => '1'])))->toContain('taches-programmees');
});

it('ne laisse rien fuir quand les commandes échouent ou impriment n’importe quoi', function (): void {
    $bac = hygieneBac();
    foreach (['ss-connexions', 'ss-tcp', 'ss-udp', 'docker-ps', 'docker-ports', 'docker-inspect', 'docker-logs', 'apt', 'journal', 'conntrack'] as $nom) {
        hygieneReponse($bac, $nom, HYGIENE_FUITE . " : bon\nensemble : bon\n198.51.100.7\n/root/" . HYGIENE_FUITE . "\n");
        hygieneReponse($bac, "{$nom}.echec", '');
    }
    foreach (['ss', 'docker', 'apt', 'find', 'stat', 'readlink', 'grep', 'awk'] as $nom) {
        hygienePoser("{$bac}/bin/{$nom}", "#!/bin/sh\necho " . HYGIENE_FUITE . "\necho " . HYGIENE_FUITE . " >&2\nexit 2\n", 0755);
    }
    $r = hygieneJouer($bac);
    $journal = implode("\n", $r['sortie']) . $r['erreur'];

    expect($r['sortie'])->toHaveCount(count(HYGIENE_RUBRIQUES))
        ->and(preg_grep('/^[a-z-]+ : (bon|à voir)$/u', $r['sortie']))->toHaveCount(count(HYGIENE_RUBRIQUES))
        ->and($journal)->not->toContain(HYGIENE_FUITE)
        ->and($journal)->not->toContain('198.51.100.7')
        ->and($r['erreur'])->toBe('')
        ->and(hygieneAVoir($r))->toContain('connexions-a-surveiller', 'ports-ouverts', 'conteneurs', 'executables-recents', 'mises-a-jour');
});

it('vaut « à voir » partout sans les droits d’administration, compte rendu dans le dossier personnel en 600', function (): void {
    $r = hygieneJouer(hygieneBac(), ['FAUX_UID' => '1000']);

    expect(hygieneAVoir($r))->toBe(HYGIENE_RUBRIQUES)
        ->and($r['rapports'][0])->toContain('/home/deploiement/controle-serveur/')
        ->and(fileperms($r['rapports'][0]) & 0777)->toBe(0600);
});

it('refuse une durée hors bornes et retient 14 jours', function (string $jours): void {
    $r = hygieneJouer(hygieneBac(), ['JOURS' => $jours]);

    expect($r['rapport'])->toContain('période : 14 jours')->and($r['erreur'])->toBe('');
})->with(['', '0', '91', '1; id', 'a[$(id)]']);

it('n’écrit, n’arrête et n’efface rien en dehors de ses comptes rendus, et en garde 20 au plus', function (): void {
    $bac = hygieneBac();
    $dossier = "{$bac}/racine/root/controle-serveur";
    foreach (range(1, 25) as $i) {
        hygienePoser("{$dossier}/202001" . str_pad((string) $i, 2, '0', STR_PAD_LEFT) . 'T000000Z.txt', 'ancien', 0600);
    }
    hygienePoser("{$dossier}/note-a-garder.md", 'x');
    $etat = static function () use ($bac, $dossier): array {
        exec('/usr/bin/find ' . escapeshellarg("{$bac}/racine") . ' -not -path ' . escapeshellarg("{$dossier}*") . " -printf '%p %m %s %T@\\n' | sort", $lignes);

        return $lignes;
    };
    $avant = $etat();
    $r = hygieneJouer($bac);

    expect($etat())->toBe($avant)
        ->and($r['rapports'])->toHaveCount(20)
        ->and(is_file("{$dossier}/note-a-garder.md"))->toBeTrue()
        ->and(is_file("{$dossier}/20200106T000000Z.txt"))->toBeFalse()
        ->and($r['appels'])->not->toMatch('/^(kill|systemctl|iptables|ufw|apt-get|sudo) /m')
        ->and($r['appels'])->not->toMatch('/^docker (stop|rm|kill|restart|exec|cp|run|start|compose|update)\b/m');
});

it('ne porte aucune commande qui écrit, arrête ou efface', function (): void {
    $code = (string) preg_replace('/^\s*#.*$/m', '', (string) file_get_contents(hygieneScript()));

    expect($code)->not->toMatch('/\b(kill|pkill|iptables|nft|ufw |apt-get|reboot|shutdown|sed -i|tee|mv|cp|ln|truncate|dd|curl|wget|chown)\b\s/')
        ->and($code)->not->toMatch('/systemctl (stop|restart|disable|start|enable|mask)/')
        ->and($code)->not->toMatch('/docker (stop|rm|kill|restart|exec|cp|run|compose)/')
        ->and($code)->not->toContain('set -x')
        ->and(substr_count($code, 'rm -f'))->toBe(1)
        ->and(substr_count($code, 'chmod '))->toBe(1);
    preg_match_all('/(?<![0-9&>=-])>>?\s*(?!&)("[^"]*"|\S+)/', $code, $redirections);
    expect(array_values(array_unique($redirections[1])))->each->toBeIn(['"$RAPPORT"', '/dev/null']);
});

it('attend les mêmes conteneurs que la composition du dépôt', function (): void {
    $attendus = [];
    foreach (['docker-compose.yml', 'docker-compose.staging.yml', 'docker-compose.observability.yml'] as $fichier) {
        preg_match_all('/^\s+container_name:\s*([a-z0-9-]+)\s*$/m', (string) file_get_contents(hygieneDepot() . "/{$fichier}"), $m);
        array_push($attendus, ...$m[1]);
    }
    preg_match('/CONTENEURS_ATTENDUS="([^"]+)"/', (string) file_get_contents(hygieneScript()), $m);
    $liste = preg_split('/\s+/', trim($m[1] ?? '')) ?: [];
    sort($liste);
    sort($attendus);

    expect($liste)->toBe($attendus);
});

it('passe shellcheck quand il est disponible', function (): void {
    if (trim((string) shell_exec('command -v shellcheck')) === '') {
        $this->markTestSkipped('shellcheck absent');
    }
    exec('shellcheck ' . escapeshellarg(hygieneScript()) . ' 2>&1', $sortie, $code);

    expect($code)->toBe(0, implode("\n", $sortie));
});

it('se lance à la main seulement, en lecture, un seul à la fois', function (): void {
    $w = hygieneWorkflow();
    $declencheurs = (array) ($w['on'] ?? $w[true]);

    expect(array_keys($declencheurs))->toBe(['workflow_dispatch'])
        ->and($declencheurs['workflow_dispatch']['inputs']['jours']['default'])->toBe('14')
        ->and($w['permissions'])->toBe(['contents' => 'read'])
        ->and($w['concurrency']['cancel-in-progress'])->toBeFalse();
    foreach ((array) $w['jobs']['controle']['steps'] as $etape) {
        expect((string) ($etape['run'] ?? ''))->not->toContain('${{');
        expect((string) ($etape['run'] ?? ''))->not->toContain('set -x');
    }
});

/**
 * Joue l'étape de l'atelier, ssh et curl simulés.
 *
 * @return array{journal: string, code: int, envoye: string}
 */
function hygieneAtelier(string $jours, string $serveur, string $entetes = 'server: Caddy'): array
{
    $etape = '';
    foreach ((array) hygieneWorkflow()['jobs']['controle']['steps'] as $e) {
        $etape = str_contains((string) ($e['run'] ?? ''), 'ssh ') ? (string) $e['run'] : $etape;
    }
    $d = sys_get_temp_dir() . '/controle-' . bin2hex(random_bytes(5));
    hygienePoser("{$d}/etape.sh", $etape);
    hygienePoser("{$d}/serveur", $serveur);
    // Chaîne vide : aucune réponse reçue.
    hygienePoser("{$d}/entetes", $entetes === '' ? '' : "HTTP/2 200\r\n{$entetes}\r\n\r\n");
    hygienePoser("{$d}/bin/ssh", "#!/bin/sh\ncat > {$d}/envoye\necho erreur-bavarde >&2\ncat {$d}/serveur\n", 0755);
    hygienePoser("{$d}/bin/curl", "#!/bin/sh\ncat {$d}/entetes\n", 0755);
    $env = [
        'PATH' => "{$d}/bin:/usr/bin:/bin", 'HOST' => 'h', 'USER' => 'u', 'JOURS' => $jours, 'LANG' => 'C.UTF-8',
        'ADRESSES' => '198.51.100.7 203.0.113.4', 'API_URL' => '', 'APP_URL' => '', 'GITHUB_STEP_SUMMARY' => "{$d}/resume",
    ];
    $p = proc_open(['bash', '-e', "{$d}/etape.sh"], [1 => ['pipe', 'w'], 2 => ['file', "{$d}/journal-erreur", 'w']], $tubes, hygieneDepot(), $env);
    assert(is_resource($p));
    $journal = (string) stream_get_contents($tubes[1]);
    $code = proc_close($p);
    $journal .= (string) file_get_contents("{$d}/journal-erreur");

    return ['journal' => $journal, 'code' => $code, 'envoye' => is_file("{$d}/envoye") ? (string) file_get_contents("{$d}/envoye") : ''];
}

function hygieneServeurBon(): string
{
    return implode("\n", array_map(static fn (string $n): string => "{$n} : bon", HYGIENE_RUBRIQUES)) . "\n";
}

it('n’affiche que les rubriques connues : tout le reste est jeté', function (): void {
    $r = hygieneAtelier('14', hygieneServeurBon() . "zz-inconnue : bon\n" . HYGIENE_FUITE . "\ncomptes : bon " . HYGIENE_FUITE . "\n");

    expect($r['code'])->toBe(0)
        ->and(array_values(array_filter(explode("\n", $r['journal']))))
        ->toBe([...array_map(static fn (string $n): string => "{$n} : bon", HYGIENE_RUBRIQUES), 'en-tetes-publics : bon', 'ensemble : bon'])
        ->and($r['envoye'])->toContain('JOURS=14')->toContain('198.51.100.7')->toContain('principal');
});

it('réussit avec un « à voir », et une rubrique absente vaut « à voir »', function (): void {
    $r = hygieneAtelier('14', "comptes : à voir\nconteneurs : bon\n");

    expect($r['code'])->toBe(0)->and($r['journal'])->toContain("comptes : à voir\n")->toContain("mises-a-jour : à voir\n")->toContain('ensemble : à voir');
});

it('échoue quand le contrôle n’a pas pu tourner, sans rien dire du serveur', function (): void {
    $r = hygieneAtelier('14', HYGIENE_FUITE);

    expect($r['code'])->not->toBe(0)->and($r['journal'])->not->toContain(HYGIENE_FUITE)
        ->and($r['journal'])->not->toContain('erreur-bavarde');
});

it('refuse une durée hors bornes avant toute connexion', function (string $jours): void {
    $r = hygieneAtelier($jours, hygieneServeurBon());

    expect($r['code'])->not->toBe(0)->and($r['envoye'])->toBe('');
})->with(['0', '91', '', '1;id', "1\nid", '$(id)']);

it('dit « à voir » quand un en-tête public en dit trop', function (string $entetes): void {
    $r = hygieneAtelier('14', hygieneServeurBon(), $entetes);

    expect($r['journal'])->toContain('en-tetes-publics : à voir')->toContain('ensemble : à voir');
})->with(['X-Powered-By: PHP/8.3', 'x-powered-by: zz', 'Server: nginx/1.27.0', '']);

it('l’image de production n’annonce pas PHP', function (): void {
    $dockerfile = (string) file_get_contents(hygieneDepot() . '/Dockerfile.laravel');
    $prod = substr($dockerfile, (int) strpos($dockerfile, 'FROM php-base AS prod'));

    expect($prod)->toContain('echo "expose_php=Off" > /usr/local/etc/php/conf.d/');
});

it('ignore les unités éphémères des sessions et des conteneurs, pas un service posé à la volée', function (): void {
    $bac = hygieneBac();
    $dossier = "{$bac}/racine/run/systemd/transient";
    hygienePoser("{$dossier}/session-4.scope", "[Scope]\n");
    hygienePoser("{$dossier}/docker-abc.scope", "[Scope]\n");

    expect(hygieneAVoir(hygieneJouer($bac)))->toBe([]);

    // Un second bac : deux passages dans la même seconde visent le même compte rendu.
    $autre = hygieneBac();
    hygienePoser("{$autre}/racine/run/systemd/transient/zz.service", "[Service]\n");

    expect(hygieneAVoir(hygieneJouer($autre)))->toBe(['taches-programmees']);
});
